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

namespace local_pluginiaconnect\local\tool\write;

use local_pluginiaconnect\local\policy\profile;
use local_pluginiaconnect\local\tool\call_context;
use local_pluginiaconnect\local\tool\tool_definition;
use local_pluginiaconnect\local\tool\tool_exception;
use local_pluginiaconnect\local\tool\tool_requirement;
use local_pluginiaconnect\local\tool\tool_result;
use local_pluginiaconnect\local\tool\write_tool;

/**
 * Amendment 3, C.5: adds one event to the calendar of a course or of one of its groups.
 *
 * Extended connection (D31), scope calendar.write. Always with approval on the site. A course event needs
 * moodle/calendar:manageentries in the course; a group event needs it too, or moodle/calendar:managegroupentries and
 * membership of the group (the rule of calendar_add_event_allowed() of the core), checked when it is requested and
 * again when it is applied. The group must belong to the course, and a course forced to "No groups" takes no group
 * events (calendar_get_allowed_types() of the core). No repetitions; name and description in plain text.
 * Additive: it never changes nor deletes an event.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class create_course_event extends write_tool {
    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'create_course_event';
    }

    /**
     * Endpoint of the tool (amendment 3, D31).
     *
     * @return string
     */
    public static function endpoint(): string {
        return 'extended';
    }

    /**
     * Tool definition.
     *
     * @return tool_definition
     */
    public static function definition(): tool_definition {
        return new tool_definition(
            self::name(),
            'Create course event',
            'Requests adding one event, without repetitions, to the calendar of a course or of one of its groups. '
                . 'It never changes an existing event.'
                . self::approval_text(),
            [
                'course_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Course.'],
                'group_id' => [
                    'type' => 'integer', 'minimum' => 1,
                    'description' => 'Optional: a group of the course. Not accepted in a course forced to work without groups.',
                ],
                'name' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255, 'description' => 'Name of the event.'],
                'description' => ['type' => 'string', 'maxLength' => 2000, 'description' => 'Optional, plain text.'],
                'start' => [
                    'type' => 'string', 'format' => 'date-time', 'maxLength' => 40,
                    'description' => 'Start, ISO 8601 with a time zone, for example 2027-03-01T10:00:00+01:00.',
                ],
                'duration_minutes' => [
                    'type' => 'integer', 'minimum' => 0, 'maximum' => 10080,
                    'description' => 'Optional duration in minutes; 0 or none for an event without duration.',
                ],
            ] + self::control_properties(false),
            ['course_id', 'name', 'start'],
            self::result_schema([
                'event_id' => ['type' => 'integer'],
                'name' => ['type' => 'string'],
                'url' => ['type' => 'string', 'format' => 'uri'],
            ]),
            false,
            true,
            false
        );
    }

    /**
     * Requirements: the calendar capabilities are checked by the tool, which accepts either of them.
     *
     * @return tool_requirement
     */
    public static function requirement(): tool_requirement {
        return new tool_requirement(profile::TEACHER, 'calendar.write', [], true, tool_requirement::APPROVAL_APPROVAL);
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
     * Checks the request and returns what will be stored.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call context.
     * @return array [course, group or null, name, description, start, duration]
     */
    private static function plan(array $args, call_context $call): array {
        $course = self::course((int) $args['course_id']);
        $context = \context_course::instance($course->id);
        $group = null;
        $manage = has_capability('moodle/calendar:manageentries', $context, $call->user);
        if (isset($args['group_id'])) {
            $group = groups_get_group((int) $args['group_id']);
            if (!$group || (int) $group->courseid !== (int) $course->id) {
                throw new tool_exception('not_found', self::ITEM_NOT_FOUND);
            }
            // As calendar_get_allowed_types() of the core: no group events in a course forced to "No groups" (review 3).
            if ((int) $course->groupmode === NOGROUPS && !empty($course->groupmodeforce)) {
                throw new tool_exception('conflict', 'This course is forced to work without groups: add the event to the '
                    . 'calendar of the course instead.');
            }
            $manage = $manage || (has_capability('moodle/calendar:managegroupentries', $context, $call->user)
                && groups_is_member($group->id, $call->user->id));
        }
        if (!$manage) {
            throw new tool_exception('permission_denied', 'You cannot add events to this calendar.');
        }
        $name = trim(clean_param(self::caller_text((string) $args['name'], 255), PARAM_TEXT));
        if ($name === '') {
            throw new tool_exception('validation_error', "'name' cannot be empty.");
        }
        $description = trim(clean_param(self::caller_text((string) ($args['description'] ?? ''), 2000), PARAM_TEXT));
        $start = self::timestamp((string) $args['start'], 'start');
        return [$course, $group, $name, $description, $start, 60 * (int) ($args['duration_minutes'] ?? 0)];
    }

    /**
     * Description of the change.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call context.
     * @return string|null
     */
    public function preview(array $args, call_context $call): ?string {
        [$course, $group, $name, $description, $start, $duration] = self::plan($args, $call);
        $context = \context_course::instance($course->id);
        return "Add the event '" . self::label($name) . "' to the calendar of "
            . ($group ? "the group '" . self::label(format_string($group->name, true, ['context' => $context])) . "' of " : '')
            . "the course '" . self::label(format_string($course->fullname, true, ['context' => $context])) . "', on "
            . self::shown_date($start) . ($duration ? ', lasting ' . ($duration / 60) . ' minutes' : '') . '. '
            . ($description === '' ? 'No description.' : "Description: '" . self::label($description) . "'.")
            . ' Every participant of the ' . ($group ? 'group' : 'course') . ' will see it.';
    }

    /**
     * Applies the change.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call context.
     * @return tool_result
     */
    public function execute(array $args, call_context $call): tool_result {
        global $CFG;
        require_once($CFG->dirroot . '/calendar/lib.php');
        [$course, $group, $name, $description, $start, $duration] = self::plan($args, $call);
        $event = \calendar_event::create((object) [
            'name' => $name,
            'description' => s($description),
            'format' => FORMAT_HTML,
            'courseid' => $course->id,
            'groupid' => $group ? $group->id : 0,
            'userid' => $call->user->id,
            'modulename' => '',
            'instance' => 0,
            'eventtype' => $group ? 'group' : 'course',
            'timestart' => $start,
            'timeduration' => $duration,
            'visible' => 1,
        ], false);
        if (!$event) {
            throw new tool_exception('conflict', 'The site did not create the event.');
        }
        return new tool_result([
            'event_id' => (int) $event->id,
            'name' => $name,
            'url' => (new \moodle_url('/calendar/view.php', ['view' => 'day', 'course' => $course->id,
                'time' => $start]))->out(false),
        ], 1, null, 'event', (int) $event->id);
    }

    /**
     * Output fields.
     *
     * @param string $profile Profile.
     * @return array
     */
    public static function output_fields(string $profile): array {
        return ['event_id', 'name', 'url'];
    }
}
