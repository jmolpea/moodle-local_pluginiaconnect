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
use local_pluginiaconnect\local\tool\learner_target;
use local_pluginiaconnect\local\tool\tool_definition;
use local_pluginiaconnect\local\tool\tool_exception;
use local_pluginiaconnect\local\tool\tool_requirement;
use local_pluginiaconnect\local\tool\tool_result;
use local_pluginiaconnect\local\tool\write_tool;

/**
 * Amendment 3, C.5: changes the start and end dates of one student's enrolment, manual or self enrolment.
 *
 * Extended connection (D31), scope enrol.write, manager profile. Always with approval on the site. Only enrolments
 * of the manual or self enrolment methods; needs enrol/manual:manage or enrol/self:manage, the one of the method, in
 * the course, checked when it is requested and again when it is applied. The person must be a student of the course
 * the caller sees, never the caller nor an administrator. An end in the past works as a suspension: the summary says
 * so. Refused when the dates are already those and when other courses are linked to this one by a course meta link
 * (the change would reach them). Uses enrol_plugin::update_user_enrol() of the core; the status of the enrolment is not
 * touched.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class set_enrolment_dates extends write_tool {
    /** @var string[] Methods this tool may change. */
    private const METHODS = ['manual', 'self'];

    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'set_enrolment_dates';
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
        $date = 'ISO 8601 with a time zone, for example 2027-03-01T00:00:00+01:00; an empty string removes the date.';
        return new tool_definition(
            self::name(),
            'Set enrolment dates',
            "Requests changing when one student's manual or self enrolment in a course starts and ends. An end in "
                . 'the past works as a suspension. Dates that are not sent stay as they are.'
                . self::approval_text(),
            [
                'course_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Course.'],
                'user_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Student of the course.'],
                'method' => [
                    'type' => 'string', 'enum' => self::METHODS,
                    'description' => 'Optional: the enrolment method, needed only when the student has both.',
                ],
                'time_start' => ['type' => 'string', 'maxLength' => 40, 'description' => "Optional start, {$date}"],
                'time_end' => ['type' => 'string', 'maxLength' => 40, 'description' => "Optional end, {$date}"],
            ] + self::control_properties(false),
            ['course_id', 'user_id'],
            self::result_schema([
                'course_id' => ['type' => 'integer'],
                'user_id' => ['type' => 'integer'],
                'method' => ['type' => 'string'],
                'time_start' => ['type' => ['string', 'null'], 'format' => 'date-time'],
                'time_end' => ['type' => ['string', 'null'], 'format' => 'date-time'],
            ]),
            false,
            true,
            true
        );
    }

    /**
     * Requirements: the capability of the method is checked by the tool.
     *
     * @return tool_requirement
     */
    public static function requirement(): tool_requirement {
        return new tool_requirement(profile::MANAGER, 'enrol.write', [], true, tool_requirement::APPROVAL_APPROVAL);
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
     * A date argument: unchanged when absent, 0 when empty.
     *
     * @param array $args Validated arguments.
     * @param string $name Argument name.
     * @param int $current Current value.
     * @return int
     */
    private static function date_arg(array $args, string $name, int $current): int {
        if (!array_key_exists($name, $args)) {
            return $current;
        }
        return $args[$name] === '' ? 0 : self::timestamp((string) $args[$name], $name);
    }

    /**
     * Checks the request.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call context.
     * @return array [course, user, user enrolment, instance, new start, new end]
     */
    private static function plan(array $args, call_context $call): array {
        global $DB;
        if (!array_key_exists('time_start', $args) && !array_key_exists('time_end', $args)) {
            throw new tool_exception('validation_error', "Send 'time_start', 'time_end' or both.");
        }
        $course = self::course((int) $args['course_id']);
        $context = \context_course::instance($course->id);
        $user = learner_target::learner($course, (int) $args['user_id'], $call->user);
        $methods = isset($args['method']) ? [$args['method']] : self::METHODS;
        [$in, $params] = $DB->get_in_or_equal($methods, SQL_PARAMS_NAMED);
        $rows = $DB->get_records_sql(
            "SELECT ue.*, e.enrol AS method
               FROM {user_enrolments} ue
               JOIN {enrol} e ON e.id = ue.enrolid
              WHERE e.courseid = :course AND ue.userid = :user AND e.enrol {$in}
           ORDER BY ue.id",
            $params + ['course' => $course->id, 'user' => $user->id]
        );
        if (!$rows) {
            throw new tool_exception('not_found', 'The student has no manual or self enrolment in this course.');
        }
        if (count($rows) > 1) {
            throw new tool_exception('validation_error', "The student has more than one such enrolment: send 'method'.");
        }
        $enrolment = reset($rows);
        if (!has_capability("enrol/{$enrolment->method}:manage", $context, $call->user)) {
            throw new tool_exception('permission_denied', 'You cannot change enrolments of this method in this course.');
        }
        $instance = $DB->get_record('enrol', ['id' => $enrolment->enrolid], '*', MUST_EXIST);
        $start = self::date_arg($args, 'time_start', (int) $enrolment->timestart);
        $end = self::date_arg($args, 'time_end', (int) $enrolment->timeend);
        if ($start && $end && $end <= $start) {
            throw new tool_exception('validation_error', "'time_end' must be after 'time_start'.");
        }
        // When the method removes the enrolment or the roles once it ends, an end date is a deferred removal (D24).
        $action = (int) enrol_get_plugin($enrolment->method)->get_config('expiredaction', ENROL_EXT_REMOVED_KEEP);
        if ($end && !in_array($action, [ENROL_EXT_REMOVED_KEEP, ENROL_EXT_REMOVED_SUSPEND], true)) {
            throw new tool_exception('conflict', 'On this site this enrolment method removes the enrolment or the roles '
                . 'when an enrolment ends, so the connector does not set an end date for it.');
        }
        // A change that changes nothing is not proposed (review 3).
        if ($start === (int) $enrolment->timestart && $end === (int) $enrolment->timeend) {
            throw new tool_exception('conflict', 'The enrolment already has these dates: nothing to change.');
        }
        // A course meta link copies the dates and the access of this enrolment to the linked courses, which the summary
        // does not list (review 3).
        if ($DB->record_exists('enrol', ['enrol' => 'meta', 'customint1' => $course->id])) {
            throw new tool_exception('conflict', 'Other courses are linked to this course by a course meta link, so the '
                . 'change would reach the enrolments there too: change the dates on the site.');
        }
        return [$course, $user, $enrolment, $instance, $start, $end];
    }

    /**
     * Description of the change.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call context.
     * @return string|null
     */
    public function preview(array $args, call_context $call): ?string {
        [$course, $user, $enrolment, , $start, $end] = self::plan($args, $call);
        $text = "Change the {$enrolment->method} enrolment of '" . self::label(learner_target::name($user, $course))
            . "' in the course '"
            . self::label(format_string($course->fullname, true, ['context' => \context_course::instance($course->id)]))
            . "': start from " . self::shown_date((int) $enrolment->timestart) . ' to ' . self::shown_date($start)
            . ', end from ' . self::shown_date((int) $enrolment->timeend) . ' to ' . self::shown_date($end) . '.';
        if ($end && $end < time()) {
            $text .= ' The end is in the past: the student will lose access to the course, as with a suspension.';
        } else if ($start > time()) {
            $text .= ' The start is in the future: the student will not have access until then.';
        }
        return $text;
    }

    /**
     * Applies the change.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call context.
     * @return tool_result
     */
    public function execute(array $args, call_context $call): tool_result {
        [$course, $user, $enrolment, $instance, $start, $end] = self::plan($args, $call);
        require_capability("enrol/{$enrolment->method}:manage", \context_course::instance($course->id));
        enrol_get_plugin($enrolment->method)->update_user_enrol($instance, (int) $user->id, null, $start, $end);
        return new tool_result([
            'course_id' => (int) $course->id,
            'user_id' => (int) $user->id,
            'method' => (string) $enrolment->method,
            'time_start' => self::iso($start ?: null),
            'time_end' => self::iso($end ?: null),
        ], 1, null, 'user_enrolments', (int) $enrolment->id);
    }

    /**
     * Output fields.
     *
     * @param string $profile Profile.
     * @return array
     */
    public static function output_fields(string $profile): array {
        return ['course_id', 'user_id', 'method', 'time_start', 'time_end'];
    }
}
