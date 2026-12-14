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

use local_pluginiaconnect\local\build\enrolment_service;
use local_pluginiaconnect\local\policy\profile;
use local_pluginiaconnect\local\tool\call_context;
use local_pluginiaconnect\local\tool\tool_definition;
use local_pluginiaconnect\local\tool\tool_exception;
use local_pluginiaconnect\local\tool\tool_requirement;
use local_pluginiaconnect\local\tool\tool_result;
use local_pluginiaconnect\local\tool\write_tool;

/**
 * Amendment 4, B13: changes the settings of an enrolment method of a course.
 *
 * Course-building connection (E4-5), scope build.write, teacher profile, always with approval on the site (E4-7). Any
 * self enrolment, cohort sync, guest access or course invitation method of the course, whoever created it, as long as
 * it gives a role of the student archetype; never any other method. Needs enrol/NAME:config in the course. Only the
 * settings sent change; switching the method on or off remains set_enrolment_method_status, and the cohort of a cohort
 * sync cannot be changed. A change that changes nothing is refused. The summary warns of self enrolment without a key
 * in a visible course and of guest access without a password; the key and the password are never shown back.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class update_enrolment_method extends write_tool {
    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'update_enrolment_method';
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
        return new tool_definition(
            self::name(),
            'Update enrolment method',
            'Requests changing the settings of one self enrolment, cohort sync, guest access or course invitation '
                . "method of a course; only the settings sent change, and they are those of 'add_enrolment_method'. "
                . 'It never switches the method on or off, never changes the cohort of a cohort sync and never changes '
                . 'a method that gives a role other than student. Enrolment keys and passwords are never shown back.'
                . self::approval_text(),
            [
                'course_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Course.'],
                'method_id' => [
                    'type' => 'integer', 'minimum' => 1,
                    'description' => "Enrolment method, as returned by 'get_course_structure'.",
                ],
                'settings' => enrolment_service::settings_schema(),
            ] + self::control_properties(false),
            ['course_id', 'method_id', 'settings'],
            self::result_schema([
                'course_id' => ['type' => 'integer'],
                'method_id' => ['type' => 'integer'],
                'method' => ['type' => 'string'],
                'name' => ['type' => 'string'],
                'enabled' => ['type' => 'boolean'],
                'has_key' => ['type' => 'boolean'],
                'changed' => ['type' => 'boolean'],
                'url' => ['type' => 'string', 'format' => 'uri'],
            ]),
            false,
            true,
            true
        );
    }

    /**
     * Requirements: teacher profile, build.write, approval on the site (E4-7, E4-8).
     *
     * @return tool_requirement
     */
    public static function requirement(): tool_requirement {
        return new tool_requirement(
            profile::TEACHER,
            'build.write',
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
     * @return array [course, instance, settings]
     */
    private static function plan(array $args): array {
        global $DB;
        $course = self::course((int) $args['course_id']);
        $instance = $DB->get_record('enrol', ['id' => (int) $args['method_id'], 'courseid' => $course->id]);
        if (!$instance) {
            throw new tool_exception('not_found', self::ITEM_NOT_FOUND);
        }
        if (!in_array((string) $instance->enrol, enrolment_service::TYPES, true)) {
            throw new tool_exception('permission_denied', 'Only self enrolment, cohort sync, guest access and course '
                . 'invitation methods can be changed here.');
        }
        $settings = $args['settings'] ?? [];
        if (!is_array($settings) || $settings === []) {
            throw new tool_exception('validation_error', 'settings: send at least one setting to change.');
        }
        $method = ['type' => (string) $instance->enrol, 'settings' => $settings];
        enrolment_service::validate($method, $course, '', $instance);
        // A change that changes nothing is not proposed (review 3).
        if (!enrolment_service::is_change($course, $instance, $settings)) {
            throw new tool_exception('conflict', 'This enrolment method already has these settings: nothing to change.');
        }
        return [$course, $instance, $settings];
    }

    /**
     * Description of the change.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call context.
     * @return string|null
     */
    public function preview(array $args, call_context $call): ?string {
        [$course, $instance, $settings] = self::plan($args);
        $method = ['type' => (string) $instance->enrol, 'settings' => $settings];
        return implode("\n", enrolment_service::describe($method, $course, false, $instance));
    }

    /**
     * Applies the change.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call context.
     * @return tool_result
     */
    public function execute(array $args, call_context $call): tool_result {
        global $DB;
        [$course, $instance, $settings] = self::plan($args);
        enrolment_service::update($course, $instance, $settings);
        $instance = $DB->get_record('enrol', ['id' => $instance->id], '*', MUST_EXIST);
        $plugin = enrol_get_plugin((string) $instance->enrol);
        return new tool_result([
            'course_id' => (int) $course->id,
            'method_id' => (int) $instance->id,
            'method' => (string) $instance->enrol,
            'name' => self::label($plugin ? $plugin->get_instance_name($instance) : (string) $instance->enrol),
            'enabled' => (int) $instance->status === ENROL_INSTANCE_ENABLED,
            'has_key' => in_array($instance->enrol, ['self', 'guest'], true) && (string) $instance->password !== '',
            'changed' => true,
            'url' => (new \moodle_url('/enrol/instances.php', ['id' => $course->id]))->out(false),
        ], 1, null, 'enrol', (int) $instance->id);
    }

    /**
     * Output fields.
     *
     * @param string $profile Profile.
     * @return array
     */
    public static function output_fields(string $profile): array {
        return ['course_id', 'method_id', 'method', 'name', 'enabled', 'has_key', 'changed', 'url'];
    }
}
