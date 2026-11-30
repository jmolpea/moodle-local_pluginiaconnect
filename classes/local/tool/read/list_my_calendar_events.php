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

namespace local_pluginiaconnect\local\tool\read;

use local_pluginiaconnect\local\policy\context_filter;
use local_pluginiaconnect\local\policy\profile;
use local_pluginiaconnect\local\tool\base_tool;
use local_pluginiaconnect\local\tool\call_context;
use local_pluginiaconnect\local\tool\report_helper;
use local_pluginiaconnect\local\tool\tool_definition;
use local_pluginiaconnect\local\tool\tool_exception;
use local_pluginiaconnect\local\tool\tool_requirement;
use local_pluginiaconnect\local\tool\tool_result;

/**
 * Amendment 3, C.2.10: calendar events of the signed-in user in a period.
 *
 * Built like core_calendar_get_calendar_events for a user without moodle/calendar:manageentries, and on purpose
 * without its shortcut for those who have it: site events, events of the courses the user is enrolled in (and
 * allowed by the connector scope), of their groups and their own events, with the events of activities only when
 * the activity is visible to the user (cm_info::uservisible). Hidden events are left out.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class list_my_calendar_events extends base_tool {
    /** @var int Longest period, in days. */
    private const MAX_DAYS = 62;

    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'list_my_calendar_events';
    }

    /**
     * Tool definition.
     *
     * @return tool_definition
     */
    public static function definition(): tool_definition {
        return new tool_definition(
            self::name(),
            'List my calendar events',
            'Lists the calendar events of the signed-in user in a period of at most 62 days: site events, events of '
                . 'their courses and groups and their own events, in date order. Events of activities appear only when '
                . 'the user can see the activity. Each event gives its name, type, course, start, duration and link.',
            [
                'from' => [
                    'type' => 'string', 'format' => 'date-time', 'maxLength' => 40,
                    'description' => 'Start of the period, ISO 8601 with a time zone, for example 2027-03-01T00:00:00+01:00.',
                ],
                'to' => [
                    'type' => 'string', 'format' => 'date-time', 'maxLength' => 40,
                    'description' => 'End of the period, ISO 8601 with a time zone. At most 62 days after the start.',
                ],
            ] + self::paging_properties(),
            ['from', 'to'],
            [
                'type' => 'object',
                'properties' => [
                    'from' => ['type' => 'string', 'format' => 'date-time'],
                    'to' => ['type' => 'string', 'format' => 'date-time'],
                    'events' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'event_id' => ['type' => 'integer'],
                                'name' => ['type' => 'string'],
                                'type' => ['type' => 'string'],
                                'course_id' => ['type' => ['integer', 'null']],
                                'activity_type' => ['type' => ['string', 'null']],
                                'start' => ['type' => 'string', 'format' => 'date-time'],
                                'duration_seconds' => ['type' => 'integer'],
                                'url' => ['type' => 'string', 'format' => 'uri'],
                            ],
                        ],
                    ],
                ],
            ]
        );
    }

    /**
     * Requirements.
     *
     * @return tool_requirement
     */
    public static function requirement(): tool_requirement {
        return new tool_requirement(profile::STUDENT, 'courses.read');
    }

    /**
     * The user's own calendar.
     *
     * @param array $args Validated arguments.
     * @return \context
     */
    public function resolve_context(array $args): \context {
        return \context_system::instance();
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
        require_once($CFG->dirroot . '/calendar/lib.php');
        $from = report_helper::timestamp((string) $args['from'], 'from');
        $to = report_helper::timestamp((string) $args['to'], 'to');
        if ($to <= $from) {
            throw new tool_exception('validation_error', "'to' must be later than 'from'.");
        }
        if ($to - $from > self::MAX_DAYS * DAYSECS) {
            throw new tool_exception('limit_exceeded', 'The period may cover at most ' . self::MAX_DAYS . ' days.');
        }
        $courses = [];
        foreach (enrol_get_users_courses((int) $call->user->id, true) as $course) {
            if (context_filter::is_course_allowed((int) $course->id) && can_access_course($course, $call->user, '', true)) {
                $courses[] = (int) $course->id;
            }
        }
        $groups = [];
        foreach ($courses as $courseid) {
            foreach (groups_get_user_groups($courseid, (int) $call->user->id)[0] ?? [] as $groupid) {
                $groups[] = (int) $groupid;
            }
        }
        $list = calendar_get_legacy_events(
            $from,
            $to - 1,
            [(int) $call->user->id],
            $groups ?: false,
            array_merge($courses, [SITEID]),
            true,
            true,
            []
        );
        $events = [];
        foreach ($list as $event) {
            $courseid = (int) $event->courseid;
            if (!empty($event->categoryid)) {
                continue;
            }
            if (!empty($event->modulename)) {
                // A user override of a quiz or an assignment is stored without course and with the user's id: its
                // course comes from the activity, and the usual checks apply to it.
                if (!$courseid && (int) $event->userid === (int) $call->user->id && !empty($event->instance)) {
                    $owner = get_coursemodule_from_instance($event->modulename, (int) $event->instance);
                    $courseid = $owner ? (int) $owner->course : 0;
                }
                if (!$courseid || !in_array($courseid, $courses, true)) {
                    continue;
                }
                $instances = get_fast_modinfo($courseid, $call->user->id)->get_instances_of($event->modulename);
                $cm = $instances[$event->instance] ?? null;
                if (!$cm || !$cm->uservisible) {
                    continue;
                }
            } else if (
                (int) $event->userid !== (int) $call->user->id && $courseid !== SITEID
                    && !in_array($courseid, $courses, true)
            ) {
                continue;
            }
            if ($event->eventtype === 'user' && (int) $event->userid !== (int) $call->user->id) {
                continue;
            }
            $events[] = [
                'event_id' => (int) $event->id,
                'name' => self::label(format_string($event->name, true, ['context' => $courseid && $courseid !== SITEID
                    ? \context_course::instance($courseid) : \context_system::instance()])),
                'type' => (string) $event->eventtype,
                'course_id' => $courseid && $courseid !== SITEID ? $courseid : null,
                'activity_type' => !empty($event->modulename) ? (string) $event->modulename : null,
                'start' => self::iso((int) $event->timestart),
                'duration_seconds' => max(0, (int) $event->timeduration),
                'url' => (new \moodle_url('/calendar/view.php', ['view' => 'day', 'time' => (int) $event->timestart]))
                    ->out(false),
            ];
        }
        usort($events, static fn($a, $b) => [$a['start'], $a['event_id']] <=> [$b['start'], $b['event_id']]);
        [$page, $next] = self::page($events, $args);
        return new tool_result(['from' => self::iso($from), 'to' => self::iso($to), 'events' => $page], count($page), $next);
    }

    /**
     * Output fields.
     *
     * @param string $profile Profile of the token.
     * @return array
     */
    public static function output_fields(string $profile): array {
        return ['from', 'to',
            'events' => ['*' => ['event_id', 'name', 'type', 'course_id', 'activity_type', 'start', 'duration_seconds', 'url']]];
    }
}
