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
use local_pluginiaconnect\local\mcp\schema_validator;
use local_pluginiaconnect\local\policy\eligibility;
use local_pluginiaconnect\local\policy\profile;
use local_pluginiaconnect\local\tool\base_tool;
use local_pluginiaconnect\local\tool\tool_exception;

/**
 * A whole course plan (amendment 4, section 3): B4 validate_course_plan and B5 apply_course_plan.
 *
 * The plan names exactly one course: an existing one ('course_id') or a new one ('new_course', manager profile and
 * moodle/course:create in the category). It brings course settings, a general section, sections with their activities
 * (and the activities inside subsections), and enrolment methods. Every part is checked by the service that applies
 * it (course_service, section_service, activity_service with question_service, enrolment_service), with the path of
 * the part, so that there is one way of doing each thing; this class adds what only the whole plan knows: one course,
 * refs unique across sections and activities, refs of access restrictions that exist in the plan and point to an
 * activity that tracks completion or has a grade, the limits of the plan, and enrolment methods a course can only have
 * once.
 *
 * Applying is all or nothing, in one delegated transaction (nested in the one of the tool pipeline): the course, its
 * settings except the visibility, the general section, the sections (reusing the empty unnamed sections of a course
 * whose sections are all like that, else added at the end), the activities in order, then a second pass for access
 * restrictions that point to something created later, the enrolment methods and, last, the visibility of the course.
 * The services record the provenance of each section, activity and enrolment method they create, with the action.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class plan_service {
    /** @var string[] Members of a plan. */
    public const MEMBERS = ['course_id', 'new_course', 'course', 'general_section', 'sections', 'enrolment_methods'];
    /** @var string[] Members of a section of the plan. */
    public const SECTION_MEMBERS = ['ref', 'name', 'summary', 'visible', 'availability', 'activities'];
    /** @var string[] Members of the general section of the plan. */
    public const GENERAL_MEMBERS = ['summary', 'activities'];
    /** @var int Most enrolment methods in one plan. */
    public const MAX_ENROLMENT_METHODS = 10;
    /** @var int Most errors collected by one validation. */
    public const MAX_ERRORS = 50;
    /** @var int Most errors named in the message of a refused plan. */
    public const MAX_THROWN = 5;
    /** @var int Up to this number of activities the summary describes each activity in full; above, one line each. */
    public const DETAILED_ACTIVITIES = 40;
    /** @var string Name of the tool recorded in the provenance. */
    public const TOOL = 'apply_course_plan';
    /** @var string[] Enrolment methods a course has at most once. */
    private const SINGLE_METHODS = ['guest', 'courseinvitation'];

    /**
     * JSON schema of a plan (spec section 3), built from the schemas of the services. apply_course_plan and
     * validate_course_plan take its properties as their top-level arguments.
     *
     * @return array Object schema.
     */
    public static function schema(): array {
        $activity = activity_service::common_schema();
        $activities = static fn(string $description): array => [
            'type' => 'array', 'maxItems' => limits::MAX_ACTIVITIES, 'items' => $activity, 'description' => $description,
        ];
        $section = section_service::schema(false);
        unset($section['properties']['position']);
        $section['description'] = 'A section of the plan, added after the sections of the course (or filling its empty '
            . 'unnamed sections, in order).';
        $section['properties'] = [
            'ref' => [
                'type' => 'string', 'pattern' => availability::REF_PATTERN, 'maxLength' => 40,
                'description' => 'Optional identifier of the section in the plan, unique among the refs of the plan; the '
                    . 'result returns the id of the section under it.',
            ],
        ] + $section['properties'] + [
            'activities' => $activities('Activities of the section, in order.'),
        ];
        $summary = $section['properties']['summary'];
        $summary['description'] = 'Summary of the general section, as HTML (cleaned by the site). Images only from https '
            . 'addresses.';
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'course_id' => [
                    'type' => 'integer', 'minimum' => 1,
                    'description' => "Existing course to build in, as returned by 'search_courses' or "
                        . "'get_course_structure'. Send this or 'new_course', not both.",
                ],
                'new_course' => ['description' => 'A new course to create, hidden, and build in (manager profile). Send '
                    . "this or 'course_id', not both."] + course_service::new_course_schema(),
                'course' => ['description' => 'Settings of the course. The visibility is applied last, once everything '
                    . 'else is built.'] + course_service::settings_schema(),
                'general_section' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'description' => 'The general section at the top of the course: its summary and activities added to it.',
                    'properties' => [
                        'summary' => $summary,
                        'activities' => $activities('Activities added to the general section, in order.'),
                    ],
                ],
                'sections' => [
                    'type' => 'array', 'maxItems' => limits::MAX_SECTIONS, 'items' => $section,
                    'description' => 'Sections of the plan, in order (at most ' . limits::MAX_SECTIONS . '; at most '
                        . limits::MAX_ACTIVITIES . ' activities and ' . limits::MAX_QUESTIONS . ' questions in the '
                        . 'whole plan).',
                ],
                'enrolment_methods' => [
                    'type' => 'array', 'maxItems' => self::MAX_ENROLMENT_METHODS, 'items' => enrolment_service::schema(),
                    'description' => 'Enrolment methods to add to the course, switched on.',
                ],
            ],
        ];
    }

    /**
     * Context a plan acts on: the course, or the category of a new course.
     *
     * @param array $plan Plan.
     * @return \context
     * @throws tool_exception validation_error without exactly one course, not_found for a missing course or category.
     */
    public static function context(array $plan): \context {
        $hascourse = array_key_exists('course_id', $plan);
        if ($hascourse === array_key_exists('new_course', $plan)) {
            throw new tool_exception('validation_error', "Send exactly one of 'course_id' (an existing course) or "
                . "'new_course' (a course to create).");
        }
        if ($hascourse) {
            return \context_course::instance((int) self::existing_course($plan['course_id'])->id);
        }
        $categoryid = is_array($plan['new_course']) ? ($plan['new_course']['category_id'] ?? null) : null;
        if (!is_int($categoryid) || $categoryid < 1) {
            throw new tool_exception('validation_error', 'new_course.category_id: must be the id of a course category.');
        }
        $context = \context_coursecat::instance($categoryid, IGNORE_MISSING);
        if (!$context) {
            throw new tool_exception('not_found', "Category {$categoryid} was not found or is not visible to you.");
        }
        return $context;
    }

    /**
     * Validates a whole plan without writing anything, and collects every problem found (up to MAX_ERRORS), each with
     * the path of the field.
     *
     * A missing course and the lack of moodle/course:update or moodle/course:manageactivities in it are not collected:
     * they are thrown, as is a new course asked for by a connection below the manager profile.
     *
     * @param array $plan Plan (schema()).
     * @param string $profile Profile of the connection.
     * @param string $path Path of the plan for messages; '' when the plan is the top level of the arguments.
     * @return array ['valid' => bool, 'errors' => [['path', 'message', 'code']], 'complete' => bool (false when the
     *               list stopped at MAX_ERRORS), 'counts' => counts()].
     * @throws tool_exception not_found or permission_denied, or \required_capability_exception.
     */
    public static function validate(array $plan, string $profile, string $path = ''): array {
        global $CFG, $USER;
        require_once($CFG->dirroot . '/course/lib.php');
        require_once($CFG->libdir . '/completionlib.php');
        require_once($CFG->libdir . '/enrollib.php');
        $errors = [];
        $schemaerrors = [];
        $counts = self::counts($plan);
        $report = static function () use (&$errors, &$schemaerrors, $counts): array {
            $all = self::merge($schemaerrors, $errors);
            return ['valid' => !$all, 'errors' => $all, 'complete' => count($all) < self::MAX_ERRORS,
                'counts' => $counts];
        };

        if (limits::args_bytes($plan) > limits::MAX_ARGS_BYTES) {
            self::add($errors, $path, 'the plan is larger than ' . limits::MAX_ARGS_BYTES . ' bytes; split it and build '
                . 'the rest with the individual tools.');
            return $report();
        }
        // The shape of the whole plan, every problem with its path (validate_course_plan takes the parts of the plan as
        // open objects so that the tool pipeline does not stop at the first one). The checks below then add what the
        // schema cannot say; merge() drops what they find again in a part already reported.
        foreach (schema_validator::collect($plan, self::schema(), $path, self::MAX_ERRORS) as $problem) {
            $schemaerrors[] = $problem + ['code' => 'validation_error'];
        }
        foreach (array_keys($plan) as $key) {
            if (!in_array($key, self::MEMBERS, true)) {
                self::add($errors, $path, "has an unknown member '" . self::safe_key((string) $key) . "'. The members are: "
                    . implode(', ', self::MEMBERS) . '.');
            }
        }
        $isnew = array_key_exists('new_course', $plan);
        if ($isnew === array_key_exists('course_id', $plan)) {
            self::add($errors, $path, "send exactly one of 'course_id' (an existing course) or 'new_course' (a course to "
                . 'create).');
            return $report();
        }
        if ($counts['sections'] > limits::MAX_SECTIONS) {
            self::add($errors, self::join($path, 'sections'), 'has ' . $counts['sections'] . ' sections; a plan has at most '
                . limits::MAX_SECTIONS . '.');
        }
        if ($counts['activities'] > limits::MAX_ACTIVITIES) {
            self::add($errors, $path, 'the plan has ' . $counts['activities'] . ' activities; a plan has at most '
                . limits::MAX_ACTIVITIES . '.');
        }
        if ($counts['questions'] > limits::MAX_QUESTIONS) {
            self::add($errors, $path, 'the plan has ' . $counts['questions'] . ' questions; a plan has at most '
                . limits::MAX_QUESTIONS . '.');
        }
        if ($errors) {
            // A plan over the limits is not checked item by item.
            return $report();
        }

        // The course, and the course as it will be once its settings are applied.
        $catcontext = null;
        if ($isnew) {
            if (!profile::at_least($profile, profile::MANAGER)) {
                throw new tool_exception('permission_denied', "Creating a new course needs a connection with the manager "
                    . "profile; plan an existing course with 'course_id' instead.");
            }
            $newpath = self::join($path, 'new_course');
            $new = $plan['new_course'];
            if (!is_array($new) || ($new !== [] && array_is_list($new))) {
                self::add($errors, $newpath, 'must be an object.');
                return $report();
            }
            self::attempt($errors, $newpath, static fn() => course_service::validate_new_course($new, $newpath));
            $categoryid = $new['category_id'] ?? null;
            $catcontext = is_int($categoryid) && $categoryid > 0
                ? (\context_coursecat::instance($categoryid, IGNORE_MISSING) ?: null) : null;
            if ($catcontext !== null) {
                $effective = eligibility::effective_profile((int) $USER->id, $profile, $catcontext);
                if ($effective === null || !profile::at_least($effective, profile::MANAGER)) {
                    self::add($errors, self::join($newpath, 'category_id'), 'creating a course here needs the manager '
                        . 'profile in this category.', 'permission_denied');
                }
            }
            $course = self::stub($new);
        } else {
            $course = self::existing_course($plan['course_id']);
            $context = \context_course::instance((int) $course->id);
            require_capability('moodle/course:update', $context);
            require_capability('moodle/course:manageactivities', $context);
        }
        $willbe = clone $course;
        if (array_key_exists('course', $plan)) {
            $settingspath = self::join($path, 'course');
            $settings = $plan['course'];
            if (!is_array($settings) || ($settings !== [] && array_is_list($settings))) {
                self::add($errors, $settingspath, 'must be an object.');
            } else {
                $check = static fn() => course_service::validate_settings($settings, $isnew ? null : $course, $settingspath);
                self::attempt($errors, $settingspath, $check);
                if (isset($settings['enable_completion']) && is_bool($settings['enable_completion'])) {
                    $willbe->enablecompletion = $settings['enable_completion'] ? 1 : 0;
                }
                if (isset($settings['format']) && is_string($settings['format'])) {
                    $willbe->format = $settings['format'];
                }
                if ($isnew && $catcontext !== null) {
                    $needs = [];
                    if (($settings['visible'] ?? false) === true) {
                        $needs['visible'] = 'moodle/course:visibility';
                    }
                    if (isset($settings['forced_language']) && $settings['forced_language'] !== '') {
                        $needs['forced_language'] = 'moodle/course:setforcedlanguage';
                    }
                    foreach ($needs as $key => $capability) {
                        if (!guess_if_creator_will_have_course_capability($capability, $catcontext)) {
                            self::add($errors, self::join($settingspath, $key), 'you cannot set this in courses of this '
                                . 'category.', 'permission_denied');
                        }
                    }
                }
            }
        }

        // Refs: unique across sections and activities. Restrictions only point to activities.
        $seen = [];
        $info = [];
        $idnumbers = [];
        if (isset($plan['general_section']['activities']) && is_array($plan['general_section']['activities'])) {
            $lpath = self::join($path, 'general_section.activities');
            self::collect_refs($plan['general_section']['activities'], $lpath, $seen, $info, $errors, $idnumbers);
        }
        if (isset($plan['sections']) && is_array($plan['sections'])) {
            foreach ($plan['sections'] as $i => $section) {
                if (!is_array($section)) {
                    continue;
                }
                $spath = self::join($path, "sections[{$i}]");
                if (array_key_exists('ref', $section)) {
                    self::check_ref($section['ref'], self::join($spath, 'ref'), $seen, $errors);
                }
                if (isset($section['activities']) && is_array($section['activities'])) {
                    $lpath = self::join($spath, 'activities');
                    self::collect_refs($section['activities'], $lpath, $seen, $info, $errors, $idnumbers);
                }
            }
        }
        $state = [
            'course' => $willbe,
            'isnew' => $isnew,
            'context' => $isnew ? $catcontext : \context_course::instance((int) $course->id),
            'refs' => array_keys($info),
            'info' => $info,
            'types' => [],
        ];

        // The general section.
        if (array_key_exists('general_section', $plan)) {
            $gpath = self::join($path, 'general_section');
            $general = $plan['general_section'];
            if (!is_array($general) || ($general !== [] && array_is_list($general))) {
                self::add($errors, $gpath, 'must be an object.');
            } else {
                foreach (array_keys($general) as $key) {
                    if (!in_array($key, self::GENERAL_MEMBERS, true)) {
                        self::add($errors, $gpath, "has an unknown member '" . self::safe_key((string) $key)
                            . "'. The members are: " . implode(', ', self::GENERAL_MEMBERS) . '.');
                    }
                }
                if (array_key_exists('summary', $general)) {
                    $summarypath = self::join($gpath, 'summary');
                    if (!is_string($general['summary'])) {
                        self::add($errors, $summarypath, 'must be a string.');
                    } else if ($isnew) {
                        self::attempt($errors, $summarypath, static fn() => html::clean($general['summary'], $summarypath));
                    } else {
                        $zero = get_fast_modinfo((int) $course->id)->get_section_info(0);
                        $changes = ['summary' => $general['summary']];
                        $check = static fn() => section_service::validate_update($course, $zero, $changes, [], $gpath);
                        self::attempt($errors, $gpath, $check);
                    }
                }
                if (array_key_exists('activities', $general)) {
                    self::validate_activities($general['activities'], self::join($gpath, 'activities'), $state, $errors);
                }
            }
        }

        // The sections.
        if (array_key_exists('sections', $plan)) {
            $sections = $plan['sections'];
            if (!is_array($sections) || ($sections !== [] && !array_is_list($sections))) {
                self::add($errors, self::join($path, 'sections'), 'must be a list.');
            } else {
                foreach ($sections as $i => $section) {
                    $spath = self::join($path, "sections[{$i}]");
                    if (!is_array($section) || ($section !== [] && array_is_list($section))) {
                        self::add($errors, $spath, 'must be an object.');
                        continue;
                    }
                    $unknown = array_diff(array_map('strval', array_keys($section)), self::SECTION_MEMBERS);
                    if ($unknown) {
                        self::add($errors, $spath, "has an unknown member '" . self::safe_key((string) reset($unknown))
                            . "'. The members are: " . implode(', ', self::SECTION_MEMBERS) . '.');
                        continue;
                    }
                    $fields = array_diff_key($section, ['ref' => true, 'activities' => true]);
                    $refs = $state['refs'];
                    $check = static fn() => section_service::validate($fields, $willbe, $refs, $spath);
                    self::attempt($errors, $spath, $check);
                    if (isset($fields['availability']) && is_array($fields['availability'])) {
                        $rpath = self::join($spath, 'availability');
                        self::check_restriction_refs($fields['availability'], $rpath, null, $info, $errors);
                    }
                    if (array_key_exists('activities', $section)) {
                        $lpath = self::join($spath, 'activities');
                        self::validate_activities($section['activities'], $lpath, $state, $errors);
                    }
                }
            }
        }

        // The enrolment methods.
        if (array_key_exists('enrolment_methods', $plan)) {
            $epath = self::join($path, 'enrolment_methods');
            $methods = $plan['enrolment_methods'];
            if (!is_array($methods) || ($methods !== [] && !array_is_list($methods))) {
                self::add($errors, $epath, 'must be a list.');
            } else if (count($methods) > self::MAX_ENROLMENT_METHODS) {
                self::add($errors, $epath, 'must have at most ' . self::MAX_ENROLMENT_METHODS . ' items.');
            } else {
                $once = [];
                foreach ($methods as $i => $method) {
                    $mpath = "{$epath}[{$i}]";
                    if (!is_array($method) || ($method !== [] && array_is_list($method))) {
                        self::add($errors, $mpath, 'must be an object.');
                        continue;
                    }
                    $type = $method['type'] ?? null;
                    if (is_string($type) && in_array($type, self::SINGLE_METHODS, true)) {
                        if (isset($once[$type])) {
                            self::add($errors, self::join($mpath, 'type'), "the plan adds '{$type}' twice; a course has it "
                                . 'at most once.', 'conflict');
                            continue;
                        }
                        // On a new course that gets this method from the defaults of the site, apply() sets that one up.
                        $once[$type] = true;
                    }
                    self::attempt($errors, $mpath, static fn() => enrolment_service::validate($method, $willbe, $mpath));
                }
            }
        }
        return $report();
    }

    /**
     * Validates a plan and throws its first problems, as apply_course_plan does before describing and before applying.
     *
     * @param array $plan Plan.
     * @param string $profile Profile of the connection.
     * @return void
     * @throws tool_exception with the code of the first problem (usually validation_error) and up to MAX_THROWN of them.
     */
    public static function check(array $plan, string $profile): void {
        $report = self::validate($plan, $profile);
        if ($report['valid']) {
            return;
        }
        $errors = $report['errors'];
        $first = array_slice($errors, 0, self::MAX_THROWN);
        $message = implode(' ', array_map(static fn(array $error): string => ($error['path'] !== '' ? $error['path'] . ': ' : '')
            . $error['message'], $first));
        if (count($errors) > self::MAX_THROWN || !$report['complete']) {
            $message .= ' (' . (count($errors) - count($first)) . ($report['complete'] ? '' : ' or more')
                . " more problems; 'validate_course_plan' lists them all.)";
        }
        throw new tool_exception((string) $first[0]['code'], $message);
    }

    /**
     * Plain-text summary of a plan for the page where it is approved: the course, its settings, each section with one
     * entry per activity (in full up to DETAILED_ACTIVITIES activities, one line each above), the enrolment methods and
     * the warnings the server must show. Nothing is shown as HTML and no enrolment key or guest password is shown.
     *
     * @param array $plan Plan, validated.
     * @return string
     */
    public static function describe(array $plan): string {
        return implode("\n", self::describe_lines($plan));
    }

    /**
     * The lines of describe().
     *
     * @param array $plan Plan.
     * @return string[]
     */
    public static function describe_lines(array $plan): array {
        global $CFG;
        require_once($CFG->dirroot . '/course/lib.php');
        $isnew = isset($plan['new_course']) && is_array($plan['new_course']);
        $course = $isnew ? self::stub($plan['new_course']) : self::existing_course($plan['course_id'] ?? null);
        $settings = isset($plan['course']) && is_array($plan['course']) ? $plan['course'] : [];
        $wasvisible = !empty($course->visible);
        $willvisible = array_key_exists('visible', $settings) ? (bool) $settings['visible'] : $wasvisible;
        $counts = self::counts($plan);
        $detailed = $counts['activities'] <= self::DETAILED_ACTIVITIES;
        $lines = [];
        $warnings = [];

        if ($isnew) {
            $category = \core_course_category::get((int) ($plan['new_course']['category_id'] ?? 0), IGNORE_MISSING);
            $lines[] = "Create a new course '" . $course->fullname . "' (short name '" . $course->shortname . "') in the "
                . "category '" . ($category ? self::label($category->get_formatted_name()) : '?') . "', hidden while it is "
                . 'built, with the default settings of the site.';
            $warnings[] = 'A new course is created. The connector cannot delete courses: removing it later is done on the '
                . 'site.';
        } else {
            $name = self::label(format_string($course->fullname, true, ['context' => \context_course::instance($course->id)]));
            $lines[] = "Build in the course '{$name}' (id {$course->id}), now " . ($wasvisible ? 'visible to' : 'hidden from')
                . ' students.';
            if ($wasvisible && $willvisible) {
                $warnings[] = 'The course is visible: students will see the new sections and activities that are not '
                    . 'hidden as soon as the plan is applied.';
            }
        }

        if ($settings) {
            $lines[] = 'Course settings:';
            try {
                foreach (course_service::describe_settings($settings, $isnew ? null : $course) as $line) {
                    if (str_starts_with($line, 'WARNING')) {
                        $warnings[] = $line;
                        continue;
                    }
                    $lines[] = '  ' . $line;
                }
            } catch (\Throwable $e) {
                $lines[] = '  ' . implode(', ', array_map('strval', array_keys($settings))) . ' (not valid).';
            }
            if (array_key_exists('visible', $settings)) {
                $lines[] = '  The visibility of the course is changed last, once everything else is built.';
            }
        }

        $general = isset($plan['general_section']) && is_array($plan['general_section']) ? $plan['general_section'] : [];
        if ($general) {
            $lines[] = 'General section:';
            if (array_key_exists('summary', $general)) {
                foreach (self::safe_lines(static fn() => section_service::describe(['summary' => $general['summary']])) as $line) {
                    $lines[] = '  ' . $line;
                }
            }
            foreach (self::list_of($general['activities'] ?? null) as $activity) {
                $lines = array_merge($lines, self::activity_lines($activity, '  ', $detailed));
            }
        }

        $reusable = $isnew ? [] : self::reusable_sections($course);
        foreach (self::list_of($plan['sections'] ?? null) as $i => $section) {
            $name = isset($section['name']) && is_string($section['name']) ? self::text($section['name'], 255) : '';
            $head = 'Section ' . ($i + 1) . ' of the plan' . (isset($section['ref']) && is_string($section['ref'])
                ? ' [' . self::text($section['ref'], 40) . ']' : '') . ': ' . ($name !== '' ? "'{$name}'" : 'default name');
            $head .= isset($reusable[$i]) ? ', fills the empty section ' . (int) $reusable[$i]->section . ' of the course'
                : ', new section at the end of the course';
            if (($section['visible'] ?? null) === false) {
                $head .= ', hidden from students with its activities';
            }
            $lines[] = $head . '.';
            $described = array_intersect_key($section, ['summary' => true, 'availability' => true]);
            if ($described) {
                foreach (self::safe_lines(static fn() => section_service::describe($described)) as $line) {
                    $lines[] = '  ' . $line;
                }
            }
            foreach (self::list_of($section['activities'] ?? null) as $activity) {
                $lines = array_merge($lines, self::activity_lines($activity, '  ', $detailed));
            }
        }

        $methods = self::list_of($plan['enrolment_methods'] ?? null);
        if ($methods) {
            $lines[] = 'Enrolment methods:';
            foreach ($methods as $method) {
                $type = is_string($method['type'] ?? null) ? $method['type'] : '?';
                try {
                    $described = enrolment_service::describe($method, $course, $willvisible && !$wasvisible);
                } catch (\Throwable $e) {
                    $described = ["Add a '" . self::text($type, 40) . "' method (not valid)."];
                }
                foreach ($described as $line) {
                    if (str_starts_with($line, 'Warning:') || str_starts_with($line, 'Note:')) {
                        $warnings[] = $line;
                        continue;
                    }
                    $lines[] = '  - ' . $line;
                }
                if ($isnew && in_array($type, self::SINGLE_METHODS, true) && self::added_by_default($type)) {
                    $lines[] = '    The new course gets this method from the defaults of the site: that one is set up '
                        . 'and switched on.';
                }
                if ($type === 'guest') {
                    $warnings[] = 'WARNING: the plan adds guest access: people can look at the course without being '
                        . 'enrolled.';
                }
            }
        }

        if (!$detailed) {
            $lines[] = 'The plan has ' . $counts['activities'] . ' activities, so each one is listed on one line; '
                . "'validate_course_plan' and 'get_course_structure' give the details.";
        }
        $warnings[] = 'In one go, the plan creates ' . self::quantity($counts['sections'], 'section', 'sections') . ', '
            . self::quantity($counts['activities'], 'activity', 'activities') . ' and '
            . self::quantity($counts['questions'], 'question', 'questions') . ', and adds '
            . self::quantity($counts['enrolment_methods'], 'enrolment method', 'enrolment methods')
            . '; if any part fails, nothing is applied.';
        $lines[] = 'Warnings:';
        foreach (array_values(array_unique($warnings)) as $warning) {
            $lines[] = '- ' . $warning;
        }
        $out = [];
        foreach ($lines as $line) {
            // The indentation shows the structure; clean_plain() trims it, so it is put back.
            $line = (string) $line;
            $indent = str_repeat(' ', min(12, strspn($line, ' ')));
            $out[] = $indent . text_sanitizer::clean_plain($line, 2000);
        }
        return $out;
    }

    /**
     * Applies a plan, all or nothing. It validates the plan again first: what is applied is what was approved.
     *
     * @param array $plan Plan (schema()).
     * @param int $userid User the assistant acts for (the current user).
     * @param int|null $actionid Approved action being applied, recorded with everything created.
     * @param string $profile Profile of the connection.
     * @param string $tool Name of the tool, recorded with everything created.
     * @return array course_id, course_url, course_created, course_visible, sections [ref, section_id, section_number,
     *               reused], activities [ref, course_module_id, type, section_number], enrolment_methods [type,
     *               method_id], counts.
     */
    public static function apply(array $plan, int $userid, ?int $actionid, string $profile, string $tool = self::TOOL): array {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/course/lib.php');
        self::check($plan, $profile);
        \core_php_time_limit::raise();
        raise_memory_limit(MEMORY_HUGE);
        $transaction = $DB->start_delegated_transaction();
        try {
            $result = self::build($plan, $userid, $actionid, $tool);
            $transaction->allow_commit();
        } catch (\Throwable $e) {
            // Rolls back everything and throws the exception again.
            $transaction->rollback($e);
            throw $e;
        }
        return $result;
    }

    /**
     * Number of sections, activities (those inside subsections included), questions and enrolment methods of a plan.
     *
     * @param array $plan Plan.
     * @return array sections, activities, questions, enrolment_methods.
     */
    public static function counts(array $plan): array {
        $counts = ['sections' => 0, 'activities' => 0, 'questions' => 0, 'enrolment_methods' => 0];
        $lists = [];
        if (isset($plan['general_section']['activities'])) {
            $lists[] = $plan['general_section']['activities'];
        }
        foreach (self::list_of($plan['sections'] ?? null) as $section) {
            if (isset($section['activities'])) {
                $lists[] = $section['activities'];
            }
        }
        $counts['sections'] = isset($plan['sections']) && is_array($plan['sections']) ? count($plan['sections']) : 0;
        while ($lists) {
            $list = array_pop($lists);
            foreach (self::list_of($list) as $activity) {
                $counts['activities']++;
                if (isset($activity['questions']) && is_array($activity['questions'])) {
                    $counts['questions'] += count($activity['questions']);
                }
                if (isset($activity['activities'])) {
                    $lists[] = $activity['activities'];
                }
            }
        }
        $counts['enrolment_methods'] = isset($plan['enrolment_methods']) && is_array($plan['enrolment_methods'])
            ? count($plan['enrolment_methods']) : 0;
        return $counts;
    }

    /**
     * Builds a validated plan. Runs inside the transaction of apply().
     *
     * @param array $plan Plan.
     * @param int $userid User.
     * @param int|null $actionid Action.
     * @param string $tool Tool name.
     * @return array Result of apply().
     */
    private static function build(array $plan, int $userid, ?int $actionid, string $tool): array {
        global $DB;
        // The course and its settings, except the visibility, which changes last.
        $created = array_key_exists('new_course', $plan);
        $course = $created ? course_service::create($plan['new_course'], 0) : self::existing_course($plan['course_id']);
        $courseid = (int) $course->id;
        $settings = isset($plan['course']) && is_array($plan['course']) ? $plan['course'] : [];
        $visible = array_key_exists('visible', $settings) ? (bool) $settings['visible'] : null;
        unset($settings['visible']);
        if ($settings) {
            course_service::update_settings($course, $settings);
        }

        $refs = [];
        $seen = [];
        $deferred = [];
        $order = [];
        $counter = 0;
        $sectionsout = [];
        $build = static function (
            int $sectionid,
            array $activity,
            string $path
        ) use (
            $course,
            $userid,
            $actionid,
            $tool,
            &$refs,
            &$seen,
            &$deferred,
            &$order,
            &$counter
        ): void {
            $prepared = self::prepare($activity, $path, $seen, $deferred, $order, $counter);
            // The number of a section can change when a subsection adds its own section: always read it again.
            $sectionnum = (int) get_fast_modinfo((int) $course->id)->get_section_info_by_id($sectionid)->section;
            activity_service::create($course, $sectionnum, $prepared, $refs, $userid, $actionid, $tool, $path);
            $refs = activity_service::created_refs() + $refs;
        };

        // The general section.
        $general = isset($plan['general_section']) && is_array($plan['general_section']) ? $plan['general_section'] : [];
        $zero = get_fast_modinfo($courseid)->get_section_info(0);
        if (array_key_exists('summary', $general)) {
            section_service::update($course, $zero, ['summary' => (string) $general['summary']], $refs);
        }
        foreach (self::list_of($general['activities'] ?? null) as $j => $activity) {
            $build((int) $zero->id, $activity, "general_section.activities[{$j}]");
        }

        // The sections: the empty unnamed ones of the course first, when all of them are like that.
        $reusable = self::reusable_sections($course);
        foreach (self::list_of($plan['sections'] ?? null) as $i => $section) {
            $fields = array_diff_key($section, ['ref' => true, 'activities' => true]);
            $restriction = $fields['availability'] ?? null;
            $later = is_array($restriction) && $restriction !== [] && !self::resolvable($restriction, $seen);
            if ($later) {
                unset($fields['availability']);
            }
            if (isset($reusable[$i])) {
                $info = section_service::fill($course, $reusable[$i], $fields, $refs);
            } else {
                $info = section_service::create($course, $fields, $refs, $userid, $actionid, $tool);
            }
            if ($later) {
                $deferred[] = ['kind' => 'section', 'id' => (int) $info->id, 'availability' => $restriction,
                    'path' => "sections[{$i}]"];
            }
            $sectionsout[] = ['ref' => isset($section['ref']) && is_string($section['ref']) ? $section['ref'] : null,
                'id' => (int) $info->id, 'reused' => isset($reusable[$i])];
            foreach (self::list_of($section['activities'] ?? null) as $j => $activity) {
                $build((int) $info->id, $activity, "sections[{$i}].activities[{$j}]");
            }
        }

        // Second pass: restrictions that point to activities created after the item they restrict.
        foreach ($deferred as $item) {
            $modinfo = get_fast_modinfo($courseid);
            if ($item['kind'] === 'section') {
                $changes = ['availability' => $item['availability']];
                section_service::update($course, $modinfo->get_section_info_by_id($item['id']), $changes, $refs);
            } else {
                $changes = ['availability' => $item['availability']];
                $cm = $modinfo->get_cm($refs[$item['ref']]);
                activity_service::update($course, $cm, $changes, $refs, $item['path']);
            }
        }

        // Enrolment methods, then the visibility of the course.
        $methods = [];
        foreach (self::list_of($plan['enrolment_methods'] ?? null) as $method) {
            $type = (string) $method['type'];
            // A new course may already have this method from the defaults of the site: the plan sets that one up.
            $default = $created && in_array($type, self::SINGLE_METHODS, true)
                ? $DB->get_record('enrol', ['courseid' => $courseid, 'enrol' => $type], '*', IGNORE_MULTIPLE) : false;
            $methods[] = [
                'type' => $type,
                'method_id' => $default
                    ? enrolment_service::adopt($course, $default, $method, $userid, $actionid, $tool)
                    : enrolment_service::add($course, $method, $userid, $actionid, $tool),
            ];
        }
        if ($visible !== null && (bool) $course->visible !== $visible) {
            course_service::update_settings($course, ['visible' => $visible]);
        }
        rebuild_course_cache($courseid, true);

        $modinfo = get_fast_modinfo($courseid);
        $sections = [];
        foreach ($sectionsout as $section) {
            $sections[] = ['ref' => $section['ref'], 'section_id' => $section['id'],
                'section_number' => (int) $modinfo->get_section_info_by_id($section['id'])->section,
                'reused' => $section['reused']];
        }
        $activities = [];
        foreach ($order as $item) {
            $cm = $modinfo->get_cm((int) $refs[$item['ref']]);
            $activities[] = ['ref' => $item['internal'] ? null : $item['ref'], 'course_module_id' => (int) $cm->id,
                'type' => $cm->modname, 'section_number' => (int) $cm->sectionnum];
        }
        $course = get_course($courseid);
        $counts = self::counts($plan);
        return [
            'course_id' => $courseid,
            'course_url' => (new \moodle_url('/course/view.php', ['id' => $courseid]))->out(false),
            'course_created' => $created,
            'course_visible' => (bool) $course->visible,
            'sections' => $sections,
            'activities' => $activities,
            'enrolment_methods' => $methods,
            'counts' => $counts,
        ];
    }

    /**
     * Gets an activity of the plan ready to be created: every activity gets a ref (an internal one, which no ref of
     * the plan can be, when it has none), so that its course module is known afterwards; a restriction that points to
     * an activity not created yet is taken out and kept for the second pass. Activities inside a subsection too.
     *
     * @param array $activity Activity of the plan.
     * @param string $path Its path.
     * @param array $seen Refs created before it, updated.
     * @param array $deferred Restrictions of the second pass, updated.
     * @param array $order Every activity in the order created: ref, internal; updated.
     * @param int $counter Counter of internal refs.
     * @return array The activity to create.
     */
    private static function prepare(
        array $activity,
        string $path,
        array &$seen,
        array &$deferred,
        array &$order,
        int &$counter
    ): array {
        $internal = !isset($activity['ref']) || !is_string($activity['ref']);
        if ($internal) {
            // The character '#' is not allowed in a ref of the plan, so an internal ref never collides with one.
            $activity['ref'] = '#' . (++$counter);
        }
        $ref = $activity['ref'];
        $restriction = $activity['availability'] ?? null;
        if (is_array($restriction) && $restriction !== [] && !self::resolvable($restriction, $seen)) {
            $deferred[] = ['kind' => 'activity', 'ref' => $ref, 'availability' => $restriction, 'path' => $path];
            unset($activity['availability']);
        }
        $seen[$ref] = true;
        $order[] = ['ref' => $ref, 'internal' => $internal];
        if (isset($activity['activities']) && is_array($activity['activities'])) {
            foreach (array_values($activity['activities']) as $k => $child) {
                $cpath = "{$path}.activities[{$k}]";
                $activity['activities'][$k] = self::prepare((array) $child, $cpath, $seen, $deferred, $order, $counter);
            }
        }
        return $activity;
    }

    /**
     * Whether every ref of the plan a restriction points to was created already (cmids always exist).
     *
     * @param array $restriction Simple availability object.
     * @param array $seen Refs created.
     * @return bool
     */
    private static function resolvable(array $restriction, array $seen): bool {
        $items = array_merge(
            is_array($restriction['after_completion_of'] ?? null) ? $restriction['after_completion_of'] : [],
            isset($restriction['min_grade_in']['activity']) ? [$restriction['min_grade_in']['activity']] : []
        );
        foreach ($items as $item) {
            if (is_string($item) && !isset($seen[$item])) {
                return false;
            }
        }
        return true;
    }

    /**
     * Sections of a course that a plan fills in order: the sections listed after the general one, when every one of
     * them is blank (section_service::is_blank()); none otherwise.
     *
     * @param \stdClass $course Course.
     * @return \section_info[] List, in order.
     */
    private static function reusable_sections(\stdClass $course): array {
        $sections = [];
        foreach (get_fast_modinfo((int) $course->id)->get_section_info_all() as $section) {
            if ((int) $section->section === 0 || $section->is_delegated()) {
                continue;
            }
            if (!section_service::is_blank($section)) {
                return [];
            }
            $sections[] = $section;
        }
        return $sections;
    }

    /**
     * Checks a list of activities: each one with activity_service (with the activities inside a subsection), plus the
     * permission to add its type to the course and the refs of its restriction.
     *
     * @param mixed $list Activities.
     * @param string $listpath Path of the list.
     * @param array $state Course as it will be, whether it is new, context, refs, info, cache of types.
     * @param array $errors Errors, updated.
     * @return void
     */
    private static function validate_activities($list, string $listpath, array &$state, array &$errors): void {
        if (!is_array($list) || ($list !== [] && !array_is_list($list))) {
            self::add($errors, $listpath, 'must be a list.');
            return;
        }
        foreach ($list as $j => $activity) {
            $apath = "{$listpath}[{$j}]";
            if (!is_array($activity) || ($activity !== [] && array_is_list($activity))) {
                self::add($errors, $apath, 'must be an object.');
                continue;
            }
            $course = $state['course'];
            $refs = $state['refs'];
            self::attempt($errors, $apath, static fn() => activity_service::validate($activity, $course, $refs, $apath));
            self::check_activity($activity, $apath, $state, $errors);
        }
    }

    /**
     * What only the plan checks on an activity and on the activities inside it: the permission to add its type and
     * the refs of its restriction.
     *
     * @param array $activity Activity.
     * @param string $apath Its path.
     * @param array $state State of the validation.
     * @param array $errors Errors, updated.
     * @return void
     */
    private static function check_activity(array $activity, string $apath, array &$state, array &$errors): void {
        $type = $activity['type'] ?? null;
        if (is_string($type) && type_registry::get($type) !== null) {
            if (!array_key_exists($type, $state['types'])) {
                $context = $state['context'];
                if ($context === null) {
                    $allowed = true;
                } else if ($state['isnew']) {
                    $allowed = guess_if_creator_will_have_course_capability("mod/{$type}:addinstance", $context)
                        && guess_if_creator_will_have_course_capability('moodle/course:manageactivities', $context);
                } else {
                    $allowed = course_allowed_module($state['course'], $type);
                }
                $state['types'][$type] = $allowed;
            }
            if (!$state['types'][$type]) {
                self::add($errors, self::join($apath, 'type'), "you cannot add activities of the type '{$type}' to this "
                    . 'course.', 'permission_denied');
            }
        }
        if (isset($activity['availability']) && is_array($activity['availability'])) {
            $own = isset($activity['ref']) && is_string($activity['ref']) ? $activity['ref'] : null;
            $rpath = self::join($apath, 'availability');
            self::check_restriction_refs($activity['availability'], $rpath, $own, $state['info'], $errors);
        }
        if (isset($activity['activities']) && is_array($activity['activities'])) {
            foreach ($activity['activities'] as $k => $child) {
                if (is_array($child)) {
                    self::check_activity($child, self::join($apath, "activities[{$k}]"), $state, $errors);
                }
            }
        }
    }

    /**
     * Checks the refs of the plan in a restriction: never the restricted activity itself; a completion condition
     * needs an activity whose completion is tracked; a minimum grade needs a type with a grade.
     *
     * @param array $restriction Simple availability object.
     * @param string $rpath Its path.
     * @param string|null $own Ref of the restricted activity, if any.
     * @param array $info Ref => type, completion mode, grade setting.
     * @param array $errors Errors, updated.
     * @return void
     */
    private static function check_restriction_refs(
        array $restriction,
        string $rpath,
        ?string $own,
        array $info,
        array &$errors
    ): void {
        $after = is_array($restriction['after_completion_of'] ?? null) ? $restriction['after_completion_of'] : [];
        foreach ($after as $k => $item) {
            if (!is_string($item) || !isset($info[$item])) {
                // Refs that do not exist are reported by availability::validate().
                continue;
            }
            $itempath = "{$rpath}.after_completion_of[{$k}]";
            if ($item === $own) {
                self::add($errors, $itempath, 'an activity cannot wait for its own completion.');
            } else if ($info[$item]['completion'] === 'none') {
                self::add($errors, $itempath, "the activity '{$item}' does not track completion; give it a "
                    . "'completion' with the mode 'manual' or 'auto' (" . $info[$item]['path'] . ').');
            }
        }
        $item = $restriction['min_grade_in']['activity'] ?? null;
        if (is_string($item) && isset($info[$item])) {
            $itempath = "{$rpath}.min_grade_in.activity";
            $type = $info[$item]['type'];
            if ($item === $own) {
                self::add($errors, $itempath, 'an activity cannot wait for its own grade.');
            } else if ($type === '' || !plugin_supports('mod', $type, FEATURE_GRADE_HAS_GRADE, false)) {
                self::add($errors, $itempath, "the activity '{$item}' is of a type without a grade.");
            } else if ($info[$item]['grade'] !== null && (float) $info[$item]['grade'] == 0.0) {
                self::add($errors, $itempath, "the activity '{$item}' has no grade (its 'grade' is 0).");
            }
        }
    }

    /**
     * Collects the refs of a list of activities and of the activities inside them, checking their form and that each
     * one is used once in the plan; and checks that no ID number is used by two activities of the plan.
     *
     * @param array $list Activities.
     * @param string $listpath Path of the list.
     * @param array $seen Ref => path where it was first used, updated.
     * @param array $info Ref => [type, completion, grade, path] of each activity, updated.
     * @param array $errors Errors, updated.
     * @param array $idnumbers ID number => path where it was first used, updated.
     * @return void
     */
    private static function collect_refs(
        array $list,
        string $listpath,
        array &$seen,
        array &$info,
        array &$errors,
        array &$idnumbers
    ): void {
        foreach ($list as $j => $activity) {
            if (!is_array($activity)) {
                continue;
            }
            $apath = "{$listpath}[{$j}]";
            // The services check an ID number against the course; two activities of the same plan are checked here.
            if (isset($activity['id_number']) && is_string($activity['id_number']) && trim($activity['id_number']) !== '') {
                $idnumber = trim($activity['id_number']);
                if (isset($idnumbers[$idnumber])) {
                    self::add($errors, self::join($apath, 'id_number'), 'is also used at ' . $idnumbers[$idnumber]
                        . '; an ID number is unique in the course.');
                } else {
                    $idnumbers[$idnumber] = $apath;
                }
            }
            $refpath = self::join($apath, 'ref');
            if (array_key_exists('ref', $activity) && self::check_ref($activity['ref'], $refpath, $seen, $errors)) {
                $settings = isset($activity['settings']) && is_array($activity['settings']) ? $activity['settings'] : [];
                $grade = $settings['grade'] ?? null;
                $info[$activity['ref']] = [
                    'type' => is_string($activity['type'] ?? null) ? $activity['type'] : '',
                    'completion' => is_array($activity['completion'] ?? null)
                        ? (string) ($activity['completion']['mode'] ?? 'none') : 'none',
                    'grade' => is_int($grade) || is_float($grade) ? $grade : null,
                    'path' => $apath,
                ];
            }
            if (isset($activity['activities']) && is_array($activity['activities'])) {
                $lpath = self::join($apath, 'activities');
                self::collect_refs($activity['activities'], $lpath, $seen, $info, $errors, $idnumbers);
            }
        }
    }

    /**
     * Checks one ref: its form and that it was not used before in the plan.
     *
     * @param mixed $ref Ref.
     * @param string $refpath Its path.
     * @param array $seen Ref => path, updated.
     * @param array $errors Errors, updated.
     * @return bool Whether the ref is valid and new.
     */
    private static function check_ref($ref, string $refpath, array &$seen, array &$errors): bool {
        if (!is_string($ref) || !preg_match('/' . availability::REF_PATTERN . '/', $ref)) {
            self::add($errors, $refpath, 'must be 1 to 40 lowercase letters, digits, - or _.');
            return false;
        }
        if (isset($seen[$ref])) {
            self::add($errors, $refpath, "'{$ref}' is already used at {$seen[$ref]}; each ref of the plan is unique.");
            return false;
        }
        $seen[$ref] = $refpath;
        return true;
    }

    /**
     * Whether adding a course gives it an instance of an enrolment method by default (the method's 'defaultenrol').
     *
     * @param string $type Enrolment method.
     * @return bool
     */
    private static function added_by_default(string $type): bool {
        if (!enrol_is_enabled($type)) {
            return false;
        }
        $plugin = enrol_get_plugin($type);
        return $plugin && !empty($plugin->get_config('defaultenrol'));
    }

    /**
     * The new course of a plan as it will be when created (course_service::create()), for the checks that read the
     * course: no id yet, hidden, the default format and completion tracking of the site.
     *
     * @param array $new New course.
     * @return \stdClass
     */
    private static function stub(array $new): \stdClass {
        global $CFG;
        require_once($CFG->libdir . '/completionlib.php');
        $config = get_config('moodlecourse');
        $enabled = \core_plugin_manager::instance()->get_enabled_plugins('format') ?? [];
        $format = (string) ($config->format ?? '');
        if (!in_array($format, course_service::FORMATS, true) || !array_key_exists($format, $enabled)) {
            $format = 'topics';
            foreach (course_service::FORMATS as $candidate) {
                if (array_key_exists($candidate, $enabled)) {
                    $format = $candidate;
                    break;
                }
            }
        }
        return (object) [
            'id' => 0,
            'category' => (int) ($new['category_id'] ?? 0),
            'fullname' => self::text((string) ($new['full_name'] ?? ''), 254),
            'shortname' => self::text((string) ($new['short_name'] ?? ''), 100),
            'visible' => 0,
            'format' => $format,
            'enablecompletion' => \completion_info::is_enabled_for_site() ? (int) ($config->enablecompletion ?? 0) : 0,
            'groupmode' => (int) ($config->groupmode ?? 0),
            'groupmodeforce' => (int) ($config->groupmodeforce ?? 0),
            'defaultgroupingid' => 0,
            'lang' => '',
            'startdate' => 0,
            'enddate' => 0,
        ];
    }

    /**
     * An existing course of the plan, or not_found.
     *
     * @param mixed $courseid Course id sent.
     * @return \stdClass
     */
    private static function existing_course($courseid): \stdClass {
        global $DB;
        if (!is_int($courseid) || $courseid < 1) {
            throw new tool_exception('validation_error', 'course_id: must be the id of a course.');
        }
        $course = $courseid == SITEID ? false : $DB->get_record('course', ['id' => $courseid]);
        if (!$course) {
            throw base_tool::course_not_found($courseid);
        }
        return $course;
    }

    /**
     * Lines of an activity for the summary: in full (activity_service::describe()) or on one line, with the
     * activities inside a subsection.
     *
     * @param array $activity Activity.
     * @param string $indent Indentation.
     * @param bool $detailed Whether to describe it in full.
     * @return string[]
     */
    private static function activity_lines(array $activity, string $indent, bool $detailed): array {
        $prefix = isset($activity['ref']) && is_string($activity['ref']) ? '[' . self::text($activity['ref'], 40) . '] ' : '';
        if ($detailed) {
            $described = self::safe_lines(static fn() => activity_service::describe($activity));
            if ($described) {
                $out = [$indent . '- ' . $prefix . array_shift($described)];
                foreach ($described as $line) {
                    $out[] = $indent . '  ' . $line;
                }
                return $out;
            }
        }
        $out = [$indent . '- ' . $prefix . self::compact($activity)];
        foreach (self::list_of($activity['activities'] ?? null) as $child) {
            $out = array_merge($out, self::activity_lines($child, $indent . '  ', false));
        }
        return $out;
    }

    /**
     * One line for an activity: its type, name and key facts.
     *
     * @param array $activity Activity.
     * @return string
     */
    private static function compact(array $activity): string {
        $type = is_string($activity['type'] ?? null) ? $activity['type'] : '';
        $class = type_registry::get($type);
        $line = $class !== null ? $class::title() : "'" . self::text($type, 40) . "'";
        if (isset($activity['name']) && is_string($activity['name']) && self::text($activity['name'], 255) !== '') {
            $line .= " '" . self::text($activity['name'], 255) . "'";
        }
        $facts = [];
        if (!empty($activity['questions']) && is_array($activity['questions'])) {
            $marks = 0.0;
            foreach ($activity['questions'] as $question) {
                if (is_array($question) && ($question['type'] ?? '') !== 'description') {
                    $mark = $question['default_mark'] ?? 1;
                    $marks += is_int($mark) || is_float($mark) ? (float) $mark : 0.0;
                }
            }
            $facts[] = self::quantity(count($activity['questions']), 'question', 'questions') . ', '
                . self::number($marks) . ($marks == 1.0 ? ' mark' : ' marks');
        }
        $settings = isset($activity['settings']) && is_array($activity['settings']) ? $activity['settings'] : [];
        if (isset($settings['grade']) && (is_int($settings['grade']) || is_float($settings['grade']))) {
            $facts[] = 'maximum grade ' . self::number($settings['grade']);
        }
        if ($type === 'url' && isset($settings['external_url']) && is_string($settings['external_url'])) {
            $facts[] = 'link to ' . \core_text::substr(clean_param($settings['external_url'], PARAM_URL), 0, 300);
        }
        if (($activity['visible'] ?? null) === false) {
            $facts[] = 'hidden';
        }
        $mode = is_array($activity['completion'] ?? null) ? ($activity['completion']['mode'] ?? 'none') : 'none';
        if ($mode === 'manual' || $mode === 'auto') {
            $facts[] = 'completion ' . ($mode === 'auto' ? 'automatic' : 'marked by the student');
        }
        if (!empty($activity['availability']) && is_array($activity['availability'])) {
            $restriction = $activity['availability'];
            $facts[] = 'restricted: ' . implode(' ', self::safe_lines(static fn() => availability::describe($restriction)));
        }
        if (!empty($activity['addons']) && is_array($activity['addons'])) {
            $names = array_map(static fn($name): string => self::safe_key((string) $name), array_keys($activity['addons']));
            $facts[] = 'add-ons ' . implode(', ', $names);
        }
        if (!empty($activity['activities']) && is_array($activity['activities'])) {
            $facts[] = self::quantity(count($activity['activities']), 'activity', 'activities') . ' inside';
        }
        return $line . ($facts ? ' (' . implode('; ', $facts) . ')' : '') . '.';
    }

    /**
     * Lines from code that may fail on a plan that is not valid; none when it fails.
     *
     * @param callable $code Code returning lines.
     * @return string[]
     */
    private static function safe_lines(callable $code): array {
        try {
            return array_values(array_map('strval', (array) $code()));
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * The objects of a list sent by the caller, skipping anything else.
     *
     * @param mixed $list List.
     * @return array Index => object.
     */
    private static function list_of($list): array {
        if (!is_array($list) || ($list !== [] && !array_is_list($list))) {
            return [];
        }
        return array_filter($list, static fn($item): bool => is_array($item) && ($item === [] || !array_is_list($item)));
    }

    /**
     * Runs a check of a service and collects its error.
     *
     * @param array $errors Errors, updated.
     * @param string $path Path of the part checked, used when the error does not name one.
     * @param callable $code Check.
     * @return bool Whether it passed.
     */
    private static function attempt(array &$errors, string $path, callable $code): bool {
        if (count($errors) >= self::MAX_ERRORS) {
            return false;
        }
        try {
            $code();
            return true;
        } catch (tool_exception $e) {
            [$where, $message] = self::split($e->getMessage(), $path);
            self::add($errors, $where, $message, $e->error_code());
        } catch (\required_capability_exception $e) {
            self::add($errors, $path, 'you do not have permission to do this here.', 'permission_denied');
        } catch (\TypeError | \ValueError $e) {
            // A value of the wrong shape reached a service: the schema check reports it (merge()).
            $errors[] = ['path' => $path, 'message' => 'cannot be checked: a value has the wrong type.',
                'code' => 'validation_error', 'unchecked' => true];
        }
        return false;
    }

    /**
     * The problems of a plan: those of its schema, then those found by the checks of the services and of the plan,
     * except those in a part whose schema problem is already reported (a value of the wrong type, and anything inside
     * it), repeated ones, and a part that could not be checked because of a schema problem inside it.
     *
     * @param array $schemaerrors Problems of the schema.
     * @param array $errors Problems of the checks.
     * @return array Up to MAX_ERRORS problems ['path', 'message', 'code'].
     */
    private static function merge(array $schemaerrors, array $errors): array {
        $all = $schemaerrors;
        $seen = [];
        foreach ($schemaerrors as $error) {
            $seen[$error['path'] . "\n" . $error['message']] = true;
        }
        foreach ($errors as $error) {
            $where = $error['path'];
            $covered = isset($seen[$where . "\n" . $error['message']]);
            foreach ($schemaerrors as $schema) {
                if ($covered) {
                    break;
                }
                $at = $schema['path'];
                // An unknown member or too many members is a problem of the object itself, not of what is inside it.
                $itself = str_starts_with($schema['message'], 'has an unknown member')
                    || (str_starts_with($schema['message'], 'must have at most') && str_ends_with($schema['message'], 'members.'));
                if ($itself) {
                    $covered = $where === $at && str_starts_with($error['message'], 'has an unknown member');
                } else {
                    $covered = $where === $at || ($at !== ''
                        && (str_starts_with($where, $at . '.') || str_starts_with($where, $at . '[')));
                }
                if (!$covered && !empty($error['unchecked'])) {
                    $covered = $where === '' || str_starts_with($at, $where . '.') || str_starts_with($at, $where . '[');
                }
            }
            if ($covered) {
                continue;
            }
            unset($error['unchecked']);
            $all[] = $error;
            $seen[$where . "\n" . $error['message']] = true;
        }
        return array_slice($all, 0, self::MAX_ERRORS);
    }

    /**
     * Path and message of an error of a service: 'PATH: message', the form of the argument validator
     * ("'PATH' must be..."), or any other message, which belongs to the part checked.
     *
     * @param string $message Message.
     * @param string $fallback Path of the part checked.
     * @return array [path, message]
     */
    private static function split(string $message, string $fallback): array {
        $pathpattern = '[a-z_][a-z0-9_]*(?:\[\d+\])*(?:\.[a-z_][a-z0-9_]*(?:\[\d+\])*)*';
        if (preg_match('/^(' . $pathpattern . '): (.+)$/s', $message, $matches)) {
            return [$matches[1], $matches[2]];
        }
        if (preg_match("/^'(" . $pathpattern . ")' (.+)$/s", $message, $matches)) {
            return [$matches[1], $matches[2]];
        }
        return [$fallback, $message];
    }

    /**
     * Adds an error, up to MAX_ERRORS.
     *
     * @param array $errors Errors, updated.
     * @param string $path Path of the field.
     * @param string $message Message.
     * @param string $code Error code.
     * @return void
     */
    private static function add(array &$errors, string $path, string $message, string $code = 'validation_error'): void {
        if (count($errors) < self::MAX_ERRORS) {
            $errors[] = ['path' => $path, 'message' => $message,
                'code' => in_array($code, tool_exception::CODES, true) ? $code : 'validation_error'];
        }
    }

    /**
     * Text written by the caller, on one line, as it will be stored.
     *
     * @param string $text Text.
     * @param int $max Maximum length.
     * @return string
     */
    private static function text(string $text, int $max): string {
        $text = text_sanitizer::clean_plain((string) preg_replace('/\s+/u', ' ', $text), $max);
        return trim(clean_param($text, PARAM_TEXT));
    }

    /**
     * Plain text of a name Moodle formatted for HTML.
     *
     * @param string $text Formatted name.
     * @return string
     */
    private static function label(string $text): string {
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return text_sanitizer::clean_plain((string) preg_replace('/\s+/u', ' ', $text), 500);
    }

    /**
     * A number for a summary, without useless decimals.
     *
     * @param int|float $value Number.
     * @return string
     */
    private static function number($value): string {
        return rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.');
    }

    /**
     * A number of things, in the singular or the plural.
     *
     * @param int $count Number.
     * @param string $one Singular.
     * @param string $many Plural.
     * @return string
     */
    private static function quantity(int $count, string $one, string $many): string {
        return $count . ' ' . ($count === 1 ? $one : $many);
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
}
