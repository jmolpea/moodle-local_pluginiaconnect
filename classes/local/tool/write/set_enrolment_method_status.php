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
 * Amendment 3, C.5: switches one enrolment method of a course on or off.
 *
 * Extended connection (D31), scope enrol.write, manager profile. Always with approval on the site. Only manual and
 * self enrolment, never cohort sync, meta link or any other method. Needs moodle/course:enrolconfig in the course and
 * the rule of the method itself (enrol_plugin::can_hide_show_instance(): enrol/manual:config or enrol/self:config).
 * The summary says how many enrolments the method holds, that switching it off stops their access, and warns when
 * self enrolment would be switched on without an enrolment key. Refused when the method is already in that state and
 * when other courses are linked to this one by a course meta link (they would be re-synced). Uses
 * enrol_plugin::update_status(); the method and its enrolments are never removed.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class set_enrolment_method_status extends write_tool {
    /** @var string[] Methods this tool may change. */
    public const METHODS = ['manual', 'self'];

    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'set_enrolment_method_status';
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
            'Set enrolment method status',
            'Requests switching one manual or self enrolment method of a course on or off. Switching it off stops the '
                . 'access of everybody enrolled through it, without removing their enrolments.'
                . self::approval_text(),
            [
                'course_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Course.'],
                'method_id' => [
                    'type' => 'integer', 'minimum' => 1,
                    'description' => "Enrolment method, as returned by 'list_course_enrolment_methods'.",
                ],
                'enabled' => ['type' => 'boolean', 'description' => 'True to switch the method on, false to switch it off.'],
            ] + self::control_properties(false),
            ['course_id', 'method_id', 'enabled'],
            self::result_schema([
                'course_id' => ['type' => 'integer'],
                'method_id' => ['type' => 'integer'],
                'method' => ['type' => 'string'],
                'enabled' => ['type' => 'boolean'],
                'changed' => ['type' => 'boolean'],
            ]),
            false,
            true,
            true
        );
    }

    /**
     * Requirements.
     *
     * @return tool_requirement
     */
    public static function requirement(): tool_requirement {
        return new tool_requirement(
            profile::MANAGER,
            'enrol.write',
            ['moodle/course:enrolconfig'],
            true,
            tool_requirement::APPROVAL_APPROVAL
        );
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
     * Checks the request.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call context.
     * @return array [course, instance, plugin, new status]
     */
    private static function plan(array $args, call_context $call): array {
        global $DB;
        $course = self::course((int) $args['course_id']);
        $instance = $DB->get_record('enrol', ['id' => (int) $args['method_id'], 'courseid' => $course->id]);
        if (!$instance) {
            throw new tool_exception('not_found', self::ITEM_NOT_FOUND);
        }
        if (!in_array((string) $instance->enrol, self::METHODS, true)) {
            throw new tool_exception('permission_denied', 'Only manual and self enrolment methods can be switched here.');
        }
        $plugin = enrol_get_plugin((string) $instance->enrol);
        if (!$plugin || !enrol_is_enabled((string) $instance->enrol)) {
            throw new tool_exception('conflict', 'This enrolment method is switched off for the whole site.');
        }
        if (!$plugin->can_hide_show_instance($instance)) {
            throw new tool_exception('permission_denied', 'You cannot switch this enrolment method in this course.');
        }
        $status = empty($args['enabled']) ? ENROL_INSTANCE_DISABLED : ENROL_INSTANCE_ENABLED;
        // A change that changes nothing is not proposed (review 3).
        if ((int) $instance->status === $status) {
            throw new tool_exception('conflict', 'This enrolment method is already '
                . ($status === ENROL_INSTANCE_ENABLED ? 'on' : 'off') . ': nothing to change.');
        }
        // A course meta link re-syncs the linked courses when a method of this course changes: their enrolments and
        // roles would change too, which the summary does not list (review 3).
        if ($DB->record_exists('enrol', ['enrol' => 'meta', 'customint1' => $course->id])) {
            throw new tool_exception('conflict', 'Other courses are linked to this course by a course meta link, so the '
                . 'change would reach their enrolments too: switch the method on the site.');
        }
        // Switching a method off cuts access: never the user's own enrolment nor an administrator's (C.5, review 1127 I2).
        if ($status === ENROL_INSTANCE_DISABLED) {
            $userids = $DB->get_fieldset_select('user_enrolments', 'userid', 'enrolid = :e', ['e' => $instance->id]);
            foreach ($userids as $userid) {
                if ((int) $userid === (int) $call->user->id || is_siteadmin((int) $userid)) {
                    throw new tool_exception('conflict', 'This enrolment method holds your own enrolment or that of a site '
                        . 'administrator: switch it off on the site.');
                }
            }
        }
        return [$course, $instance, $plugin, $status];
    }

    /**
     * Enrolments of the method whose person holds in the course a role that is not of the student archetype.
     *
     * @param \stdClass $instance Enrolment instance.
     * @return int
     */
    private static function non_student_enrolments(\stdClass $instance): int {
        global $DB;
        $context = \context_course::instance((int) $instance->courseid);
        $count = 0;
        foreach ($DB->get_fieldset_select('user_enrolments', 'userid', 'enrolid = :e', ['e' => $instance->id]) as $userid) {
            foreach (get_user_roles($context, (int) $userid, false) as $assignment) {
                if ((string) $DB->get_field('role', 'archetype', ['id' => $assignment->roleid]) !== 'student') {
                    $count++;
                    break;
                }
            }
        }
        return $count;
    }

    /**
     * Description of the change.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call context.
     * @return string|null
     */
    public function preview(array $args, call_context $call): ?string {
        global $DB;
        [$course, $instance, $plugin, $status] = self::plan($args, $call);
        $context = \context_course::instance($course->id);
        $shown = fn(int $value): string => $value === ENROL_INSTANCE_ENABLED ? 'on' : 'off';
        $text = "Switch the enrolment method '" . self::label($plugin->get_instance_name($instance)) . "' of the course '"
            . self::label(format_string($course->fullname, true, ['context' => $context])) . "' from "
            . $shown((int) $instance->status) . ' to ' . $shown($status) . '.';
        $count = $DB->count_records('user_enrolments', ['enrolid' => $instance->id]);
        if ($status === ENROL_INSTANCE_DISABLED) {
            return $text . " The {$count} person(s) enrolled through it will lose access to the course while it is off, "
                . self::non_student_enrolments($instance) . ' of them with a role other than student; their enrolments '
                . 'are kept.';
        }
        $text .= " The {$count} person(s) enrolled through it get their access back, as their own enrolment allows.";
        if ($instance->enrol === 'self') {
            $text .= trim((string) $instance->password) === ''
                ? ' Warning: this self enrolment has no enrolment key, so anyone who can see the course may enrol.'
                : ' Self enrolment needs its enrolment key.';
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
        // The plan refuses a method already in the requested state, so this always changes it.
        [$course, $instance, $plugin, $status] = self::plan($args, $call);
        require_capability('moodle/course:enrolconfig', \context_course::instance($course->id));
        $plugin->update_status($instance, $status);
        return new tool_result([
            'course_id' => (int) $course->id,
            'method_id' => (int) $instance->id,
            'method' => (string) $instance->enrol,
            'enabled' => $status === ENROL_INSTANCE_ENABLED,
            'changed' => true,
        ], 1, null, 'enrol', (int) $instance->id);
    }

    /**
     * Output fields.
     *
     * @param string $profile Profile.
     * @return array
     */
    public static function output_fields(string $profile): array {
        return ['course_id', 'method_id', 'method', 'enabled', 'changed'];
    }
}
