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

use local_pluginiaconnect\local\guardrail\text_sanitizer;
use local_pluginiaconnect\local\tool\tool_exception;

/**
 * Course part of the course-building connection (amendment 4): a new course (inside a plan) and the settings of a
 * course (B6 update_course_settings and the 'course' member of a plan). One class for both, so there is only one way
 * of doing each thing.
 *
 * It never opens a transaction: the tool pipeline and apply_course_plan already run inside one. Capabilities are
 * checked with require_capability() on the context they belong to, both when validating and when applying.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class course_service {
    /** @var string[] Course formats that can be chosen (B6: never singleactivity nor others). */
    public const FORMATS = ['topics', 'weeks'];

    /** @var string[] Settings that can be changed, in the order they are described. */
    public const SETTINGS = ['summary', 'format', 'start_date', 'end_date', 'enable_completion', 'show_grades',
        'show_activity_reports', 'forced_language', 'visible'];

    /**
     * JSON schema of the course settings (B6), as an object. update_course_settings puts its properties at the top
     * level of its arguments; a plan uses the object as its 'course' member.
     *
     * @return array
     */
    public static function settings_schema(): array {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'description' => 'Settings of the course; only the ones sent change.',
            'properties' => [
                'summary' => [
                    'type' => 'string', 'maxLength' => limits::MAX_HTML_CHARS,
                    'description' => "Course summary as HTML (cleaned by the site); '' empties it. Images only from "
                        . 'https addresses.',
                ],
                'format' => [
                    'type' => 'string', 'enum' => self::FORMATS,
                    'description' => "Course format: 'topics' (sections by topic) or 'weeks' (one section per week "
                        . 'from the start date).',
                ],
                'start_date' => [
                    'type' => 'string', 'format' => 'date-time', 'maxLength' => 40,
                    'description' => 'Course start date (ISO 8601 with time zone).',
                ],
                'end_date' => [
                    'type' => 'string', 'maxLength' => 40,
                    'description' => "Course end date (ISO 8601 with time zone); '' removes it. It must be later than "
                        . 'the start date.',
                ],
                'enable_completion' => [
                    'type' => 'boolean',
                    'description' => 'Whether activity completion is tracked in the course. Restrictions by completion '
                        . 'need it.',
                ],
                'show_grades' => ['type' => 'boolean', 'description' => 'Whether students see their grades in the course.'],
                'show_activity_reports' => [
                    'type' => 'boolean', 'description' => 'Whether students see their own activity reports.',
                ],
                'forced_language' => [
                    'type' => 'string', 'maxLength' => 30, 'pattern' => '^([a-z][a-z0-9_]*)?$',
                    'description' => "Language forced in the course, as a language code installed on the site (for "
                        . "example 'es' or 'en'); '' lets each user choose.",
                ],
                'visible' => [
                    'type' => 'boolean',
                    'description' => 'Whether the course is visible to students. Making it visible lets every enrolled '
                        . 'student in.',
                ],
            ],
        ];
    }

    /**
     * JSON schema of a new course inside a plan.
     *
     * @return array
     */
    public static function new_course_schema(): array {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['category_id', 'full_name', 'short_name'],
            'description' => 'A new, empty course created hidden in a category the user manages.',
            'properties' => [
                'category_id' => [
                    'type' => 'integer', 'minimum' => 1,
                    'description' => "Category to create the course in, as returned by 'list_categories'.",
                ],
                'full_name' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 254, 'description' => 'Full name.'],
                'short_name' => [
                    'type' => 'string', 'minLength' => 1, 'maxLength' => 100,
                    'description' => 'Short name. It must not be in use by another course.',
                ],
            ],
        ];
    }

    /**
     * Checks a new course: the category, the permission to create courses in it and the names.
     *
     * @param array $new New course (new_course_schema()).
     * @param string $path Path of the object, e.g. 'new_course'.
     * @return void
     * @throws tool_exception validation_error, not_found or conflict.
     */
    public static function validate_new_course(array $new, string $path): void {
        self::new_course_plan($new, $path);
    }

    /**
     * Creates a new course with the defaults of the site, as the course form of course/edit.php starts one (course
     * defaults of the administration, get_config('moodlecourse')), but always hidden. Like course/edit.php, a creator
     * who could not edit the new course is enrolled in it with the role for creators of new courses.
     *
     * The format is the default of the site when it is one of FORMATS and switched on, otherwise the first of FORMATS
     * that is switched on: a plan only works with sections. A plan passes $numsections = 0 and creates its own sections.
     *
     * @param array $new New course (new_course_schema()).
     * @param int|null $numsections Number of empty sections to create besides the general one; null for the default
     *                              of the site.
     * @return \stdClass Course record.
     */
    public static function create(array $new, ?int $numsections = null): \stdClass {
        global $CFG, $DB, $USER;
        require_once($CFG->dirroot . '/course/lib.php');
        require_once($CFG->libdir . '/completionlib.php');
        $plan = self::new_course_plan($new, '');
        $config = get_config('moodlecourse');
        $categorycontext = \context_coursecat::instance((int) $plan['category']->id);

        $format = (string) ($config->format ?? '');
        $enabled = \core_plugin_manager::instance()->get_enabled_plugins('format') ?? [];
        if (!in_array($format, self::FORMATS, true) || !array_key_exists($format, $enabled)) {
            $format = 'topics';
            foreach (self::FORMATS as $candidate) {
                if (array_key_exists($candidate, $enabled)) {
                    $format = $candidate;
                    break;
                }
            }
        }
        $sections = $numsections ?? (int) ($config->numsections ?? 0);
        // The form proposes the next midnight of the user as the start date.
        $start = (new \DateTime())->setTimestamp(usergetmidnight(time()))->modify('+1 day')->getTimestamp();

        // Hidden whatever the site default is: showing it is a decision made separately and always warned.
        $data = (object) [
            'fullname' => $plan['fullname'],
            'shortname' => $plan['shortname'],
            'category' => (int) $plan['category']->id,
            'visible' => 0,
            'format' => $format,
            'numsections' => max(0, $sections),
            'startdate' => $start,
            'newsitems' => (int) ($config->newsitems ?? 5),
            'showgrades' => (int) ($config->showgrades ?? 1),
            'showreports' => (int) ($config->showreports ?? 0),
            'showactivitydates' => (int) ($config->showactivitydates ?? 1),
            'maxbytes' => (int) ($config->maxbytes ?? 0),
            'groupmode' => (int) ($config->groupmode ?? NOGROUPS),
            'groupmodeforce' => (int) ($config->groupmodeforce ?? 0),
            'enablecompletion' => \completion_info::is_enabled_for_site() ? (int) ($config->enablecompletion ?? 0) : 0,
        ];
        if ($data->enablecompletion) {
            $data->showcompletionconditions = (int) ($config->showcompletionconditions ?? COMPLETION_SHOW_CONDITIONS);
        }
        if (!empty($config->courseenddateenabled)) {
            // As the format proposes it: weeks end after their sections, other formats after the default duration.
            $duration = (int) ($config->courseduration ?? 0) ?: YEARSECS;
            $end = $format === 'weeks' ? $start + $data->numsections * WEEKSECS : $start + $duration;
            if ($end > $start) {
                $data->enddate = $end;
            }
        }
        $lang = (string) ($config->lang ?? '');
        if (
            $lang !== '' && array_key_exists($lang, get_string_manager()->get_list_of_translations())
            && guess_if_creator_will_have_course_capability('moodle/course:setforcedlanguage', $categorycontext)
        ) {
            $data->lang = $lang;
        }
        if (!empty($CFG->legacyfilesinnewcourses)) {
            $data->legacyfiles = (int) ($config->legacyfiles ?? 0);
        }
        $course = create_course($data);

        // Like course/edit.php: a creator who cannot manage the new course is enrolled with the creators' role.
        $context = \context_course::instance((int) $course->id);
        $enrol = is_siteadmin($USER->id) ? !empty($CFG->enroladminnewcourse) : !is_viewing($context, null, 'moodle/role:assign');
        if (!empty($CFG->creatornewroleid) && $enrol && !is_enrolled($context, null, 'moodle/role:assign')) {
            enrol_try_internal_enrol((int) $course->id, (int) $USER->id, (int) $CFG->creatornewroleid);
        }
        return $DB->get_record('course', ['id' => $course->id], '*', MUST_EXIST);
    }

    /**
     * Checks course settings.
     *
     * @param array $settings Settings (settings_schema()).
     * @param \stdClass|null $course The course, or null when it will be created by the same plan.
     * @param string $path Path of the settings object, e.g. 'course'; '' for the top level of a tool.
     * @return void
     * @throws tool_exception validation_error, or required_capability_exception.
     */
    public static function validate_settings(array $settings, ?\stdClass $course, string $path): void {
        self::settings_plan($settings, $course, $path);
    }

    /**
     * Plain-text lines describing a change of settings, with the warnings the server must show.
     *
     * @param array $settings Settings (validated).
     * @param \stdClass|null $course The course, or null when it will be created by the same plan.
     * @return string[]
     */
    public static function describe_settings(array $settings, ?\stdClass $course): array {
        $lines = [];
        $yesno = fn(bool $value): string => $value ? 'yes' : 'no';
        if (array_key_exists('summary', $settings)) {
            $text = text_sanitizer::to_plain((string) $settings['summary']);
            $lines[] = $text === '' ? 'Course summary: emptied.'
                : 'Course summary: replaced (' . \core_text::strlen($text) . ' characters of text).';
        }
        if (array_key_exists('format', $settings)) {
            $lines[] = 'Course format: ' . ($settings['format'] === 'weeks' ? 'weekly sections' : 'topic sections') . '.';
        }
        foreach (['start_date' => 'Start date', 'end_date' => 'End date'] as $key => $label) {
            if (array_key_exists($key, $settings)) {
                $timestamp = self::date_or_zero($settings[$key]);
                $lines[] = $label . ': ' . ($timestamp ? dates::shown($timestamp) : 'none') . '.';
            }
        }
        if (array_key_exists('enable_completion', $settings)) {
            $lines[] = 'Completion tracking: ' . ($settings['enable_completion'] ? 'on' : 'off') . '.';
        }
        if (array_key_exists('show_grades', $settings)) {
            $lines[] = 'Students see their grades: ' . $yesno((bool) $settings['show_grades']) . '.';
        }
        if (array_key_exists('show_activity_reports', $settings)) {
            $lines[] = 'Students see their activity reports: ' . $yesno((bool) $settings['show_activity_reports']) . '.';
        }
        if (array_key_exists('forced_language', $settings)) {
            $code = (string) $settings['forced_language'];
            $languages = get_string_manager()->get_list_of_translations();
            $lines[] = 'Forced language: ' . ($code === '' ? 'none, each user chooses'
                : text_sanitizer::clean_plain((string) ($languages[$code] ?? $code), 100) . " ({$code})") . '.';
        }
        if (array_key_exists('visible', $settings)) {
            $visible = (bool) $settings['visible'];
            $wasvisible = $course !== null && !empty($course->visible);
            $lines[] = 'Course visibility: ' . ($visible ? 'visible to students' : 'hidden from students') . '.';
            if ($visible && !$wasvisible) {
                $lines[] = 'WARNING: the course will become visible: every enrolled student will be able to enter it '
                    . 'and see everything in it that is not hidden.';
            }
        }
        return $lines;
    }

    /**
     * Applies course settings with update_course(). The course object is refreshed with the stored values.
     *
     * @param \stdClass $course Course record; refreshed in place.
     * @param array $settings Settings (validated).
     * @return void
     */
    public static function update_settings(\stdClass $course, array $settings): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/course/lib.php');
        $plan = self::settings_plan($settings, $course, '');
        if ($plan) {
            $data = (object) (['id' => (int) $course->id] + $plan);
            update_course($data);
        }
        $fresh = $DB->get_record('course', ['id' => $course->id], '*', MUST_EXIST);
        foreach (get_object_vars($fresh) as $field => $value) {
            $course->$field = $value;
        }
    }

    /**
     * Checks a new course and returns what create() needs.
     *
     * @param array $new New course.
     * @param string $path Path of the object.
     * @return array category, fullname, shortname.
     */
    private static function new_course_plan(array $new, string $path): array {
        global $DB;
        foreach (array_keys($new) as $key) {
            if (!in_array($key, ['category_id', 'full_name', 'short_name'], true)) {
                throw self::error($path, 'has an unknown member; the members are category_id, full_name, short_name.');
            }
        }
        $categoryid = $new['category_id'] ?? null;
        if (!is_int($categoryid) || $categoryid < 1) {
            throw self::error(self::join($path, 'category_id'), 'must be the id of a course category.');
        }
        $category = \core_course_category::get($categoryid, IGNORE_MISSING);
        if (!$category) {
            throw new tool_exception('not_found', "Category {$categoryid} was not found or is not visible to you.");
        }
        require_capability('moodle/course:create', \context_coursecat::instance($category->id));
        $fullname = text_sanitizer::clean_plain((string) ($new['full_name'] ?? ''), 254);
        $shortname = text_sanitizer::clean_plain((string) ($new['short_name'] ?? ''), 100);
        if ($fullname === '') {
            throw self::error(self::join($path, 'full_name'), 'must contain visible text.');
        }
        if ($shortname === '') {
            throw self::error(self::join($path, 'short_name'), 'must contain visible text.');
        }
        if ($DB->record_exists('course', ['shortname' => $shortname])) {
            throw new tool_exception('conflict', self::join($path, 'short_name') . ': already in use by another course.');
        }
        return ['category' => $category, 'fullname' => $fullname, 'shortname' => $shortname];
    }

    /**
     * Checks course settings and returns the fields of the course table to write.
     *
     * @param array $settings Settings.
     * @param \stdClass|null $course The course, or null when it does not exist yet.
     * @param string $path Path of the settings object.
     * @return array Field => value for update_course().
     */
    private static function settings_plan(array $settings, ?\stdClass $course, string $path): array {
        global $CFG;
        foreach (array_keys($settings) as $key) {
            if (!in_array($key, self::SETTINGS, true)) {
                throw self::error($path, 'has an unknown member; the members are ' . implode(', ', self::SETTINGS) . '.');
            }
        }
        $context = $course !== null && !empty($course->id) ? \context_course::instance((int) $course->id) : null;
        if ($context !== null && $settings) {
            require_capability('moodle/course:update', $context);
        }
        $fields = [];

        if (array_key_exists('summary', $settings)) {
            if (!is_string($settings['summary'])) {
                throw self::error(self::join($path, 'summary'), 'must be a string.');
            }
            $fields['summary'] = html::clean($settings['summary'], self::join($path, 'summary'));
            $fields['summaryformat'] = FORMAT_HTML;
        }

        if (array_key_exists('format', $settings)) {
            $format = $settings['format'];
            if (!is_string($format) || !in_array($format, self::FORMATS, true)) {
                throw self::error(self::join($path, 'format'), 'must be one of: ' . implode(', ', self::FORMATS) . '.');
            }
            $enabled = \core_plugin_manager::instance()->get_enabled_plugins('format') ?? [];
            if (!array_key_exists($format, $enabled)) {
                throw self::error(self::join($path, 'format'), "the course format '{$format}' is turned off on this site.");
            }
            $fields['format'] = $format;
        }

        $start = array_key_exists('start_date', $settings)
            ? self::parse_date($settings['start_date'], self::join($path, 'start_date'))
            : (int) ($course->startdate ?? 0);
        $end = array_key_exists('end_date', $settings)
            ? self::parse_date($settings['end_date'], self::join($path, 'end_date'))
            : (int) ($course->enddate ?? 0);
        if (array_key_exists('start_date', $settings)) {
            if ($start === 0) {
                throw self::error(self::join($path, 'start_date'), 'cannot be empty.');
            }
            $fields['startdate'] = $start;
        }
        if (array_key_exists('end_date', $settings)) {
            $fields['enddate'] = $end;
            // A weekly course computes its end date unless told not to: a date sent by the caller wins.
            $format = $fields['format'] ?? ($course->format ?? 'topics');
            if ($format === 'weeks') {
                $fields['automaticenddate'] = 0;
            }
        }
        if ((array_key_exists('start_date', $settings) || array_key_exists('end_date', $settings)) && $end) {
            if (!$start) {
                throw self::error(self::join($path, 'end_date'), 'needs a start date.');
            }
            if ($end <= $start) {
                throw self::error(self::join($path, 'end_date'), 'must be later than the start date.');
            }
        }

        if (array_key_exists('enable_completion', $settings)) {
            if (!is_bool($settings['enable_completion'])) {
                throw self::error(self::join($path, 'enable_completion'), 'must be true or false.');
            }
            if ($settings['enable_completion'] && empty($CFG->enablecompletion)) {
                throw self::error(self::join($path, 'enable_completion'), 'completion tracking is turned off on this site.');
            }
            $fields['enablecompletion'] = $settings['enable_completion'] ? 1 : 0;
            if ($settings['enable_completion'] && ($course === null || !isset($course->showcompletionconditions))) {
                $fields['showcompletionconditions'] = (int) get_config('moodlecourse', 'showcompletionconditions');
            }
        }

        foreach (['show_grades' => 'showgrades', 'show_activity_reports' => 'showreports'] as $key => $field) {
            if (array_key_exists($key, $settings)) {
                if (!is_bool($settings[$key])) {
                    throw self::error(self::join($path, $key), 'must be true or false.');
                }
                $fields[$field] = $settings[$key] ? 1 : 0;
            }
        }

        if (array_key_exists('forced_language', $settings)) {
            $code = $settings['forced_language'];
            if (!is_string($code)) {
                throw self::error(self::join($path, 'forced_language'), 'must be a string.');
            }
            if ($code !== '' && !array_key_exists($code, get_string_manager()->get_list_of_translations())) {
                throw self::error(self::join($path, 'forced_language'), 'is not a language installed on this site.');
            }
            if ($context !== null && (string) $course->lang !== $code) {
                require_capability('moodle/course:setforcedlanguage', $context);
            }
            $fields['lang'] = $code;
        }

        if (array_key_exists('visible', $settings)) {
            if (!is_bool($settings['visible'])) {
                throw self::error(self::join($path, 'visible'), 'must be true or false.');
            }
            $fields['visible'] = $settings['visible'] ? 1 : 0;
            if ($context !== null && (int) $course->visible !== $fields['visible']) {
                require_capability('moodle/course:visibility', $context);
            }
        }
        return $fields;
    }

    /**
     * Timestamp of a date setting; '' means none.
     *
     * @param mixed $value Value sent.
     * @param string $path Path of the field.
     * @return int
     */
    private static function parse_date($value, string $path): int {
        if (!is_string($value)) {
            throw self::error($path, 'must be an ISO 8601 date-time with a time zone.');
        }
        return dates::parse($value, $path);
    }

    /**
     * Timestamp of a validated date setting, for a summary.
     *
     * @param mixed $value Value sent.
     * @return int
     */
    private static function date_or_zero($value): int {
        try {
            return is_string($value) ? dates::parse($value, '') : 0;
        } catch (tool_exception $e) {
            return 0;
        }
    }

    /**
     * Path of a member.
     *
     * @param string $path Path of the object.
     * @param string $key Member.
     * @return string
     */
    private static function join(string $path, string $key): string {
        return $path === '' ? $key : "{$path}.{$key}";
    }

    /**
     * A validation error naming a path.
     *
     * @param string $path Path.
     * @param string $message Message.
     * @return tool_exception
     */
    private static function error(string $path, string $message): tool_exception {
        return new tool_exception('validation_error', ($path === '' ? '' : $path . ': ') . $message);
    }
}
