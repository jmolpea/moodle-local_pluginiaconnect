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
use local_pluginiaconnect\local\tool\tool_requirement;
use local_pluginiaconnect\local\tool\tool_result;
use local_pluginiaconnect\local\tool\write_tool;

/**
 * Amendment 4, B12: adds an enrolment method to a course.
 *
 * Course-building connection (E4-5), scope build.write, teacher profile, always with approval on the site (E4-7). Only
 * self enrolment, cohort sync, guest access and Pluginia's course invitation (when installed and enabled), always
 * giving a role of the student archetype. Needs moodle/course:enrolconfig and enrol/NAME:config in the course and the
 * plugin's own can_add_instance(). The method is created switched on and recorded as built by the connector (E4-11), so
 * delete_built_item can remove it while nobody is enrolled through it. The summary warns of self enrolment without a
 * key in a visible course and of guest access without a password; the key and the password are never shown back.
 * The logic is in enrolment_service, shared with apply_course_plan.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class add_enrolment_method extends write_tool {
    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'add_enrolment_method';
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
        $schema = enrolment_service::schema();
        return new tool_definition(
            self::name(),
            'Add enrolment method',
            'Requests adding one enrolment method to a course: self enrolment (optional enrolment key, dates, maximum, '
                . 'welcome message), cohort sync (a cohort, optional group), guest access (optional password) or '
                . "Pluginia course invitation where it is installed; 'list_activity_types' lists those available. The "
                . 'method always gives a student role and is switched on once added; enrolment keys and passwords are '
                . 'never shown back. To change a method use update_enrolment_method.'
                . self::approval_text(),
            [
                'course_id' => [
                    'type' => 'integer', 'minimum' => 1,
                    'description' => "Course, as returned by 'search_courses' or 'get_course_structure'.",
                ],
                'type' => $schema['properties']['type'],
                'settings' => $schema['properties']['settings'],
            ] + self::control_properties(false),
            ['course_id', 'type'],
            self::result_schema([
                'course_id' => ['type' => 'integer'],
                'method_id' => ['type' => 'integer'],
                'method' => ['type' => 'string'],
                'name' => ['type' => 'string'],
                'enabled' => ['type' => 'boolean'],
                'has_key' => ['type' => 'boolean'],
                'url' => ['type' => 'string', 'format' => 'uri'],
            ]),
            false,
            true,
            false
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
     * The method as the service takes it.
     *
     * @param array $args Validated arguments.
     * @return array
     */
    private static function method(array $args): array {
        return ['type' => (string) $args['type'], 'settings' => $args['settings'] ?? []];
    }

    /**
     * Description of the change.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call context.
     * @return string|null
     */
    public function preview(array $args, call_context $call): ?string {
        $course = self::course((int) $args['course_id']);
        $method = self::method($args);
        enrolment_service::validate($method, $course, '');
        return implode("\n", enrolment_service::describe($method, $course, false));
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
        $course = self::course((int) $args['course_id']);
        $id = enrolment_service::add($course, self::method($args), (int) $call->user->id, $call->actionid, self::name());
        $instance = $DB->get_record('enrol', ['id' => $id], '*', MUST_EXIST);
        $plugin = enrol_get_plugin((string) $instance->enrol);
        return new tool_result([
            'course_id' => (int) $course->id,
            'method_id' => $id,
            'method' => (string) $instance->enrol,
            'name' => self::label($plugin ? $plugin->get_instance_name($instance) : (string) $instance->enrol),
            'enabled' => (int) $instance->status === ENROL_INSTANCE_ENABLED,
            'has_key' => in_array($instance->enrol, ['self', 'guest'], true) && (string) $instance->password !== '',
            'url' => (new \moodle_url('/enrol/instances.php', ['id' => $course->id]))->out(false),
        ], 1, null, 'enrol', $id);
    }

    /**
     * Output fields.
     *
     * @param string $profile Profile.
     * @return array
     */
    public static function output_fields(string $profile): array {
        return ['course_id', 'method_id', 'method', 'name', 'enabled', 'has_key', 'url'];
    }
}
