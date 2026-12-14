<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace local_pluginiaconnect\local\build;

use local_pluginiaconnect\extension\activity_addon;
use local_pluginiaconnect\extension\activity_type;
use local_pluginiaconnect\local\guardrail\text_sanitizer;
use local_pluginiaconnect\local\mcp\schema_validator;
use local_pluginiaconnect\local\tool\tool_exception;

/**
 * Activities of the course-building connection (amendment 4, sections 3.1 and 3.2): validation, summary, creation and
 * change of one activity of a whitelisted type, shared by create_activity, update_activity and apply_course_plan.
 *
 * The common fields (section 3.1) are checked here against a closed schema; the fields of the type, under 'settings',
 * against the schema of the type class and its validate(); the add-ons against their own schema. The type only maps
 * its fields into the module information: this class builds the rest, runs add_moduleinfo() or update_moduleinfo() as
 * the activity form does, applies the add-ons, hands the questions of a quiz to question_service and records the
 * provenance (E4-11).
 *
 * A subsection (Moodle 5.0+) is a module that owns a delegated section. Its activities go under 'activities' and are
 * created in that delegated section, whose number is the one to use to place or move an activity inside it later. A
 * subsection never goes inside another subsection, and nothing is placed in a section delegated to another component.
 *
 * The class opens no transaction of its own (add_moduleinfo() opens a delegated one, nested in the caller's) and checks
 * the capabilities of the core with require_capability() on the right context, whoever calls it.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class activity_service {
    /** @var int Longest activity name. */
    public const MAX_NAME = 255;
    /** @var int Longest ID number (course_modules.idnumber). */
    public const MAX_IDNUMBER = 100;
    /** @var int Longest name of a grade category. */
    public const MAX_GRADE_CATEGORY = 255;
    /** @var int Most activities inside one subsection in one call. */
    public const MAX_CHILDREN = 100;

    /** @var int[] Completion mode => COMPLETION_TRACKING_* of the core (none, manual, automatic). */
    public const COMPLETION_MODES = ['none' => 0, 'manual' => 1, 'auto' => 2];

    /** @var string[] Common fields that change the module itself (not a move, not an add-on). */
    private const MODULE_FIELDS = ['name', 'intro', 'show_intro', 'visible', 'completion', 'availability', 'grade_category',
        'id_number', 'settings'];

    /** @var string[] Members validated by their own schema, not by the closed common one. */
    private const OPEN_MEMBERS = ['settings', 'addons', 'questions', 'activities'];

    /** @var array Plan ref => cmid of every activity made by the last call of create(), nested ones included. */
    private static array $createdrefs = [];

    /**
     * Schema of one activity to create: the common fields of section 3.1, 'settings' (an object checked against the
     * schema of the type), 'addons', 'questions' (quiz only) and 'activities' (subsection only).
     *
     * 'settings' and 'addons' are open objects here: their members depend on the type and on the add-ons installed,
     * which list_activity_types returns, and validate() checks them against those schemas.
     *
     * @return array
     */
    public static function common_schema(): array {
        $child = self::activity_schema();
        $schema = self::activity_schema();
        $schema['properties']['activities'] = [
            'type' => 'array', 'maxItems' => self::MAX_CHILDREN, 'items' => $child,
            'description' => "Subsection only: the activities inside it, in order (each one like this object, without "
                . "another subsection). Moodle 5.0 or later.",
        ];
        return $schema;
    }

    /**
     * Schema of the changes of update(): the common fields, all optional, plus where to move the activity. 'ref',
     * 'questions' (use add_quiz_questions) and 'activities' (create each one in the section of the subsection) are not
     * part of a change.
     *
     * @return array
     */
    public static function update_schema(): array {
        $schema = self::activity_schema();
        unset($schema['properties']['ref'], $schema['properties']['questions'], $schema['required']);
        $schema['properties']['type']['description'] = 'Optional; when sent it must be the type of the activity.';
        $schema['properties']['name']['description'] = 'New name.';
        $schema['properties']['availability']['description'] = 'New access restriction, replacing the current one; '
            . 'an empty object removes it.';
        $schema['properties']['completion']['description'] = 'New completion settings, replacing the current ones.';
        $schema['properties']['settings']['description'] = 'Fields of the type to change (only those sent change), '
            . "as list_activity_types describes them.";
        $schema['properties'] += self::move_properties();
        return $schema;
    }

    /**
     * Properties that place an activity: the section, by id (preferred: it does not change when sections are added or
     * moved) or by number, and the position in it.
     *
     * @return array
     */
    public static function move_properties(): array {
        return [
            'section_id' => [
                'type' => 'integer', 'minimum' => 1,
                'description' => 'Id of the section to put the activity in, as get_course_structure and create_section '
                    . 'return it. Preferred to section_number: it does not change when sections are added or moved.',
            ],
            'section_number' => [
                'type' => 'integer', 'minimum' => 0, 'maximum' => 10000,
                'description' => 'Number of the section to put the activity in (0 is the general section). The '
                    . 'section of a subsection has its own number.',
            ],
            'position' => [
                'type' => 'integer', 'minimum' => 0, 'maximum' => 10000,
                'description' => 'Position in that section, counted from 0 among the other activities; at the end when '
                    . 'it is left out or larger than their number.',
            ],
        ];
    }

    /**
     * Checks one activity (or the changes of one) before anything is written: the closed common fields, the type, the
     * settings against the schema of the type and its validate(), the add-ons, the questions and the activities inside
     * a subsection. Checks that need the module (add-ons on a new activity, dates compared with stored values) run
     * again when it is created.
     *
     * @param array $activity Activity (spec 3.1) or, with $forupdate, the changes of update().
     * @param \stdClass $course Course the activity is or will be in, as it will be when applied.
     * @param array $knownrefs Refs of the plan that will exist when the activity is applied.
     * @param string $path Path of the activity for messages, e.g. 'sections[2].activities[0]'; '' for top-level arguments.
     * @param bool $forupdate Whether $activity holds the changes of an existing activity.
     * @param \cm_info|null $cm The existing activity, for an update.
     * @return void
     * @throws tool_exception validation_error, naming the path of the field.
     */
    public static function validate(
        array $activity,
        \stdClass $course,
        array $knownrefs,
        string $path,
        bool $forupdate = false,
        ?\cm_info $cm = null
    ): void {
        if ($forupdate && $cm === null) {
            throw new \coding_exception('The changes of an activity are validated with the activity.');
        }
        $schema = $forupdate ? self::update_schema() : self::common_schema();
        if ($activity !== [] && array_is_list($activity)) {
            throw self::error($path, 'must be an object.');
        }
        foreach (array_keys($activity) as $key) {
            if (!is_string($key) || !isset($schema['properties'][$key])) {
                throw self::error($path, "has an unknown member '" . self::safe_key((string) $key) . "'. The members are: "
                    . implode(', ', array_keys($schema['properties'])) . '.');
            }
        }
        // The closed members first, with the validator of the catalogue; the open ones below, each with its schema.
        $closed = $schema;
        foreach (self::OPEN_MEMBERS as $member) {
            unset($closed['properties'][$member]);
        }
        self::check_schema(array_diff_key($activity, array_flip(self::OPEN_MEMBERS)), $closed, $path);

        // The type.
        if ($forupdate) {
            $type = $cm->modname;
            if (isset($activity['type']) && $activity['type'] !== $type) {
                throw self::error(self::join($path, 'type'), "must be '{$type}', the type of the activity.");
            }
            $class = type_registry::get($type);
            if ($class === null) {
                throw new tool_exception('conflict', "Activities of the type '{$type}' cannot be changed through this "
                    . 'connection on this site.');
            }
        } else {
            $type = (string) $activity['type'];
            $class = type_registry::get($type);
            if ($class === null) {
                throw self::error(self::join($path, 'type'), "'" . self::safe_key($type) . "' cannot be created on this "
                    . 'site. The types available are: ' . implode(', ', array_keys(type_registry::all())) . '.');
            }
        }

        self::validate_common($activity, $type, $course, $knownrefs, $path, $forupdate, $cm);
        self::validate_settings($activity, $class, $course, $path, $forupdate);
        if (
            !$forupdate && in_array($type, type_registry::CORE_TYPES, true)
                && ($activity['completion']['mode'] ?? null) === 'auto' && empty($activity['completion']['view'])
                && empty($activity['completion']['grade'])
        ) {
            // Automatic completion needs a condition. In the core types, a condition of the type is a setting named
            // completion_*; for the other types create() checks it against the module data.
            $hasrule = false;
            foreach ((array) ($activity['settings'] ?? []) as $key => $value) {
                $hasrule = $hasrule || (str_starts_with((string) $key, 'completion') && !empty($value));
            }
            if (!$hasrule) {
                throw self::error(self::join($path, 'completion'), "the mode 'auto' needs at least one condition: 'view', "
                    . "'grade' or a completion condition of the type under 'settings'.");
            }
        }
        self::validate_addons($activity, $type, $path, $cm);

        if (array_key_exists('questions', $activity)) {
            if (!$class::takes_questions()) {
                throw self::error(self::join($path, 'questions'), "only a type that takes questions accepts them; '{$type}' "
                    . 'does not.');
            }
            if (!is_array($activity['questions'])) {
                throw self::error(self::join($path, 'questions'), 'must be a list.');
            }
            question_service::validate($activity['questions'], self::join($path, 'questions'));
        }

        if (array_key_exists('activities', $activity)) {
            $childrenpath = self::join($path, 'activities');
            if ($type !== 'subsection') {
                throw self::error($childrenpath, 'only a subsection holds activities.');
            }
            if (!is_array($activity['activities']) || ($activity['activities'] !== [] && !array_is_list($activity['activities']))) {
                throw self::error($childrenpath, 'must be a list.');
            }
            if (count($activity['activities']) > self::MAX_CHILDREN) {
                throw self::error($childrenpath, 'must have at most ' . self::MAX_CHILDREN . ' items.');
            }
            $childrefs = self::refs_of(['activities' => $activity['activities']], $path);
            $known = array_values(array_unique(array_merge($knownrefs, $childrefs)));
            foreach ($activity['activities'] as $index => $child) {
                $childpath = "{$childrenpath}[{$index}]";
                if (!is_array($child)) {
                    throw self::error($childpath, 'must be an object.');
                }
                if (($child['type'] ?? null) === 'subsection') {
                    throw self::error(self::join($childpath, 'type'), 'a subsection cannot go inside another subsection.');
                }
                if (array_key_exists('activities', $child)) {
                    throw self::error(self::join($childpath, 'activities'), 'only a subsection holds activities.');
                }
                self::validate($child, $course, $known, $childpath);
            }
        }
    }

    /**
     * Plain-text lines that describe an activity or the changes of one, for the summary shown before confirming or
     * approving. The activity was validated before. The first line names the activity; the others are indented.
     *
     * @param array $activity Activity, or changes with 'type' set to the type of the activity.
     * @return string[]
     */
    public static function describe(array $activity): array {
        $type = (string) ($activity['type'] ?? '');
        $class = type_registry::get($type);
        $title = $class !== null ? $class::title() : $type;
        $name = isset($activity['name']) && is_string($activity['name']) ? self::clean_name($activity['name']) : '';
        $head = $title . ($name !== '' ? " '{$name}'" : ($type === 'label' && !isset($activity['name'])
            ? ' (named after its content)' : ''));
        if (array_key_exists('visible', $activity)) {
            $head .= $activity['visible'] ? ', visible to students' : ', hidden from students';
        }
        $lines = [];
        if (isset($activity['intro']) && is_string($activity['intro']) && trim($activity['intro']) !== '') {
            $lines[] = 'Description: ' . self::excerpt(text_sanitizer::to_plain($activity['intro']), 200)
                . (!empty($activity['show_intro']) ? ' (shown on the course page)' : '');
        } else if (array_key_exists('show_intro', $activity)) {
            $lines[] = 'Description shown on the course page: ' . ($activity['show_intro'] ? 'yes' : 'no') . '.';
        }
        if (isset($activity['completion']) && is_array($activity['completion'])) {
            $lines[] = self::describe_completion($activity['completion']);
        }
        if (isset($activity['availability']) && is_array($activity['availability'])) {
            $restrictions = availability::describe($activity['availability']);
            $lines = array_merge($lines, $restrictions ?: ['No access restriction.']);
        }
        if (isset($activity['grade_category']) && is_string($activity['grade_category'])) {
            $lines[] = "Grade category: '" . self::clean_name($activity['grade_category'])
                . "' (created if the course does not have it).";
        }
        if (isset($activity['id_number']) && is_string($activity['id_number'])) {
            $lines[] = "ID number: '" . self::clean_name($activity['id_number']) . "'.";
        }
        if ($class !== null && isset($activity['settings']) && is_array($activity['settings']) && $activity['settings']) {
            try {
                $lines = array_merge($lines, (new $class())->describe($activity['settings']));
            } catch (\Throwable $e) {
                $lines[] = 'Settings: ' . implode(', ', array_map('strval', array_keys($activity['settings']))) . '.';
            }
        }
        foreach ((array) ($activity['addons'] ?? []) as $addonname => $settings) {
            $addonclass = type_registry::addon((string) $addonname);
            $lines[] = 'Add-on ' . ($addonclass !== null ? $addonclass::title() : (string) $addonname) . '.';
            if ($addonclass !== null && is_array($settings)) {
                try {
                    foreach ((new $addonclass())->describe($settings) as $line) {
                        $lines[] = '  ' . $line;
                    }
                } catch (\Throwable $e) {
                    $lines[] = '  Settings: ' . implode(', ', array_map('strval', array_keys($settings))) . '.';
                }
            }
        }
        if (!empty($activity['questions']) && is_array($activity['questions'])) {
            $lines = array_merge($lines, question_service::describe($activity['questions']));
        }
        if (
            array_key_exists('section_id', $activity) || array_key_exists('section_number', $activity)
                || array_key_exists('position', $activity)
        ) {
            if (isset($activity['section_id'])) {
                $target = 'the section with id ' . (int) $activity['section_id'];
            } else if (isset($activity['section_number'])) {
                $target = 'section ' . (int) $activity['section_number'];
            } else {
                $target = 'its section';
            }
            $lines[] = 'Move to ' . $target . (isset($activity['position']) ? ', position ' . (int) $activity['position']
                : ', at the end') . '.';
        }
        foreach ((array) ($activity['activities'] ?? []) as $child) {
            if (!is_array($child)) {
                continue;
            }
            $childlines = self::describe($child);
            $lines[] = '- ' . array_shift($childlines);
            foreach ($childlines as $line) {
                $lines[] = '  ' . $line;
            }
        }
        $out = [text_sanitizer::clean_plain($head . '.', 1000)];
        foreach ($lines as $line) {
            $line = text_sanitizer::clean_plain((string) $line, 1000);
            if ($line !== '') {
                $out[] = '  ' . $line;
            }
        }
        return $out;
    }

    /**
     * Creates one activity at the end of a section: the module as the activity form would, then the content of the
     * type outside its row, the add-ons, the questions of a quiz, the activities of a subsection and the provenance of
     * everything created. The activity was validated before; the checks that need the module or the section run here.
     *
     * @param \stdClass $course Course record.
     * @param int $sectionnum Number of the section (that of a subsection for an activity inside it).
     * @param array $activity Activity (spec 3.1), validated.
     * @param array $refs Plan ref => cmid of the activities that already exist, for the access restrictions.
     * @param int $userid User the assistant acts for.
     * @param int|null $actionid Confirmed or approved action, for the provenance.
     * @param string $tool Name of the tool, for the provenance.
     * @param string $path Path of the activity for messages; '' for top-level arguments.
     * @return \cm_info The new module. created_refs() then gives the refs of everything this call created.
     */
    public static function create(
        \stdClass $course,
        int $sectionnum,
        array $activity,
        array $refs,
        int $userid,
        ?int $actionid,
        string $tool,
        string $path = ''
    ): \cm_info {
        self::require_libraries();
        self::$createdrefs = [];
        $cmid = self::create_one($course, $sectionnum, $activity, $refs, $userid, $actionid, $tool, $path);
        return get_fast_modinfo($course->id)->get_cm($cmid);
    }

    /**
     * Refs of the plan created by the last call of create(), the activities inside a subsection included.
     *
     * @return array Ref => cmid.
     */
    public static function created_refs(): array {
        return self::$createdrefs;
    }

    /**
     * Changes an activity of a whitelisted type, created by the connector or not: only the fields sent change. It can
     * also move the activity ('section_number', 'position') and apply add-ons.
     *
     * @param \stdClass $course Course record.
     * @param \cm_info $cm The activity.
     * @param array $changes Changes (update_schema()), validated.
     * @param array $refs Plan ref => cmid, for the access restrictions.
     * @param string $path Path of the changes for messages; '' for top-level arguments.
     * @return \cm_info The activity as it is now.
     */
    public static function update(\stdClass $course, \cm_info $cm, array $changes, array $refs, string $path = ''): \cm_info {
        global $DB;
        self::require_libraries();
        $context = \context_module::instance($cm->id);
        require_capability('moodle/course:manageactivities', $context);
        $type = $cm->modname;
        $class = type_registry::get($type);
        if ($class === null) {
            throw new tool_exception('conflict', "Activities of the type '{$type}' cannot be changed through this connection "
                . 'on this site.');
        }
        $instance = new $class();
        $settings = isset($changes['settings']) && is_array($changes['settings']) ? $changes['settings'] : null;

        if (array_intersect_key($changes, array_flip(self::MODULE_FIELDS))) {
            if (array_key_exists('visible', $changes)) {
                require_capability('moodle/course:activityvisibility', $context);
            }
            $cmrecord = get_coursemodule_from_id('', $cm->id, 0, false, MUST_EXIST);
            [$cmrecord, , , $data] = get_moduleinfo_data($cmrecord, $course);
            // The grade to pass comes formatted for the form, in the language of the user.
            foreach (array_keys(get_object_vars($data)) as $field) {
                if (preg_match('/^gradepass(_[a-z0-9_]+)?$/', $field) && $data->$field !== null && $data->$field !== '') {
                    $data->$field = unformat_float((string) $data->$field);
                }
            }
            $before = clone $data;

            if (array_key_exists('name', $changes)) {
                $data->name = self::clean_name((string) $changes['name']);
            }
            if (array_key_exists('intro', $changes) && isset($data->introeditor)) {
                // The draft area prepared by get_moduleinfo_data() keeps the files the current description uses.
                $data->introeditor = ['itemid' => (int) ($before->introeditor['itemid'] ?? 0)]
                    + html::editor((string) $changes['intro'], self::join($path, 'intro'));
            }
            if (array_key_exists('show_intro', $changes)) {
                $data->showdescription = $changes['show_intro'] ? 1 : 0;
            }
            $visibleold = false;
            if (array_key_exists('visible', $changes)) {
                $section = $cm->get_section_info();
                if ($changes['visible'] && !$section->visible) {
                    // In a hidden section the activity stays hidden and becomes visible with the section.
                    $data->visible = 0;
                    $visibleold = true;
                } else {
                    $data->visible = $changes['visible'] ? 1 : 0;
                }
            }
            $completionchanged = array_key_exists('completion', $changes) || ($settings !== null
                && array_filter(array_keys($settings), static fn($key): bool => str_starts_with((string) $key, 'completion')));
            if ($completionchanged) {
                $completion = new \completion_info($course);
                if ($completion->is_enabled() && $completion->count_user_data($cm) > 0) {
                    throw new tool_exception('conflict', 'Students have already completed this activity, so its completion '
                        . 'settings are locked. They can only be changed on the site.');
                }
                $data->completionunlocked = 1;
            }
            if (array_key_exists('completion', $changes)) {
                self::apply_completion($data, (array) $changes['completion'], self::join($path, 'completion'));
            }
            if (array_key_exists('availability', $changes)) {
                $json = availability::to_json(
                    (array) $changes['availability'],
                    $course,
                    $refs,
                    self::join($path, 'availability')
                );
                $data->availabilityconditionsjson = $json ?? '';
            }
            if (array_key_exists('grade_category', $changes)) {
                self::set_grade_category($data, $type, self::grade_category($course, (string) $changes['grade_category']));
            }
            if (array_key_exists('id_number', $changes)) {
                $data->cmidnumber = self::clean_idnumber((string) $changes['id_number']);
            }
            // Always, even without settings: update_moduleinfo() runs the module's update_instance(), which rewrites the
            // fields of the type from the data it receives (as the module form would send them), and only the type
            // knows how to fill them from what is stored.
            $settingspath = self::join($path, 'settings');
            $sent = $settings ?? [];
            self::within($settingspath, static function () use ($instance, $sent, $data, $course, $cm): void {
                $instance->to_moduleinfo($sent, $data, $course, $cm);
            });
            if (!$completionchanged) {
                // The call does not touch completion: what is stored goes through as it is, whatever the type wrote.
                self::keep_completion($data, $before);
            }
            self::check_completion_rules($data, $type, $path, $before);
            update_moduleinfo($cmrecord, $data, $course);
            if ($visibleold) {
                $DB->set_field('course_modules', 'visibleold', 1, ['id' => $cm->id]);
                \course_modinfo::purge_course_module_cache($course->id, $cm->id);
            }
            $cm = get_fast_modinfo($course->id)->get_cm($cm->id);
        }

        if ($settings !== null) {
            self::within(self::join($path, 'settings'), static function () use ($instance, $settings, $cm): void {
                $instance->after_save($settings, $cm, false);
            });
        }
        self::apply_addons((array) ($changes['addons'] ?? []), $cm, $path);
        if (
            array_key_exists('section_id', $changes) || array_key_exists('section_number', $changes)
                || array_key_exists('position', $changes)
        ) {
            $cm = get_fast_modinfo($course->id)->get_cm($cm->id);
            $sectionnum = self::target_section_number($course, $cm, $changes, $path);
            self::move($course, $cm, $sectionnum, isset($changes['position']) ? (int) $changes['position'] : null, $path);
        }
        return get_fast_modinfo($course->id)->get_cm($cm->id);
    }

    /**
     * Instance of the type class for a module name.
     *
     * @param string $modname Module name.
     * @return activity_type|null Null if the type is not in the whitelist of this site.
     */
    public static function type_for(string $modname): ?activity_type {
        $class = type_registry::get($modname);
        return $class === null ? null : new $class();
    }

    /**
     * The section an activity of a type can be placed in, or a validation error: it must exist; a section delegated to
     * another component never takes activities; a subsection never goes inside another one and needs a course format
     * that supports subsections.
     *
     * @param \stdClass $course Course record.
     * @param int $sectionnum Section number.
     * @param string $type Module name of the activity.
     * @param string $path Path of the section number for messages.
     * @return \section_info
     * @throws tool_exception validation_error.
     */
    public static function section_for(\stdClass $course, int $sectionnum, string $type, string $path): \section_info {
        global $CFG;
        require_once($CFG->dirroot . '/course/lib.php');
        $section = get_fast_modinfo($course->id)->get_section_info($sectionnum);
        if (!$section) {
            throw self::error($path, "section {$sectionnum} does not exist in the course.");
        }
        if (!empty($section->component)) {
            if ($section->component !== 'mod_subsection') {
                throw self::error($path, "section {$sectionnum} belongs to another plugin and cannot take activities.");
            }
            if ($type === 'subsection') {
                throw self::error($path, "section {$sectionnum} is the section of a subsection, and a subsection cannot go "
                    . 'inside another subsection.');
            }
        }
        if ($type === 'subsection' && !course_get_format($course)->supports_components()) {
            throw self::error($path, 'the format of this course does not support subsections.');
        }
        return $section;
    }

    /**
     * A section of the course by its id, checked like section_for(). The id stays the same when sections are added or
     * moved, so an activity placed by id cannot end up in another section between the preview and the execution.
     *
     * @param \stdClass $course Course record.
     * @param int $sectionid Section id.
     * @param string $type Module name of the activity.
     * @param string $path Path of the section id for messages.
     * @return \section_info
     * @throws tool_exception not_found when the course has no such section (any more); validation_error otherwise.
     */
    public static function section_by_id(\stdClass $course, int $sectionid, string $type, string $path): \section_info {
        $section = get_fast_modinfo($course->id)->get_section_info_by_id($sectionid);
        if (!$section) {
            throw new tool_exception('not_found', "{$path}: the course has no section with the id {$sectionid}.");
        }
        return self::section_for($course, (int) $section->section, $type, $path);
    }

    /**
     * Number of the section an activity is placed in, from 'section_id' (preferred) or 'section_number'; when both are
     * sent they must name the same section.
     *
     * @param \stdClass $course Course record.
     * @param string $type Module name of the activity.
     * @param array $args Arguments or changes with 'section_id' and/or 'section_number'.
     * @param int|null $default Number to use when neither is sent; null makes one of them required.
     * @param string $path Path of the arguments for messages; '' at the top level.
     * @return \section_info
     * @throws tool_exception not_found or validation_error.
     */
    public static function placement_section(
        \stdClass $course,
        string $type,
        array $args,
        ?int $default,
        string $path
    ): \section_info {
        if (isset($args['section_id'])) {
            $section = self::section_by_id($course, (int) $args['section_id'], $type, self::join($path, 'section_id'));
            if (isset($args['section_number']) && (int) $args['section_number'] !== (int) $section->section) {
                throw self::error(self::join($path, 'section_number'), 'does not match section_id (the section with id '
                    . (int) $args['section_id'] . ' is number ' . (int) $section->section . '); send only section_id.');
            }
            return $section;
        }
        if (isset($args['section_number'])) {
            return self::section_for($course, (int) $args['section_number'], $type, self::join($path, 'section_number'));
        }
        if ($default === null) {
            throw self::error(self::join($path, 'section_id'), 'is required (or section_number).');
        }
        return self::section_for($course, $default, $type, self::join($path, 'section_number'));
    }

    /**
     * Number of the section an activity moves to on an update.
     *
     * @param \stdClass $course Course record.
     * @param \cm_info $cm The activity.
     * @param array $changes Changes.
     * @param string $path Path of the changes.
     * @return int
     */
    private static function target_section_number(\stdClass $course, \cm_info $cm, array $changes, string $path): int {
        return (int) self::placement_section($course, $cm->modname, $changes, (int) $cm->sectionnum, $path)->section;
    }

    /**
     * Section of a subsection, where its activities go.
     *
     * @param \cm_info $cm A subsection.
     * @return \section_info|null Null when the module is not a subsection or its section is missing.
     */
    public static function subsection_section(\cm_info $cm): ?\section_info {
        if ($cm->modname !== 'subsection') {
            return null;
        }
        return get_fast_modinfo($cm->course)->get_section_info_by_component('mod_subsection', (int) $cm->instance) ?: null;
    }

    /**
     * Every ref of an activity and of the activities inside it, in order; a ref given twice is a validation error.
     *
     * @param array $activity Activity.
     * @param string $path Path of the activity for messages.
     * @return string[]
     */
    public static function refs_of(array $activity, string $path): array {
        $refs = [];
        if (isset($activity['ref']) && is_string($activity['ref'])) {
            $refs[] = $activity['ref'];
        }
        foreach ((array) ($activity['activities'] ?? []) as $index => $child) {
            if (is_array($child) && isset($child['ref']) && is_string($child['ref'])) {
                if (in_array($child['ref'], $refs, true)) {
                    throw self::error(self::join($path, "activities[{$index}].ref"), "'{$child['ref']}' is used twice.");
                }
                $refs[] = $child['ref'];
            }
        }
        return $refs;
    }

    /**
     * Moves an activity to a position of a section (0-based among the other activities there; null or past the end
     * puts it last), with the move API of the course format where it exists (5.2+) and moveto_module() before.
     *
     * @param \stdClass $course Course record.
     * @param \cm_info $cm The activity.
     * @param int $sectionnum Number of the target section.
     * @param int|null $position Position in it.
     * @param string $path Path for messages.
     * @return void
     */
    public static function move(\stdClass $course, \cm_info $cm, int $sectionnum, ?int $position, string $path): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/course/lib.php');
        $section = self::section_for($course, $sectionnum, $cm->modname, self::join($path, 'section_number'));
        $own = self::subsection_section($cm);
        if ($own && (int) $own->id === (int) $section->id) {
            throw self::error(self::join($path, 'section_number'), 'a subsection cannot go inside itself.');
        }
        $modinfo = get_fast_modinfo($course->id);
        $others = array_values(array_filter(
            $modinfo->sections[$section->section] ?? [],
            static fn($id): bool => (int) $id !== (int) $cm->id
        ));
        $before = $position !== null && $position < count($others) ? (int) $others[$position] : null;
        if ((int) $cm->section === (int) $section->id) {
            $current = array_values($modinfo->sections[$section->section] ?? []);
            $index = array_search($cm->id, array_map('intval', $current), true);
            $next = $index !== false && isset($current[$index + 1]) ? (int) $current[$index + 1] : null;
            if ($next === $before) {
                return;
            }
        }
        if (method_exists(\core_courseformat\local\cmactions::class, 'move_before')) {
            $actions = \core_courseformat\formatactions::cm($course);
            if ($before !== null) {
                $actions->move_before($cm->id, $before);
            } else {
                $actions->move_end_section($cm->id, $section->id);
            }
        } else {
            $mod = $DB->get_record('course_modules', ['id' => $cm->id], '*', MUST_EXIST);
            // Moodle 5.0 and 5.1 read the module name in moveto_module().
            $mod->modname = $cm->modname;
            $target = $DB->get_record('course_sections', ['id' => $section->id], '*', MUST_EXIST);
            moveto_module($mod, $target, $before);
        }
        rebuild_course_cache($course->id, true);
    }

    /**
     * Creates one activity and, for a subsection, the activities inside it.
     *
     * @param \stdClass $course Course record.
     * @param int $sectionnum Section number.
     * @param array $activity Activity, validated.
     * @param array $refs Ref => cmid, updated with what is created.
     * @param int $userid User.
     * @param int|null $actionid Action.
     * @param string $tool Tool name.
     * @param string $path Path for messages.
     * @return int Course module id.
     */
    private static function create_one(
        \stdClass $course,
        int $sectionnum,
        array $activity,
        array &$refs,
        int $userid,
        ?int $actionid,
        string $tool,
        string $path
    ): int {
        global $DB;
        $type = (string) ($activity['type'] ?? '');
        $class = type_registry::get($type);
        if ($class === null) {
            throw self::error(self::join($path, 'type'), "'" . self::safe_key($type) . "' cannot be created on this site.");
        }
        $instance = new $class();
        $context = \context_course::instance($course->id);
        require_capability('moodle/course:manageactivities', $context);
        require_capability("mod/{$type}:addinstance", $context);
        if (array_key_exists('visible', $activity)) {
            require_capability('moodle/course:activityvisibility', $context);
        }
        $section = self::section_for($course, $sectionnum, $type, $path === '' ? 'section_number' : $path);
        if (!course_allowed_module($course, $type)) {
            throw new tool_exception('permission_denied', "Activities of the type '{$type}' cannot be added to this course.");
        }

        $moduleinfo = new \stdClass();
        $moduleinfo->modulename = $type;
        $moduleinfo->module = (int) $DB->get_field('modules', 'id', ['name' => $type], MUST_EXIST);
        $moduleinfo->course = (int) $course->id;
        $moduleinfo->section = $sectionnum;
        $moduleinfo->groupmode = (int) $course->groupmode;
        $moduleinfo->groupingid = (int) $course->defaultgroupingid;
        $moduleinfo->visibleoncoursepage = 1;
        $moduleinfo->cmidnumber = isset($activity['id_number']) ? self::clean_idnumber((string) $activity['id_number']) : '';
        // A label without a name gets one from its content, as in the core (get_label_name()).
        $moduleinfo->name = isset($activity['name']) ? self::clean_name((string) $activity['name']) : '';
        if (plugin_supports('mod', $type, FEATURE_MOD_INTRO, true)) {
            $moduleinfo->introeditor = html::editor((string) ($activity['intro'] ?? ''), self::join($path, 'intro'));
        }
        $moduleinfo->showdescription = !empty($activity['show_intro']) ? 1 : 0;
        // By default the activity takes the visibility of its section. In a hidden section it is created hidden and,
        // when asked to be visible, it becomes visible with the section (visibleold).
        $requested = array_key_exists('visible', $activity) ? (bool) $activity['visible'] : null;
        $moduleinfo->visible = $section->visible ? (int) ($requested ?? true) : 0;
        $visibleold = !$section->visible && $requested === true;
        $moduleinfo->completion = COMPLETION_TRACKING_NONE;
        if (isset($activity['completion'])) {
            self::apply_completion($moduleinfo, (array) $activity['completion'], self::join($path, 'completion'));
        }
        if (!empty($activity['availability'])) {
            $json = availability::to_json(
                (array) $activity['availability'],
                $course,
                $refs,
                self::join($path, 'availability')
            );
            $moduleinfo->availabilityconditionsjson = $json ?? '';
        }
        if (isset($activity['grade_category'])) {
            self::set_grade_category($moduleinfo, $type, self::grade_category($course, (string) $activity['grade_category']));
        }
        $settings = isset($activity['settings']) && is_array($activity['settings']) ? $activity['settings'] : [];
        $settingspath = self::join($path, 'settings');
        self::within($settingspath, static function () use ($instance, $settings, $moduleinfo, $course): void {
            $instance->to_moduleinfo($settings, $moduleinfo, $course, null);
        });
        self::check_completion_rules($moduleinfo, $type, $path, null);

        $moduleinfo = add_moduleinfo($moduleinfo, $course);
        $cmid = (int) $moduleinfo->coursemodule;
        if ($visibleold) {
            $DB->set_field('course_modules', 'visibleold', 1, ['id' => $cmid]);
            \course_modinfo::purge_course_module_cache($course->id, $cmid);
        }
        provenance::record(provenance::ACTIVITY, $cmid, (int) $course->id, $userid, $actionid, $tool);
        if (isset($activity['ref']) && is_string($activity['ref'])) {
            $refs[$activity['ref']] = $cmid;
            self::$createdrefs[$activity['ref']] = $cmid;
        }

        $cm = get_fast_modinfo($course->id)->get_cm($cmid);
        self::within($settingspath, static function () use ($instance, $settings, $cm): void {
            $instance->after_save($settings, $cm, true);
        });
        self::apply_addons((array) ($activity['addons'] ?? []), $cm, $path);
        if (!empty($activity['questions'])) {
            question_service::add_to_quiz(get_fast_modinfo($course->id)->get_cm($cmid), $activity['questions'], $userid);
        }

        if ($type === 'subsection' && !empty($activity['activities'])) {
            $own = self::subsection_section(get_fast_modinfo($course->id)->get_cm($cmid));
            if ($own === null) {
                throw new \moodle_exception('invalidsection');
            }
            foreach (array_values($activity['activities']) as $index => $child) {
                self::create_one(
                    $course,
                    (int) $own->section,
                    $child,
                    $refs,
                    $userid,
                    $actionid,
                    $tool,
                    self::join($path, "activities[{$index}]")
                );
            }
        }
        return $cmid;
    }

    /**
     * Schema of one activity without 'activities'.
     *
     * @return array
     */
    private static function activity_schema(): array {
        $properties = [
            'ref' => [
                'type' => 'string', 'pattern' => availability::REF_PATTERN, 'maxLength' => 40,
                'description' => 'Optional identifier of the activity in the plan, used by access restrictions.',
            ],
            'type' => [
                'type' => 'string', 'minLength' => 1, 'maxLength' => 40, 'pattern' => '^[a-z][a-z0-9_]*$',
                'description' => 'Type of the activity, one of those list_activity_types returns.',
            ],
            'name' => [
                'type' => 'string', 'minLength' => 1, 'maxLength' => self::MAX_NAME,
                'description' => 'Name shown on the course page. Required except for a label, which takes it from its '
                    . 'content when it is left out.',
            ],
            'intro' => [
                'type' => 'string', 'maxLength' => limits::MAX_HTML_CHARS,
                'description' => 'Description (HTML), for the types that have one (not label nor subsection). Images '
                    . 'only from https addresses.',
            ],
            'show_intro' => [
                'type' => 'boolean',
                'description' => 'Show the description on the course page, for the types that allow it. Default false.',
            ],
            'visible' => [
                'type' => 'boolean',
                'description' => 'Visible to students. Default: the visibility of the section. In a hidden section the '
                    . 'activity stays hidden until the section is shown.',
            ],
            'completion' => [
                'type' => 'object', 'additionalProperties' => false, 'required' => ['mode'],
                'description' => 'Completion tracking; the course must have it turned on. Default mode none. The '
                    . "conditions of the type itself (such as 'completion_posts' of a forum) go under 'settings'.",
                'properties' => [
                    'mode' => ['type' => 'string', 'enum' => array_keys(self::COMPLETION_MODES)],
                    'view' => ['type' => 'boolean', 'description' => "Mode 'auto': the student must view the activity."],
                    'grade' => ['type' => 'boolean', 'description' => "Mode 'auto': the student must receive a grade."],
                    'pass_grade' => [
                        'type' => 'boolean',
                        'description' => "Mode 'auto' with 'grade': the grade must reach the grade to pass of the type.",
                    ],
                    'expected' => [
                        'type' => 'string', 'maxLength' => 40,
                        'description' => 'Optional date the activity is expected to be completed by (ISO 8601 with time '
                            . 'zone); an empty string for none.',
                    ],
                ],
            ],
            'availability' => availability::schema(),
            'grade_category' => [
                'type' => 'string', 'minLength' => 1, 'maxLength' => self::MAX_GRADE_CATEGORY,
                'description' => 'Optional name of a grade category of the course for a graded activity; it is created '
                    . 'when the course does not have it.',
            ],
            'id_number' => [
                'type' => 'string', 'maxLength' => self::MAX_IDNUMBER,
                'description' => 'Optional ID number, unique in the course (used in grade calculations).',
            ],
            'settings' => [
                'type' => 'object', 'additionalProperties' => true,
                'description' => 'Fields of the type, checked against the schema list_activity_types returns for it.',
            ],
            'addons' => [
                'type' => 'object', 'additionalProperties' => true,
                'description' => 'Optional add-ons of the activity: name of the add-on => its settings, as '
                    . 'list_activity_types describes them (each add-on works on one type).',
            ],
            'questions' => question_service::schema(),
        ];
        $properties['questions']['description'] = 'Quiz only: questions created in the bank of the quiz and added to it.';
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['type'],
            'properties' => $properties,
        ];
    }

    /**
     * Checks the common fields that the schema cannot express.
     *
     * @param array $activity Activity or changes.
     * @param string $type Module name.
     * @param \stdClass $course Course.
     * @param array $knownrefs Refs that will exist.
     * @param string $path Path of the activity.
     * @param bool $forupdate Whether these are changes.
     * @param \cm_info|null $cm Existing activity.
     * @return void
     */
    private static function validate_common(
        array $activity,
        string $type,
        \stdClass $course,
        array $knownrefs,
        string $path,
        bool $forupdate,
        ?\cm_info $cm
    ): void {
        global $CFG;
        require_once($CFG->libdir . '/gradelib.php');
        if (array_key_exists('name', $activity)) {
            if (self::clean_name((string) $activity['name']) === '') {
                throw self::error(self::join($path, 'name'), 'cannot be empty.');
            }
        } else if (!$forupdate && $type !== 'label') {
            throw self::error(self::join($path, 'name'), 'is required.');
        }
        $hasintro = $type !== 'label' && plugin_supports('mod', $type, FEATURE_MOD_INTRO, true);
        if (array_key_exists('intro', $activity) && !$hasintro) {
            throw self::error(self::join($path, 'intro'), $type === 'label'
                ? "a label has no description: its text goes in 'settings.content'." : "the type '{$type}' has no description.");
        }
        if (array_key_exists('intro', $activity)) {
            html::clean((string) $activity['intro'], self::join($path, 'intro'));
        }
        if (
            array_key_exists('show_intro', $activity)
                && (!$hasintro || !plugin_supports('mod', $type, FEATURE_SHOW_DESCRIPTION, false))
        ) {
            throw self::error(self::join($path, 'show_intro'), "the type '{$type}' cannot show a description on the course "
                . 'page.');
        }
        if (isset($activity['completion'])) {
            self::validate_completion((array) $activity['completion'], $type, $course, self::join($path, 'completion'));
        }
        if (isset($activity['availability'])) {
            availability::validate((array) $activity['availability'], $course, $knownrefs, self::join($path, 'availability'));
        }
        if (array_key_exists('grade_category', $activity)) {
            if (!plugin_supports('mod', $type, FEATURE_GRADE_HAS_GRADE, false)) {
                throw self::error(self::join($path, 'grade_category'), "the type '{$type}' has no grade.");
            }
            if (self::clean_name((string) $activity['grade_category']) === '') {
                throw self::error(self::join($path, 'grade_category'), 'cannot be empty.');
            }
        }
        if (array_key_exists('id_number', $activity)) {
            $idnumber = self::clean_idnumber((string) $activity['id_number']);
            if (
                $idnumber !== '' && !empty($course->id)
                    && !grade_verify_idnumber($idnumber, (int) $course->id, null, $cm ? $cm->get_course_module_record() : null)
            ) {
                throw self::error(self::join($path, 'id_number'), 'is already used in this course.');
            }
        }
        if (
            $forupdate && $cm !== null && (array_key_exists('section_id', $activity)
                || array_key_exists('section_number', $activity) || array_key_exists('position', $activity))
        ) {
            $sectionnum = (int) self::placement_section($course, $type, $activity, (int) $cm->sectionnum, $path)->section;
            $own = self::subsection_section($cm);
            if ($own && (int) $own->section === $sectionnum) {
                throw self::error(
                    self::join($path, isset($activity['section_id']) ? 'section_id' : 'section_number'),
                    'a subsection cannot go inside itself.'
                );
            }
        }
    }

    /**
     * Checks the completion object.
     *
     * @param array $completion Completion object.
     * @param string $type Module name.
     * @param \stdClass $course Course, as it will be.
     * @param string $path Path of the object.
     * @return void
     */
    private static function validate_completion(array $completion, string $type, \stdClass $course, string $path): void {
        global $CFG;
        $mode = (string) ($completion['mode'] ?? 'none');
        $conditions = array_filter(['view', 'grade', 'pass_grade'], static fn(string $key): bool => !empty($completion[$key]));
        if (isset($completion['expected']) && $completion['expected'] !== '') {
            dates::parse((string) $completion['expected'], self::join($path, 'expected'));
        }
        if ($mode === 'none') {
            if ($conditions || !empty($completion['expected'])) {
                throw self::error($path, "the conditions and the expected date need the mode 'manual' or 'auto'.");
            }
            return;
        }
        if (empty($CFG->enablecompletion) || empty($course->enablecompletion)) {
            throw self::error($path, 'completion tracking is turned off in this course; turn it on in the course settings '
                . 'first.');
        }
        if (!plugin_supports('mod', $type, FEATURE_COMPLETION, true)) {
            throw self::error($path, "activities of the type '{$type}' do not track completion.");
        }
        if ($mode === 'manual' && $conditions) {
            throw self::error($path, "'" . implode("', '", $conditions) . "' need the mode 'auto'.");
        }
        if (!empty($completion['view']) && !plugin_supports('mod', $type, FEATURE_COMPLETION_TRACKS_VIEWS, false)) {
            throw self::error(self::join($path, 'view'), "the type '{$type}' does not track views.");
        }
        if (
            (!empty($completion['grade']) || !empty($completion['pass_grade']))
                && !plugin_supports('mod', $type, FEATURE_GRADE_HAS_GRADE, false)
        ) {
            throw self::error(self::join($path, 'grade'), "the type '{$type}' has no grade.");
        }
        if (!empty($completion['pass_grade']) && empty($completion['grade'])) {
            throw self::error(self::join($path, 'pass_grade'), "needs 'grade' too.");
        }
    }

    /**
     * Checks the settings of the type: required ones (on a creation), schema and the type's own validate().
     *
     * @param array $activity Activity or changes.
     * @param string $class Type class.
     * @param \stdClass $course Course.
     * @param string $path Path of the activity.
     * @param bool $forupdate Whether these are changes.
     * @return void
     */
    private static function validate_settings(
        array $activity,
        string $class,
        \stdClass $course,
        string $path,
        bool $forupdate
    ): void {
        $settingspath = self::join($path, 'settings');
        if (!array_key_exists('settings', $activity)) {
            if (!$forupdate && $class::required_settings()) {
                throw self::error($settingspath, 'is required, with: ' . implode(', ', $class::required_settings()) . '.');
            }
            return;
        }
        $settings = $activity['settings'];
        if (!is_array($settings) || ($settings !== [] && array_is_list($settings))) {
            throw self::error($settingspath, 'must be an object.');
        }
        if (!$forupdate) {
            foreach ($class::required_settings() as $required) {
                if (!array_key_exists($required, $settings)) {
                    throw self::error(self::join($settingspath, $required), 'is required.');
                }
            }
        }
        $schema = $class::settings_schema();
        if ($forupdate) {
            unset($schema['required']);
        }
        self::check_schema($settings, $schema, $settingspath);
        $instance = new $class();
        self::within($settingspath, static function () use ($instance, $settings, $course): void {
            $instance->validate($settings, $course);
        });
    }

    /**
     * Checks the add-ons: available on this site, made for this type, settings against their schema and, when the
     * activity exists, the add-on's own validate().
     *
     * @param array $activity Activity or changes.
     * @param string $type Module name.
     * @param string $path Path of the activity.
     * @param \cm_info|null $cm Existing activity.
     * @return void
     */
    private static function validate_addons(array $activity, string $type, string $path, ?\cm_info $cm): void {
        if (!array_key_exists('addons', $activity)) {
            return;
        }
        $addonspath = self::join($path, 'addons');
        $addons = $activity['addons'];
        if (!is_array($addons) || ($addons !== [] && array_is_list($addons))) {
            throw self::error($addonspath, 'must be an object.');
        }
        foreach ($addons as $name => $settings) {
            $addonpath = self::join($addonspath, (string) $name);
            $class = type_registry::addon((string) $name);
            if ($class === null || $class::target() !== $type) {
                $names = array_keys(type_registry::addons_for($type));
                throw self::error($addonpath, "is not an add-on of the type '{$type}' on this site. "
                    . ($names ? 'Its add-ons are: ' . implode(', ', $names) . '.' : 'It has none.'));
            }
            if (!is_array($settings) || ($settings !== [] && array_is_list($settings))) {
                throw self::error($addonpath, 'must be an object.');
            }
            self::check_schema($settings, $class::settings_schema(), $addonpath);
            if ($cm !== null) {
                $addon = new $class();
                self::within($addonpath, static function () use ($addon, $settings, $cm): void {
                    $addon->validate($settings, $cm);
                });
            }
        }
    }

    /**
     * Applies the add-ons to an activity that exists.
     *
     * @param array $addons Add-on name => settings, validated.
     * @param \cm_info $cm The activity.
     * @param string $path Path of the activity.
     * @return void
     */
    private static function apply_addons(array $addons, \cm_info $cm, string $path): void {
        foreach ($addons as $name => $settings) {
            $class = type_registry::addon((string) $name);
            if ($class === null || $class::target() !== $cm->modname) {
                throw self::error(self::join(self::join($path, 'addons'), (string) $name), 'is not available here.');
            }
            /** @var activity_addon $addon */
            $addon = new $class();
            $settings = (array) $settings;
            self::within(
                self::join(self::join($path, 'addons'), (string) $name),
                static function () use ($addon, $settings, $cm): void {
                    $addon->validate($settings, $cm);
                    $addon->apply($settings, $cm);
                }
            );
        }
    }

    /**
     * Writes a validated completion object into the module information, replacing the completion settings.
     *
     * @param \stdClass $moduleinfo Module information.
     * @param array $completion Completion object.
     * @param string $path Path of the object.
     * @return void
     */
    private static function apply_completion(\stdClass $moduleinfo, array $completion, string $path): void {
        $mode = self::COMPLETION_MODES[(string) ($completion['mode'] ?? 'none')] ?? COMPLETION_TRACKING_NONE;
        $auto = $mode === COMPLETION_TRACKING_AUTOMATIC;
        $moduleinfo->completion = $mode;
        $moduleinfo->completionview = $auto && !empty($completion['view']) ? COMPLETION_VIEW_REQUIRED
            : COMPLETION_VIEW_NOT_REQUIRED;
        $moduleinfo->completionusegrade = $auto && !empty($completion['grade']) ? 1 : 0;
        $moduleinfo->completionpassgrade = $auto && !empty($completion['grade']) && !empty($completion['pass_grade']) ? 1 : 0;
        $moduleinfo->completiongradeitemnumber = $moduleinfo->completionusegrade ? 0 : null;
        $moduleinfo->completionexpected = $mode !== COMPLETION_TRACKING_NONE && isset($completion['expected'])
            ? dates::parse((string) $completion['expected'], self::join($path, 'expected')) : 0;
    }

    /**
     * On an update that does not change completion, puts back every completion field as it was stored, so neither the
     * type nor the module's update code (for example quiz_process_options(), which clears the minimum attempts when
     * 'completionminattemptsenabled' is missing) can clear a condition: completion, completionview, completionusegrade,
     * completionpassgrade, completiongradeitemnumber, completionexpected and the conditions of the module
     * (completionattemptsexhausted, completionminattempts, completionposts...). A form checkbox 'completionXenabled'
     * that the stored data does not have follows the stored 'completionX'.
     *
     * @param \stdClass $data Module information to save.
     * @param \stdClass $before Module information as stored, before the changes.
     * @return void
     */
    private static function keep_completion(\stdClass $data, \stdClass $before): void {
        foreach (get_object_vars($before) as $field => $value) {
            if (str_starts_with((string) $field, 'completion')) {
                $data->$field = $value;
            }
        }
        foreach (array_keys(get_object_vars($data)) as $field) {
            if (
                preg_match('/^(completion[a-z_]+)enabled$/', (string) $field, $matches) && !property_exists($before, $field)
                    && property_exists($before, $matches[1])
            ) {
                $data->$field = empty($before->{$matches[1]}) ? 0 : 1;
            }
        }
        unset($data->completionunlocked);
    }

    /**
     * Checks the completion of the module information once the type wrote its fields: automatic completion needs a
     * condition, a condition of the type needs automatic completion, the grade to pass needs a grade to pass. On an
     * update, a condition of the type left from before is turned off when the mode stops being automatic.
     *
     * @param \stdClass $moduleinfo Module information.
     * @param string $type Module name.
     * @param string $path Path of the activity.
     * @param \stdClass|null $before Module information before the changes, on an update.
     * @return void
     */
    private static function check_completion_rules(
        \stdClass $moduleinfo,
        string $type,
        string $path,
        ?\stdClass $before
    ): void {
        $rules = self::custom_rules($type);
        $auto = (int) ($moduleinfo->completion ?? 0) === COMPLETION_TRACKING_AUTOMATIC;
        if (!$auto) {
            foreach ($rules as $rule) {
                if (empty($moduleinfo->$rule)) {
                    continue;
                }
                $changed = $before === null || (string) ($before->$rule ?? '') !== (string) $moduleinfo->$rule;
                if ($changed) {
                    throw self::error(self::join($path, 'settings'), "a completion condition of the type needs the "
                        . "completion mode 'auto'.");
                }
                if (!empty($moduleinfo->completionunlocked)) {
                    $moduleinfo->$rule = 0;
                }
            }
            return;
        }
        if ($before !== null && empty($moduleinfo->completionunlocked)) {
            // The completion settings do not change: what is stored is not checked again.
            return;
        }
        $hascondition = !empty($moduleinfo->completionview) || !empty($moduleinfo->completionusegrade);
        foreach ($rules as $rule) {
            $hascondition = $hascondition || !empty($moduleinfo->$rule);
        }
        if (!$hascondition) {
            throw self::error(self::join($path, 'completion'), "the mode 'auto' needs at least one condition: 'view', "
                . "'grade' or a completion condition of the type under 'settings'.");
        }
        if (!empty($moduleinfo->completionpassgrade) && (float) ($moduleinfo->gradepass ?? 0) <= 0) {
            throw self::error(self::join($path, 'completion.pass_grade'), 'needs a grade to pass of the type, above 0.');
        }
    }

    /**
     * Names of the completion conditions a module defines (its custom_completion class).
     *
     * @param string $type Module name.
     * @return string[]
     */
    private static function custom_rules(string $type): array {
        $class = "\\mod_{$type}\\completion\\custom_completion";
        return class_exists($class) && is_subclass_of($class, \core_completion\activity_custom_completion::class)
            ? array_values(array_map('strval', $class::get_defined_custom_rules())) : [];
    }

    /**
     * Id of a grade category of a course by its name, created at the top of the gradebook when the course does not
     * have it (needs moodle/grade:manage).
     *
     * @param \stdClass $course Course record.
     * @param string $name Name sent by the caller.
     * @return int
     */
    private static function grade_category(\stdClass $course, string $name): int {
        $name = self::clean_name($name);
        $categories = \grade_category::fetch_all(['courseid' => (int) $course->id]) ?: [];
        foreach ($categories as $category) {
            if ((int) $category->depth > 1 && trim((string) $category->fullname) === $name) {
                return (int) $category->id;
            }
        }
        require_capability('moodle/grade:manage', \context_course::instance($course->id));
        $category = new \grade_category(['courseid' => (int) $course->id, 'fullname' => $name], false);
        $category->apply_default_settings();
        $category->apply_forced_settings();
        $category->insert();
        return (int) $category->id;
    }

    /**
     * Puts every grade item of the activity in a grade category.
     *
     * @param \stdClass $moduleinfo Module information.
     * @param string $type Module name.
     * @param int $categoryid Grade category id.
     * @return void
     */
    private static function set_grade_category(\stdClass $moduleinfo, string $type, int $categoryid): void {
        $moduleinfo->gradecat = $categoryid;
        foreach (\core_grades\component_gradeitems::get_itemname_mapping_for_component("mod_{$type}") as $number => $name) {
            if ((int) $number > 0 && $name !== '') {
                $moduleinfo->{"gradecat_{$name}"} = $categoryid;
            }
        }
    }

    /**
     * Checks a value against a schema with the validator of the catalogue, naming the value by its path.
     *
     * @param array $value Object to check.
     * @param array $schema Its schema (type object).
     * @param string $path Path; '' checks the members as top-level arguments.
     * @return void
     * @throws tool_exception validation_error.
     */
    private static function check_schema(array $value, array $schema, string $path): void {
        if ($path === '') {
            $problem = schema_validator::validate($value, $schema['properties'] ?? [], (array) ($schema['required'] ?? []));
        } else {
            $problem = schema_validator::validate([$path => $value], [$path => $schema], []);
        }
        if ($problem !== null) {
            throw new tool_exception('validation_error', $problem);
        }
    }

    /**
     * Runs code of a type or an add-on and names the path in its validation errors. A message that starts with the
     * relative path of a field ('chapters[2].title: ...') gets the path of the settings in front of it
     * ('sections[0].activities[1].settings.chapters[2].title: ...'); any other message is prefixed with that path.
     *
     * @param string $path Path of the settings.
     * @param callable $code Code to run.
     * @return void
     */
    private static function within(string $path, callable $code): void {
        try {
            $code();
        } catch (tool_exception $e) {
            $message = $e->getMessage();
            if (
                $e->error_code() !== 'validation_error' || $path === '' || str_starts_with($message, $path)
                    || str_starts_with($message, "'" . $path)
            ) {
                throw $e;
            }
            if (preg_match('/^[a-z_][a-z0-9_]*(\[\d+\])*(\.[a-z_][a-z0-9_]*(\[\d+\])*)*: /', $message)) {
                throw new tool_exception('validation_error', $path . '.' . $message);
            }
            throw new tool_exception('validation_error', $path . ': ' . $message);
        }
    }

    /**
     * Completion object in one line.
     *
     * @param array $completion Completion object.
     * @return string
     */
    private static function describe_completion(array $completion): string {
        $mode = (string) ($completion['mode'] ?? 'none');
        if ($mode === 'none') {
            return 'Completion: not tracked.';
        }
        if ($mode === 'manual') {
            $line = 'Completion: marked by the student.';
        } else {
            $conditions = [];
            if (!empty($completion['view'])) {
                $conditions[] = 'view it';
            }
            if (!empty($completion['pass_grade'])) {
                $conditions[] = 'receive a passing grade';
            } else if (!empty($completion['grade'])) {
                $conditions[] = 'receive a grade';
            }
            $line = 'Completion: automatic' . ($conditions ? ', the student must ' . implode(' and ', $conditions) : '')
                . ' (plus the conditions of the type, if any).';
        }
        if (!empty($completion['expected'])) {
            try {
                $line .= ' Expected by ' . dates::shown(dates::parse((string) $completion['expected'], 'expected')) . '.';
            } catch (tool_exception $e) {
                $line .= ' Expected date not valid.';
            }
        }
        return $line;
    }

    /**
     * Name or other one-line text written by the caller, as it will be stored.
     *
     * @param string $text Text.
     * @return string
     */
    private static function clean_name(string $text): string {
        $text = text_sanitizer::clean_plain(preg_replace('/\s+/u', ' ', $text), self::MAX_NAME);
        return trim(clean_param($text, PARAM_TEXT));
    }

    /**
     * ID number as it will be stored.
     *
     * @param string $text ID number sent.
     * @return string
     */
    private static function clean_idnumber(string $text): string {
        return \core_text::substr(
            trim(clean_param(text_sanitizer::clean_plain($text, self::MAX_IDNUMBER), PARAM_RAW_TRIMMED)),
            0,
            self::MAX_IDNUMBER
        );
    }

    /**
     * First characters of a text on one line.
     *
     * @param string $text Text.
     * @param int $max Maximum length.
     * @return string
     */
    private static function excerpt(string $text, int $max): string {
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));
        return \core_text::strlen($text) > $max ? rtrim(\core_text::substr($text, 0, $max - 3)) . '...' : $text;
    }

    /**
     * A member name sent by the caller, safe to echo.
     *
     * @param string $key Name.
     * @return string
     */
    private static function safe_key(string $key): string {
        return substr((string) preg_replace('/[^A-Za-z0-9_.-]/', '?', $key), 0, 40);
    }

    /**
     * Path of a member.
     *
     * @param string $path Path of the parent; '' at the top level.
     * @param string $member Member.
     * @return string
     */
    private static function join(string $path, string $member): string {
        return $path === '' ? $member : "{$path}.{$member}";
    }

    /**
     * Validation error naming a path.
     *
     * @param string $path Path.
     * @param string $message Message.
     * @return tool_exception
     */
    private static function error(string $path, string $message): tool_exception {
        return new tool_exception('validation_error', ($path === '' ? '' : $path . ': ') . $message);
    }

    /**
     * Libraries of the core used to create and change modules.
     *
     * @return void
     */
    private static function require_libraries(): void {
        global $CFG;
        require_once($CFG->dirroot . '/course/lib.php');
        require_once($CFG->dirroot . '/course/modlib.php');
        require_once($CFG->libdir . '/completionlib.php');
        require_once($CFG->libdir . '/gradelib.php');
    }
}
