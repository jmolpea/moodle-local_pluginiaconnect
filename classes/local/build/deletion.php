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

use core_courseformat\formatactions;
use local_pluginiaconnect\local\guardrail\text_sanitizer;
use local_pluginiaconnect\local\tool\tool_exception;

/**
 * Deletion of what the connector built (amendment 4, E4-2, B14 delete_built_item). The only code of the connector that
 * removes anything from a course; the tools never do it themselves (a static test forbids delete calls under
 * classes/local/tool/).
 *
 * Rules, all checked again right before anything is removed:
 * - only a section, an activity or an enrolment method recorded in the provenance table (provenance::is_built());
 *   never a course, a user, a grade nor anything else;
 * - never section 0, nor a section delegated to a subsection (it goes with its activity);
 * - an activity is refused when its type is not in the whitelist (its data cannot be checked) or when it holds data
 *   of users: what the type class says (has_user_data()) plus, for every type, grades and completion states;
 * - a subsection takes the activities inside it with it, so each of them must pass the same rules;
 * - a section is refused when it holds any activity not built by the connector or any activity with data of users;
 * - an enrolment method is refused while anybody is enrolled through it.
 *
 * Activities are removed with course_delete_module(), synchronously, so the recycle bin of the course keeps them
 * when it is on. A section is emptied first (its activities, then its summary) and removed with course_delete_section()
 * without forcing, so the core itself refuses a section that is not empty. An enrolment method is removed with the
 * plugin's delete_instance(). The capabilities are those of the pages of the site: moodle/course:manageactivities in
 * each activity; moodle/course:update and moodle/course:movesections for a section (course_can_delete_section()); and
 * moodle/course:enrolconfig, enrol/NAME:config and the plugin's can_delete_instance() for an enrolment method.
 *
 * No transaction of its own: the tool pipeline runs the change inside one.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class deletion {
    /** @var string[] Kinds of item that can be deleted, the same as the provenance types. */
    public const TYPES = [provenance::SECTION, provenance::ACTIVITY, provenance::ENROL];

    /** @var string Message for an item that does not exist, or not in a course. */
    private const NOT_FOUND = 'The requested item was not found or is not visible to you.';

    /**
     * Context an item belongs to, for the permission checks of the pipeline: the module for an activity, the course
     * for a section or an enrolment method.
     *
     * @param string $type One of TYPES.
     * @param int $id Id of the course section, course module or enrolment instance.
     * @return \context
     * @throws tool_exception not_found.
     */
    public static function context_for(string $type, int $id): \context {
        global $DB;
        switch ($type) {
            case provenance::ACTIVITY:
                $courseid = $DB->get_field('course_modules', 'course', ['id' => $id, 'deletioninprogress' => 0]);
                if (!$courseid || (int) $courseid === SITEID) {
                    throw new tool_exception('not_found', self::NOT_FOUND);
                }
                return \context_module::instance($id);
            case provenance::SECTION:
                $courseid = $DB->get_field('course_sections', 'course', ['id' => $id]);
                break;
            case provenance::ENROL:
                $courseid = $DB->get_field('enrol', 'courseid', ['id' => $id]);
                break;
            default:
                throw new tool_exception('validation_error', "item_type: must be one of: " . implode(', ', self::TYPES) . '.');
        }
        if (!$courseid || (int) $courseid === SITEID || !$DB->record_exists('course', ['id' => $courseid])) {
            throw new tool_exception('not_found', self::NOT_FOUND);
        }
        return \context_course::instance((int) $courseid);
    }

    /**
     * Checks that an item can be deleted and works out everything that the deletion removes.
     *
     * @param string $type One of TYPES.
     * @param int $id Id of the course section, course module or enrolment instance.
     * @return array type, id, course (record), name (plain text), number (section number, or null), instance
     *               (enrolment record, or null), activities (list of ['cm' => cm_info, 'parent' => cmid or null], children
     *               of a subsection before the subsection itself).
     * @throws tool_exception not_found, conflict or validation_error; required_capability_exception.
     */
    public static function plan(string $type, int $id): array {
        global $CFG;
        require_once($CFG->dirroot . '/course/lib.php');
        require_once($CFG->libdir . '/enrollib.php');
        switch ($type) {
            case provenance::ACTIVITY:
                return self::plan_activity($id);
            case provenance::SECTION:
                return self::plan_section($id);
            case provenance::ENROL:
                return self::plan_enrol($id);
        }
        throw new tool_exception('validation_error', "item_type: must be one of: " . implode(', ', self::TYPES) . '.');
    }

    /**
     * Plain-text lines that say exactly what will be deleted, ending with the DELETE warning. Built from the plan only,
     * so the same plan always gives the same text.
     *
     * @param array $plan Result of plan().
     * @return string[]
     */
    public static function describe(array $plan): array {
        $course = "'" . self::course_name($plan['course']) . "'";
        $lines = [];
        $activities = $plan['activities'];
        switch ($plan['type']) {
            case provenance::ACTIVITY:
                $main = end($activities)['cm'];
                $lines[] = "Delete the activity '" . self::cm_name($main) . "' (" . self::type_title($main->modname)
                    . ', cmid ' . (int) $main->id . ") of the course {$course}.";
                if (count($activities) > 1) {
                    $lines[] = 'It is a subsection: the ' . (count($activities) - 1) . ' activities inside it are deleted '
                        . 'too:';
                    foreach (array_slice($activities, 0, -1) as $item) {
                        $lines[] = '- ' . self::cm_line($item['cm']);
                    }
                }
                break;
            case provenance::SECTION:
                $lines[] = "Delete the section '{$plan['name']}' (number {$plan['number']}, id {$plan['id']}) of the "
                    . "course {$course}" . ($activities ? ' and the ' . count($activities) . ' activities in it:' : '. '
                    . 'It has no activities.');
                foreach ($activities as $item) {
                    $lines[] = ($item['parent'] ? '  - ' : '- ') . self::cm_line($item['cm'])
                        . ($item['parent'] ? ' (inside the subsection above)' : '');
                }
                break;
            default:
                $lines[] = "Delete the enrolment method '{$plan['name']}' (" . (string) $plan['instance']->enrol
                    . ", id {$plan['id']}) of the course {$course}. Nobody is enrolled through it.";
        }
        $what = [provenance::ACTIVITY => 'this activity', provenance::SECTION => 'this section',
            provenance::ENROL => 'this enrolment method'][$plan['type']];
        $warning = "WARNING: DELETE. This removes {$what}"
            . ($plan['type'] !== provenance::ENROL && $activities ? ' and every activity listed, with their content' : '')
            . '. It was created by this connection and holds no data of students.';
        if ($activities) {
            $warning .= self::recycle_bin_on()
                ? ' The activities go to the recycle bin of the course, from where they can be restored for a while.'
                : ' The recycle bin is off on this site: the activities cannot be restored.';
        }
        if ($plan['type'] !== provenance::ACTIVITY) {
            $warning .= ' The ' . ($plan['type'] === provenance::SECTION ? 'section' : 'enrolment method')
                . ' itself cannot be restored.';
        }
        $lines[] = $warning;
        return array_map(static fn(string $line): string => text_sanitizer::clean_plain($line, 1000), $lines);
    }

    /**
     * Deletes what a plan describes and forgets it in the provenance table. The plan must come from plan() in the
     * same request: the tool plans again right before calling this.
     *
     * @param array $plan Result of plan().
     * @return array type, id, course_id, name, activities_deleted (count), recycle_bin (whether the activities went to
     *               the recycle bin).
     */
    public static function apply(array $plan): array {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/course/lib.php');
        $course = $plan['course'];
        $recycle = self::recycle_bin_on();

        if ($plan['type'] === provenance::ENROL) {
            $instance = $plan['instance'];
            // Checked again: an enrolment made since the plan stops the deletion.
            if ($DB->record_exists('user_enrolments', ['enrolid' => $instance->id])) {
                throw new tool_exception('conflict', 'Somebody is now enrolled through this enrolment method, so it cannot '
                    . 'be deleted.');
            }
            $plugin = enrol_get_plugin((string) $instance->enrol);
            $plugin->delete_instance($instance);
            provenance::forget(provenance::ENROL, (int) $instance->id);
            return self::outcome($plan, 0, false);
        }

        foreach ($plan['activities'] as $item) {
            $cmid = (int) $item['cm']->id;
            $cmactions = formatactions::cm($course);
            if (method_exists($cmactions, 'delete')) {
                // Moodle 5.2 and later: course_delete_module() is deprecated in favour of the format action.
                $cmactions->delete($cmid, false);
            } else {
                course_delete_module($cmid, false);
            }
            provenance::forget(provenance::ACTIVITY, $cmid);
        }
        rebuild_course_cache((int) $course->id, true);

        if ($plan['type'] === provenance::SECTION) {
            $section = get_fast_modinfo((int) $course->id)->get_section_info_by_id((int) $plan['id']);
            if (!$section) {
                throw new tool_exception('not_found', self::NOT_FOUND);
            }
            if (trim((string) $section->summary) !== '') {
                // The core only deletes an empty section without forcing, and a summary counts as content.
                formatactions::section($course)->update($section, ['summary' => '', 'summaryformat' => FORMAT_HTML]);
                $section = get_fast_modinfo((int) $course->id)->get_section_info_by_id((int) $plan['id']);
            }
            if (!$section || !course_delete_section($course, $section, false, false)) {
                throw new tool_exception('conflict', 'The course format did not allow deleting this section.');
            }
            provenance::forget(provenance::SECTION, (int) $plan['id']);
        }
        return self::outcome($plan, count($plan['activities']), $recycle && (bool) $plan['activities']);
    }

    /**
     * Whether an activity holds data of users: what its type class says, plus grades and completion states for every
     * type. Null when the type is not in the whitelist of this site, so the data cannot be checked (then it is never
     * deleted).
     *
     * @param \cm_info $cm Course module.
     * @return bool|null
     */
    public static function has_user_data(\cm_info $cm): ?bool {
        global $DB;
        $type = activity_service::type_for($cm->modname);
        if ($type === null) {
            return null;
        }
        if ($type->has_user_data($cm)) {
            return true;
        }
        $graded = $DB->record_exists_sql(
            'SELECT 1
               FROM {grade_grades} gg
               JOIN {grade_items} gi ON gi.id = gg.itemid
              WHERE gi.courseid = :courseid AND gi.itemtype = :itemtype AND gi.itemmodule = :itemmodule
                    AND gi.iteminstance = :iteminstance
                    AND (gg.finalgrade IS NOT NULL OR gg.rawgrade IS NOT NULL)',
            ['courseid' => (int) $cm->course, 'itemtype' => 'mod', 'itemmodule' => $cm->modname,
                'iteminstance' => (int) $cm->instance]
        );
        if ($graded) {
            return true;
        }
        return $DB->record_exists_select(
            'course_modules_completion',
            'coursemoduleid = :cmid AND completionstate > 0',
            ['cmid' => (int) $cm->id]
        );
    }

    /**
     * Whether the recycle bin of courses is on: deleted activities can then be restored from it.
     *
     * @return bool
     */
    public static function recycle_bin_on(): bool {
        return class_exists(\tool_recyclebin\course_bin::class) && \tool_recyclebin\course_bin::is_enabled();
    }

    /**
     * Plan of an activity.
     *
     * @param int $id Course module id.
     * @return array
     */
    private static function plan_activity(int $id): array {
        global $DB;
        $record = $DB->get_record('course_modules', ['id' => $id, 'deletioninprogress' => 0]);
        if (!$record || (int) $record->course === SITEID) {
            throw new tool_exception('not_found', self::NOT_FOUND);
        }
        $course = $DB->get_record('course', ['id' => $record->course], '*', MUST_EXIST);
        $cm = self::cm($course, $id);
        $activities = [];
        self::collect($course, $cm, null, $activities);
        return [
            'type' => provenance::ACTIVITY, 'id' => $id, 'course' => $course, 'name' => self::cm_name($cm),
            'number' => null, 'instance' => null, 'activities' => $activities,
        ];
    }

    /**
     * Plan of a section.
     *
     * @param int $id Course section id.
     * @return array
     */
    private static function plan_section(int $id): array {
        global $DB;
        $record = $DB->get_record('course_sections', ['id' => $id]);
        if (!$record || (int) $record->course === SITEID) {
            throw new tool_exception('not_found', self::NOT_FOUND);
        }
        $course = $DB->get_record('course', ['id' => $record->course], '*', MUST_EXIST);
        $modinfo = get_fast_modinfo($course);
        $section = $modinfo->get_section_info_by_id($id);
        if (!$section) {
            throw new tool_exception('not_found', self::NOT_FOUND);
        }
        $context = \context_course::instance((int) $course->id);
        require_capability('moodle/course:update', $context);
        require_capability('moodle/course:movesections', $context);
        if ((int) $section->section === 0) {
            throw new tool_exception('conflict', 'The general section (number 0) can never be deleted.');
        }
        if (!empty($section->component)) {
            throw new tool_exception('conflict', 'This section belongs to a subsection activity: delete that activity '
                . 'instead.');
        }
        if (!provenance::is_built(provenance::SECTION, $id)) {
            throw new tool_exception('conflict', 'This section was not created by this connection, so it cannot be deleted '
                . 'here. Only what the connection itself created can be deleted.');
        }
        if (!course_get_format($course)->can_delete_section($section)) {
            throw new tool_exception('conflict', 'The format of this course does not allow deleting this section.');
        }
        // Every module of the section, also those the course page leaves out (a deletion in progress).
        $stored = $DB->get_fieldset_select('course_modules', 'id', 'section = :section', ['section' => $id]);
        $listed = array_map('intval', $modinfo->sections[(int) $section->section] ?? []);
        if (array_diff(array_map('intval', $stored), $listed)) {
            throw new tool_exception('conflict', 'An activity of this section is still being deleted; try again later.');
        }
        $activities = [];
        foreach ($listed as $cmid) {
            self::collect($course, self::cm($course, $cmid), null, $activities);
        }
        return [
            'type' => provenance::SECTION, 'id' => $id, 'course' => $course,
            'name' => self::label(course_get_format($course)->get_section_name($section)),
            'number' => (int) $section->section, 'instance' => null, 'activities' => $activities,
        ];
    }

    /**
     * Plan of an enrolment method.
     *
     * @param int $id Enrolment instance id.
     * @return array
     */
    private static function plan_enrol(int $id): array {
        global $DB;
        $instance = $DB->get_record('enrol', ['id' => $id]);
        if (!$instance || (int) $instance->courseid === SITEID) {
            throw new tool_exception('not_found', self::NOT_FOUND);
        }
        $course = $DB->get_record('course', ['id' => $instance->courseid], '*', MUST_EXIST);
        $context = \context_course::instance((int) $course->id);
        $plugin = enrol_get_plugin((string) $instance->enrol);
        if (!$plugin) {
            throw new tool_exception('conflict', 'The plugin of this enrolment method is not installed, so it cannot be '
                . 'deleted here.');
        }
        // What the connector did not build is refused first, whatever the permissions of the user.
        if (!provenance::is_built(provenance::ENROL, $id)) {
            throw new tool_exception('conflict', 'This enrolment method was not created by this connection, so it cannot be '
                . 'deleted here. Only what the connection itself created can be deleted.');
        }
        require_capability('moodle/course:enrolconfig', $context);
        require_capability('enrol/' . $instance->enrol . ':config', $context);
        if (!$plugin->can_delete_instance($instance)) {
            throw new tool_exception('permission_denied', 'You cannot delete this enrolment method.');
        }
        $enrolled = $DB->count_records('user_enrolments', ['enrolid' => $id]);
        if ($enrolled > 0) {
            throw new tool_exception('conflict', "{$enrolled} people are enrolled through this enrolment method, so it "
                . "cannot be deleted. It can be switched off with 'set_enrolment_method_status' instead.");
        }
        return [
            'type' => provenance::ENROL, 'id' => $id, 'course' => $course,
            'name' => self::label((string) $plugin->get_instance_name($instance)), 'number' => null,
            'instance' => $instance, 'activities' => [],
        ];
    }

    /**
     * Adds an activity to the list of what is deleted, after the activities inside it (a subsection), checking the
     * rules on each one.
     *
     * @param \stdClass $course Course record.
     * @param \cm_info $cm Course module.
     * @param int|null $parent Course module id of the subsection it is in, if any.
     * @param array $activities List, changed in place.
     * @return void
     */
    private static function collect(\stdClass $course, \cm_info $cm, ?int $parent, array &$activities): void {
        require_capability('moodle/course:manageactivities', \context_module::instance($cm->id));
        $name = "The activity '" . self::cm_name($cm) . "' (cmid " . (int) $cm->id . ')';
        if (!empty($cm->deletioninprogress)) {
            throw new tool_exception('conflict', "{$name} is already being deleted.");
        }
        if (!provenance::is_built(provenance::ACTIVITY, (int) $cm->id)) {
            throw new tool_exception('conflict', "{$name} was not created by this connection, so it cannot be deleted "
                . 'here. Only what the connection itself created can be deleted.');
        }
        $userdata = self::has_user_data($cm);
        if ($userdata === null) {
            throw new tool_exception('conflict', "{$name} is of a type this connection cannot check for data of students, "
                . 'so it cannot be deleted here.');
        }
        if ($userdata) {
            throw new tool_exception('conflict', "{$name} holds data of students (submissions, attempts, posts, answers, "
                . 'grades or completion), so it cannot be deleted. It can be hidden instead.');
        }
        $own = activity_service::subsection_section($cm);
        if ($own !== null) {
            $modinfo = get_fast_modinfo($course);
            foreach ($modinfo->sections[(int) $own->section] ?? [] as $childid) {
                self::collect($course, self::cm($course, (int) $childid), (int) $cm->id, $activities);
            }
        }
        $activities[] = ['cm' => $cm, 'parent' => $parent];
    }

    /**
     * A course module of a course.
     *
     * @param \stdClass $course Course record.
     * @param int $cmid Course module id.
     * @return \cm_info
     */
    private static function cm(\stdClass $course, int $cmid): \cm_info {
        try {
            return get_fast_modinfo($course)->get_cm($cmid);
        } catch (\moodle_exception $e) {
            throw new tool_exception('not_found', self::NOT_FOUND);
        }
    }

    /**
     * Result of a deletion.
     *
     * @param array $plan Plan.
     * @param int $count Activities deleted.
     * @param bool $recycled Whether they went to the recycle bin.
     * @return array
     */
    private static function outcome(array $plan, int $count, bool $recycled): array {
        return [
            'type' => (string) $plan['type'],
            'id' => (int) $plan['id'],
            'course_id' => (int) $plan['course']->id,
            'name' => (string) $plan['name'],
            'activities_deleted' => $count,
            'recycle_bin' => $recycled,
        ];
    }

    /**
     * One line naming an activity.
     *
     * @param \cm_info $cm Course module.
     * @return string
     */
    private static function cm_line(\cm_info $cm): string {
        return "'" . self::cm_name($cm) . "' (" . self::type_title($cm->modname) . ', cmid ' . (int) $cm->id . ')';
    }

    /**
     * Name of an activity as plain text.
     *
     * @param \cm_info $cm Course module.
     * @return string
     */
    private static function cm_name(\cm_info $cm): string {
        return self::label($cm->get_formatted_name());
    }

    /**
     * Title of a type of activity.
     *
     * @param string $modname Module name.
     * @return string
     */
    private static function type_title(string $modname): string {
        $class = type_registry::get($modname);
        return $class !== null ? $class::title() : $modname;
    }

    /**
     * Name of a course as plain text.
     *
     * @param \stdClass $course Course record.
     * @return string
     */
    private static function course_name(\stdClass $course): string {
        return self::label(format_string(
            (string) $course->fullname,
            true,
            ['context' => \context_course::instance((int) $course->id)]
        ));
    }

    /**
     * Plain text of a name that Moodle formatted for HTML.
     *
     * @param string|null $text Formatted name.
     * @return string
     */
    private static function label(?string $text): string {
        $text = html_entity_decode(strip_tags((string) $text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return text_sanitizer::clean_plain((string) preg_replace('/\s+/u', ' ', $text), 500);
    }
}
