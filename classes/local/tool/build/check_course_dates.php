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

namespace local_pluginiaconnect\local\tool\build;

use local_pluginiaconnect\local\build\activity_service;
use local_pluginiaconnect\local\build\availability;
use local_pluginiaconnect\local\build\enrolment_service;
use local_pluginiaconnect\local\mcp\tool_registry;
use local_pluginiaconnect\local\policy\profile;
use local_pluginiaconnect\local\policy\site_policy;
use local_pluginiaconnect\local\tool\base_tool;
use local_pluginiaconnect\local\tool\call_context;
use local_pluginiaconnect\local\tool\tool_definition;
use local_pluginiaconnect\local\tool\tool_exception;
use local_pluginiaconnect\local\tool\tool_requirement;
use local_pluginiaconnect\local\tool\tool_result;

/**
 * 0.6.0, pilot: the dates a copied course still carries from its previous run and that close something or mislead.
 *
 * Course-building connection, scope build.read, teacher profile; the user also needs moodle/course:update or
 * moodle/course:manageactivities in the course, as for get_course_structure. Like every tool added after 1.0 it is
 * switched off for every profile until an administrator switches it on in "Actions by profile".
 *
 * It only reads. A date is reported when it is earlier than the reference: now, or the start date of the course when
 * that is later. With 'shift_days' each date found also comes with the date it would be if moved by that many days
 * (same time of day in the time zone of the user): a calculation, nothing is written. Changing a date is done with the
 * tool named in 'fix_tool', which already asks for a confirmation or an approval. A tool is only named when this
 * connection can use it now (switched on for its profile, inside its scopes, allowed to its assistant and with the
 * site not in read-only mode): otherwise 'fix_tool' and 'fix_argument' are null.
 *
 * What is read (closing dates and reference dates; opening dates are never a problem once they have passed):
 * - the end date of the course;
 * - the "until" date of the access restriction of every section and activity, when the restriction can be read in
 *   the simple form of {@see availability::from_json()} (the ones that cannot are counted in
 *   'restrictions_not_read'). A section delegated to an activity (a subsection) is read once, as that activity:
 *   Moodle keeps the same restriction in both and update_section does not touch delegated sections;
 * - the date every activity is expected to be completed by;
 * - the own dates of the types in OWN_DATES;
 * - the end of enrolment of every enrolment method (only for who may review enrolments).
 *
 * What is not read: the own dates of any other type of activity (the types present are named in
 * 'types_not_checked'), overrides for users or groups, dates of individual enrolments, dates inside conditions nested
 * in an access restriction, dates of the gradebook, of the calendar and of the contents of an activity.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class check_course_dates extends base_tool {
    /** @var int Most days a date may be moved by, either way: ten years. */
    private const MAX_SHIFT_DAYS = 3660;

    /**
     * @var array Own dates read for each type: module name => [kind => [column, whether it closes something, the
     *      member of 'settings' update_activity takes for it (null when that tool cannot change it)]].
     */
    private const OWN_DATES = [
        'assign' => [
            'due_date' => ['duedate', false, 'due_date'],
            'cutoff_date' => ['cutoffdate', true, 'cutoff_date'],
            'grading_due_date' => ['gradingduedate', false, 'grading_due_date'],
        ],
        'quiz' => ['close' => ['timeclose', true, 'close']],
        'forum' => [
            'due_date' => ['duedate', false, 'due_date'],
            'cutoff_date' => ['cutoffdate', true, 'cutoff_date'],
        ],
        'choice' => ['close' => ['timeclose', true, 'close']],
        'feedback' => ['close' => ['timeclose', true, 'close']],
        'workshop' => [
            'submission_end' => ['submissionend', true, 'submission_end'],
            'assessment_end' => ['assessmentend', true, 'assessment_end'],
        ],
        'lesson' => ['deadline' => ['deadline', true, null]],
    ];

    /** @var string[] Types that have no date of their own that closes anything: nothing is missed in them. */
    private const NO_OWN_DATES = ['label', 'page', 'book', 'url', 'resource', 'folder', 'imscp', 'glossary', 'subsection',
        'wiki'];

    /** @var array What each kind of date does, said to the assistant. */
    private const EFFECTS = [
        'course_end' => 'End date of the course: after it the course is listed as past. It does not stop anybody from '
            . 'entering.',
        'access_until' => 'Access restriction: students cannot open this after the date.',
        'completion_expected' => 'Date the activity is expected to be completed by: a reference for tracking, it closes '
            . 'nothing.',
        'due_date' => 'Due date: what is handed in after it is marked as late. It closes nothing.',
        'cutoff_date' => 'Cut-off date: nothing can be handed in or posted after it.',
        'grading_due_date' => 'Reminder for teachers of when grading is due. It closes nothing.',
        'close' => 'Closing date: students cannot answer or start an attempt after it.',
        'submission_end' => 'End of submissions: nothing can be submitted after it, unless late submissions are allowed.',
        'assessment_end' => 'End of the assessment by peers: nothing can be assessed after it.',
        'deadline' => 'Deadline of the lesson: students cannot do it after the date.',
        'enrolment_end' => 'End of enrolment with this method: nobody can enrol with it after the date.',
    ];

    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'check_course_dates';
    }

    /**
     * Endpoint of the tool (amendment 4, E4-5).
     *
     * @return string
     */
    public static function endpoint(): string {
        return 'build';
    }

    /**
     * Tool definition.
     *
     * @return tool_definition
     */
    public static function definition(): tool_definition {
        $date = ['type' => ['string', 'null'], 'format' => 'date-time'];
        return new tool_definition(
            self::name(),
            'Check course dates',
            'Finds the dates a course still carries from an earlier run, typically after it was copied: closing dates, '
                . 'access restrictions, expected completion dates and the end of the course and of enrolment that are '
                . "earlier than 'reference_date' (now, or the start of the course when that is later); in a running "
                . "course, activities closed on purpose are listed too. It changes nothing: 'blocks' tells the dates "
                . "that close something to students from the ones that are only a reference, and with 'shift_days' "
                . "each date also comes with 'proposed_date', the same date moved by that many days. A date is changed "
                . "with the tool named in 'fix_tool' and the argument in 'fix_argument', after reading the current "
                . "values with 'get_course_structure'. Only some kinds of date are read: 'types_not_checked' and "
                . "'restrictions_not_read' say what was left out.",
            [
                'course_id' => [
                    'type' => 'integer', 'minimum' => 1,
                    'description' => "Course, as returned by 'search_courses' or 'list_my_courses'.",
                ],
                'shift_days' => [
                    'type' => 'integer', 'minimum' => -self::MAX_SHIFT_DAYS, 'maximum' => self::MAX_SHIFT_DAYS,
                    'description' => "Optional: days to move each date found by, to fill 'proposed_date' (for example 365). "
                        . 'Only a calculation: nothing is changed.',
                ],
            ] + self::paging_properties(),
            ['course_id'],
            [
                'type' => 'object',
                'properties' => [
                    'course' => [
                        'type' => 'object',
                        'properties' => [
                            'id' => ['type' => 'integer'],
                            'full_name' => ['type' => 'string'],
                            'visible' => ['type' => 'boolean'],
                            'start_date' => $date,
                            'end_date' => $date,
                        ],
                    ],
                    'reference_date' => [
                        'type' => 'string', 'format' => 'date-time',
                        'description' => 'Dates earlier than this one are reported.',
                    ],
                    'shift_days' => ['type' => ['integer', 'null']],
                    'checked' => [
                        'type' => 'object',
                        'description' => 'How much was looked at.',
                        'properties' => [
                            'sections' => ['type' => 'integer'],
                            'activities' => ['type' => 'integer'],
                            'enrolment_methods' => ['type' => 'integer'],
                            'dates' => ['type' => 'integer', 'description' => 'Dates that are set, early or not.'],
                        ],
                    ],
                    'found' => [
                        'type' => 'object',
                        'properties' => [
                            'total' => ['type' => 'integer'],
                            'blocking' => ['type' => 'integer'],
                        ],
                    ],
                    'dates' => [
                        'type' => 'array',
                        'description' => 'The early dates, the ones that close something first, then in course order.',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'scope' => ['type' => 'string', 'enum' => ['course', 'section', 'activity', 'enrolment_method']],
                                'id' => [
                                    'type' => 'integer',
                                    'description' => 'Course id, section id (not its number), cmid or enrolment method id.',
                                ],
                                'type' => [
                                    'type' => ['string', 'null'],
                                    'description' => 'Type of the activity or of the enrolment method.',
                                ],
                                'name' => ['type' => 'string'],
                                'section_number' => ['type' => ['integer', 'null']],
                                'visible' => ['type' => ['boolean', 'null']],
                                'kind' => ['type' => 'string', 'enum' => array_keys(self::EFFECTS)],
                                'date' => ['type' => 'string', 'format' => 'date-time'],
                                'past' => ['type' => 'boolean', 'description' => 'Whether the date has already passed.'],
                                'blocks' => [
                                    'type' => 'boolean',
                                    'description' => 'Whether the date closes something to students; false for a reference.',
                                ],
                                'effect' => ['type' => 'string'],
                                'fix_tool' => [
                                    'type' => ['string', 'null'],
                                    'description' => 'Tool that can change this date; null when no tool of this connection can.',
                                ],
                                'fix_argument' => ['type' => ['string', 'null']],
                                'proposed_date' => $date,
                            ],
                        ],
                    ],
                    'types_not_checked' => [
                        'type' => 'array',
                        'description' => 'Types of activity of the course whose own dates this tool does not read; only '
                            . 'their access restriction and expected completion date were checked.',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'type' => ['type' => 'string'],
                                'activities' => ['type' => 'integer'],
                            ],
                        ],
                    ],
                    'restrictions_not_read' => [
                        'type' => 'integer',
                        'description' => 'Sections and activities whose access restriction has conditions this tool cannot '
                            . 'read in full; a date inside them may have been missed.',
                    ],
                ],
            ]
        );
    }

    /**
     * Requirements: the teacher profile and the read scope of the course-building connection, as get_course_structure.
     * The capability to edit the course is checked in execute(): either of two capabilities is enough.
     *
     * @return tool_requirement
     */
    public static function requirement(): tool_requirement {
        return new tool_requirement(profile::TEACHER, 'build.read');
    }

    /**
     * The course.
     *
     * @param array $args Validated arguments.
     * @return \context
     */
    public function resolve_context(array $args): \context {
        return \context_course::instance((int) self::course((int) $args['course_id'])->id);
    }

    /**
     * Runs the tool.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call data.
     * @return tool_result
     */
    public function execute(array $args, call_context $call): tool_result {
        global $CFG;
        require_once($CFG->dirroot . '/course/lib.php');
        require_once($CFG->libdir . '/enrollib.php');
        $course = self::course((int) $args['course_id']);
        $context = \context_course::instance((int) $course->id);
        if (!has_any_capability(['moodle/course:update', 'moodle/course:manageactivities'], $context)) {
            throw new tool_exception('permission_denied', 'You do not have permission to do this here.');
        }
        $now = time();
        $reference = max($now, (int) $course->startdate);
        $shift = isset($args['shift_days']) ? (int) $args['shift_days'] : null;
        $modinfo = get_fast_modinfo($course);
        $format = course_get_format($course);
        $coursename = format_string((string) $course->fullname, true, ['context' => $context]);
        // A tool that changes a date is only named when this connection can call it now.
        $grant = $call->grant;
        $usable = site_policy::usable_tools(
            $grant->profile,
            $grant->scopes,
            $grant->actorid,
            tool_registry::endpoint_of_grant($grant)
        );
        $fix = static fn(string $tool, string $argument): array => isset($usable[$tool]) ? [$tool, $argument] : [null, null];

        // Every date that is set, wherever it is: [scope, id, type, name, section number, visible, kind, timestamp,
        // blocks, fix tool, fix argument].
        $dates = [];
        if ((int) $course->enddate > 0) {
            $dates[] = array_merge(
                ['course', (int) $course->id, null, $coursename, null, (bool) $course->visible, 'course_end',
                    (int) $course->enddate, false],
                $fix('update_course_settings', 'end_date')
            );
        }
        $unread = 0;
        $sections = 0;
        foreach ($modinfo->get_section_info_all() as $section) {
            // A subsection is read below, as the activity it belongs to.
            if (!empty($section->component)) {
                continue;
            }
            $sections++;
            $until = self::until($section->availability, $unread);
            if ($until !== null) {
                $dates[] = array_merge(
                    ['section', (int) $section->id, null, (string) $format->get_section_name($section),
                        (int) $section->section, (bool) $section->visible, 'access_until', $until, true],
                    $fix('update_section', 'availability.until')
                );
            }
        }
        $activities = 0;
        $instances = [];
        $unchecked = [];
        foreach ($modinfo->get_cms() as $cm) {
            if (!empty($cm->deletioninprogress)) {
                continue;
            }
            $activities++;
            // Only the types the course-building connection edits can be changed with update_activity.
            $editable = isset($usable['update_activity']) && activity_service::type_for($cm->modname) !== null;
            $fixtool = $editable ? 'update_activity' : null;
            $row = ['activity', (int) $cm->id, (string) $cm->modname, (string) $cm->get_formatted_name(),
                (int) $cm->sectionnum, (bool) $cm->visible];
            $until = self::until($cm->availability, $unread);
            if ($until !== null) {
                $dates[] = array_merge($row, ['access_until', $until, true, $fixtool, $fixtool ? 'availability.until' : null]);
            }
            if ((int) $cm->completionexpected > 0) {
                $dates[] = array_merge($row, ['completion_expected', (int) $cm->completionexpected, false, $fixtool,
                    $fixtool ? 'completion.expected' : null]);
            }
            if (isset(self::OWN_DATES[$cm->modname])) {
                $instances[$cm->modname][(int) $cm->instance] = [$row, $fixtool];
            } else if (!in_array($cm->modname, self::NO_OWN_DATES, true)) {
                $unchecked[$cm->modname] = ($unchecked[$cm->modname] ?? 0) + 1;
            }
        }
        foreach ($instances as $modname => $byinstance) {
            foreach (self::own_dates($modname, array_keys($byinstance)) as $instanceid => $own) {
                [$row, $fixtool] = $byinstance[$instanceid];
                foreach ($own as $kind => $timestamp) {
                    [, $blocks, $setting] = self::OWN_DATES[$modname][$kind];
                    $canfix = $fixtool !== null && $setting !== null;
                    $dates[] = array_merge($row, [$kind, $timestamp, $blocks, $canfix ? $fixtool : null,
                        $canfix ? 'settings.' . $setting : null]);
                }
            }
        }
        $methods = 0;
        if (has_capability('moodle/course:enrolreview', $context)) {
            foreach (enrol_get_instances((int) $course->id, false) as $instance) {
                $methods++;
                if ((int) $instance->enrolenddate <= 0) {
                    continue;
                }
                $plugin = enrol_get_plugin((string) $instance->enrol);
                // Only the methods the connection edits and that take an end of enrolment.
                $canfix = in_array($instance->enrol, enrolment_service::TYPES, true)
                    && in_array($instance->enrol, ['self', 'courseinvitation'], true);
                $dates[] = array_merge(
                    ['enrolment_method', (int) $instance->id, (string) $instance->enrol,
                        $plugin ? (string) $plugin->get_instance_name($instance) : (string) $instance->enrol, null,
                        (int) $instance->status === ENROL_INSTANCE_ENABLED, 'enrolment_end', (int) $instance->enrolenddate,
                        true],
                    $canfix ? $fix('update_enrolment_method', 'settings.enrol_end') : [null, null]
                );
            }
        }

        $found = [];
        foreach ($dates as $position => $entry) {
            [$scope, $id, $type, $name, $sectionnum, $visible, $kind, $timestamp, $blocks, $fixtool, $fixargument] = $entry;
            if ($timestamp >= $reference) {
                continue;
            }
            $found[] = [
                'scope' => $scope,
                'id' => $id,
                'type' => $type,
                'name' => self::label($name),
                'section_number' => $sectionnum,
                'visible' => $visible,
                'kind' => $kind,
                'date' => self::iso($timestamp),
                'past' => $timestamp < $now,
                'blocks' => $blocks,
                'effect' => self::EFFECTS[$kind],
                'fix_tool' => $fixtool,
                'fix_argument' => $fixargument,
                'proposed_date' => $shift === null ? null : self::iso(self::shifted($timestamp, $shift)),
                'position' => $position,
            ];
        }
        // The ones that close something first; inside each group, the order of the course.
        usort($found, static fn(array $a, array $b): int => [!$a['blocks'], $a['position']] <=> [!$b['blocks'], $b['position']]);
        $blocking = count(array_filter($found, static fn(array $entry): bool => $entry['blocks']));
        [$page, $next] = self::page($found, $args);
        ksort($unchecked);
        $types = [];
        foreach ($unchecked as $modname => $count) {
            $types[] = ['type' => (string) $modname, 'activities' => $count];
        }
        return new tool_result([
            'course' => [
                'id' => (int) $course->id,
                'full_name' => self::label($coursename),
                'visible' => (bool) $course->visible,
                'start_date' => self::iso((int) $course->startdate),
                'end_date' => self::iso((int) $course->enddate),
            ],
            'reference_date' => self::iso($reference),
            'shift_days' => $shift,
            'checked' => [
                'sections' => $sections,
                'activities' => $activities,
                'enrolment_methods' => $methods,
                'dates' => count($dates),
            ],
            'found' => ['total' => count($found), 'blocking' => $blocking],
            'dates' => array_map(static function (array $entry): array {
                unset($entry['position']);
                return $entry;
            }, $page),
            'types_not_checked' => $types,
            'restrictions_not_read' => $unread,
        ], count($page), $next, 'course', (int) $course->id);
    }

    /**
     * Output fields: the closed list of the answer.
     *
     * @param string $profile Profile of the token.
     * @return array
     */
    public static function output_fields(string $profile): array {
        return [
            'course' => ['id', 'full_name', 'visible', 'start_date', 'end_date'],
            'reference_date',
            'shift_days',
            'checked' => ['sections', 'activities', 'enrolment_methods', 'dates'],
            'found' => ['total', 'blocking'],
            'dates' => ['*' => ['scope', 'id', 'type', 'name', 'section_number', 'visible', 'kind', 'date', 'past', 'blocks',
                'effect', 'fix_tool', 'fix_argument', 'proposed_date']],
            'types_not_checked' => ['*' => ['type', 'activities']],
            'restrictions_not_read',
        ];
    }

    /**
     * The "until" date of a stored access restriction, when it can be read.
     *
     * @param string|null $json Stored availability.
     * @param int $unread Counter of the restrictions that could not be read in full, incremented here.
     * @return int|null Timestamp, or null when there is no such date.
     */
    private static function until(?string $json, int &$unread): ?int {
        if ($json === null || trim($json) === '') {
            return null;
        }
        $simple = availability::from_json($json);
        if (!empty($simple['other'])) {
            $unread++;
        }
        if (empty($simple['until'])) {
            return null;
        }
        $timestamp = strtotime((string) $simple['until']);
        return $timestamp === false ? null : $timestamp;
    }

    /**
     * The own dates that are set in some activities of one type, with one query for the type.
     *
     * @param string $modname Module name, a key of OWN_DATES.
     * @param int[] $instanceids Instance ids.
     * @return array Instance id => [kind => timestamp], only the dates that are set.
     */
    private static function own_dates(string $modname, array $instanceids): array {
        global $DB;
        $columns = array_column(self::OWN_DATES[$modname], 0);
        $found = [];
        foreach ($DB->get_records_list($modname, 'id', $instanceids, 'id', 'id, ' . implode(', ', $columns)) as $record) {
            foreach (self::OWN_DATES[$modname] as $kind => [$column]) {
                if ((int) $record->$column > 0) {
                    $found[(int) $record->id][$kind] = (int) $record->$column;
                }
            }
        }
        return $found;
    }

    /**
     * A date moved by a number of days, keeping the time of day in the time zone of the user (a change of clocks in
     * between does not move it by an hour).
     *
     * @param int $timestamp Date.
     * @param int $days Days, negative to move it back.
     * @return int
     */
    private static function shifted(int $timestamp, int $days): int {
        $date = new \DateTime('@' . $timestamp);
        $date->setTimezone(\core_date::get_user_timezone_object());
        $date->modify(($days >= 0 ? '+' : '-') . abs($days) . ' days');
        return $date->getTimestamp();
    }
}
