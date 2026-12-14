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

use local_pluginiaconnect\local\build\deletion;
use local_pluginiaconnect\local\build\provenance;
use local_pluginiaconnect\local\policy\profile;
use local_pluginiaconnect\local\tool\call_context;
use local_pluginiaconnect\local\tool\tool_definition;
use local_pluginiaconnect\local\tool\tool_requirement;
use local_pluginiaconnect\local\tool\tool_result;
use local_pluginiaconnect\local\tool\write_tool;

/**
 * Amendment 4, B14: deletes a section, an activity or an enrolment method that the connector itself created (E4-2).
 *
 * Course-building connection (E4-5), scope build.write, teacher profile, always with approval on the site (E4-7). The
 * only tool of the connector that removes anything, and only what the provenance table records as built by the
 * connector (E4-11): never a course, a user or a grade, never something with data of users. All the rules and the
 * deletion itself live in local\build\deletion; this class only describes the request and hands it over. The
 * capabilities are checked there, per kind of item, as on the pages of the site.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class delete_built_item extends write_tool {
    /** @var string[] Object type of the audit trail for each kind of item. */
    private const AUDIT_TYPES = [
        provenance::SECTION => 'course_section',
        provenance::ACTIVITY => 'course_module',
        provenance::ENROL => 'enrol',
    ];

    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'delete_built_item';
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
            'Delete built item',
            'Requests deleting one section, activity or enrolment method that this connection created in a course, '
                . 'never anything else such as courses, users or grades. It is refused for an activity holding data of '
                . 'students (submissions, attempts, posts, answers, grades or completion), for a section with such an '
                . 'activity or with anything this connection did not create, for the general section and for an '
                . 'enrolment method with people enrolled. Deleted activities go to the recycle bin of the course when the '
                . 'site has it on.'
                . self::approval_text(),
            [
                'item_type' => [
                    'type' => 'string', 'enum' => deletion::TYPES,
                    'description' => "What to delete: 'section', 'activity' or 'enrol' (an enrolment method).",
                ],
                'item_id' => [
                    'type' => 'integer', 'minimum' => 1,
                    'description' => "Its identifier, as get_course_structure returns it: the section id (not its number), "
                        . 'the cmid of the activity or the id of the enrolment method.',
                ],
            ] + self::control_properties(false),
            ['item_type', 'item_id'],
            self::result_schema(self::result_properties()),
            false,
            true,
            false
        );
    }

    /**
     * Properties of the result.
     *
     * @return array
     */
    private static function result_properties(): array {
        return [
            'item_type' => ['type' => 'string'],
            'item_id' => ['type' => 'integer'],
            'course_id' => ['type' => 'integer'],
            'name' => ['type' => 'string'],
            'activities_deleted' => ['type' => 'integer'],
            'recycle_bin' => ['type' => 'boolean'],
            'course_url' => ['type' => 'string', 'format' => 'uri'],
        ];
    }

    /**
     * Requirements: teacher profile, build.write, approval on the site (E4-2, E4-7, E4-8). The capabilities depend on the
     * kind of item and are checked by local\build\deletion.
     *
     * @return tool_requirement
     */
    public static function requirement(): tool_requirement {
        return new tool_requirement(
            profile::TEACHER,
            'build.write',
            [],
            true,
            tool_requirement::APPROVAL_APPROVAL
        );
    }

    /**
     * The activity for an activity; the course for a section or an enrolment method.
     *
     * @param array $args Validated arguments.
     * @return \context
     */
    public function resolve_context(array $args): \context {
        return deletion::context_for((string) $args['item_type'], (int) $args['item_id']);
    }

    /**
     * Exactly what will be deleted, with the DELETE warning.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call context.
     * @return string|null
     */
    public function preview(array $args, call_context $call): ?string {
        $plan = deletion::plan((string) $args['item_type'], (int) $args['item_id']);
        return implode("\n", deletion::describe($plan));
    }

    /**
     * Checks everything again and deletes.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call context.
     * @return tool_result
     */
    public function execute(array $args, call_context $call): tool_result {
        $type = (string) $args['item_type'];
        $plan = deletion::plan($type, (int) $args['item_id']);
        $outcome = deletion::apply($plan);
        return new tool_result([
            'item_type' => $outcome['type'],
            'item_id' => $outcome['id'],
            'course_id' => $outcome['course_id'],
            'name' => $outcome['name'],
            'activities_deleted' => $outcome['activities_deleted'],
            'recycle_bin' => $outcome['recycle_bin'],
            'course_url' => (new \moodle_url('/course/view.php', ['id' => $outcome['course_id']]))->out(false),
        ], 1 + $outcome['activities_deleted'], null, self::AUDIT_TYPES[$type] ?? null, $outcome['id']);
    }

    /**
     * Output fields.
     *
     * @param string $profile Profile.
     * @return array
     */
    public static function output_fields(string $profile): array {
        return array_keys(self::result_properties());
    }
}
