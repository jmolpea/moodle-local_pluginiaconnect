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
 * Amendment 3, C.5: creates one empty group in a course.
 *
 * Extended connection (D31), scope groups.write. Always with approval on the site. Needs moodle/course:managegroups in
 * the course, checked when it is requested and again when it is applied. Name, description in plain text and
 * visibility; never an enrolment key, a picture nor a group conversation or communication room. Additive: it never
 * changes nor deletes an existing group.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class create_group extends write_tool {
    /** @var int[] Visibility name => value of the core (GROUPS_VISIBILITY_*). */
    private const VISIBILITY = ['all' => 0, 'members' => 1, 'own' => 2, 'none' => 3];

    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'create_group';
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
            'Create group',
            'Requests the creation of one empty group in a course, with a name, an optional description and who can '
                . 'see it. It never sets an enrolment key nor changes an existing group.'
                . self::approval_text(),
            [
                'course_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Course of the group.'],
                'name' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 254, 'description' => 'Name of the group.'],
                'description' => ['type' => 'string', 'maxLength' => 2000, 'description' => 'Optional, plain text.'],
                'visibility' => [
                    'type' => 'string', 'enum' => array_keys(self::VISIBILITY),
                    'description' => "Optional, who can see the group and its members; 'all' by default.",
                ],
            ] + self::control_properties(false),
            ['course_id', 'name'],
            self::result_schema([
                'group_id' => ['type' => 'integer'],
                'name' => ['type' => 'string'],
                'url' => ['type' => 'string', 'format' => 'uri'],
            ]),
            false,
            true,
            false
        );
    }

    /**
     * Requirements.
     *
     * @return tool_requirement
     */
    public static function requirement(): tool_requirement {
        return new tool_requirement(
            profile::TEACHER,
            'groups.write',
            ['moodle/course:managegroups'],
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
     * Name and description as they will be stored.
     *
     * @param array $args Validated arguments.
     * @return array [name, description]
     */
    private static function texts(array $args): array {
        $name = trim(clean_param(self::caller_text((string) $args['name'], 254), PARAM_TEXT));
        if ($name === '') {
            throw new tool_exception('validation_error', "'name' cannot be empty.");
        }
        return [$name, trim(clean_param(self::caller_text((string) ($args['description'] ?? ''), 2000), PARAM_TEXT))];
    }

    /**
     * Description of the change.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call context.
     * @return string|null
     */
    public function preview(array $args, call_context $call): ?string {
        [$name, $description] = self::texts($args);
        $course = self::course((int) $args['course_id']);
        $context = \context_course::instance($course->id);
        $exists = groups_get_group_by_name($course->id, $name);
        if ($exists) {
            throw new tool_exception('conflict', 'A group with this name already exists in the course.');
        }
        return "Create the empty group '" . self::label($name) . "' in the course '"
            . self::label(format_string($course->fullname, true, ['context' => $context])) . "', visible to: "
            . ($args['visibility'] ?? 'all') . '. '
            . ($description === '' ? 'No description.' : "Description: '" . self::label($description) . "'.");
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
        require_once($CFG->dirroot . '/group/lib.php');
        [$name, $description] = self::texts($args);
        $course = self::course((int) $args['course_id']);
        $context = \context_course::instance($course->id);
        require_capability('moodle/course:managegroups', $context);
        if (groups_get_group_by_name($course->id, $name)) {
            throw new tool_exception('conflict', 'A group with this name already exists in the course.');
        }
        $id = groups_create_group((object) [
            'courseid' => $course->id,
            'name' => $name,
            'description' => s($description),
            'descriptionformat' => FORMAT_HTML,
            'visibility' => self::VISIBILITY[$args['visibility'] ?? 'all'],
            'participation' => 1,
            'enrolmentkey' => '',
            'enablemessaging' => 0,
        ]);
        return new tool_result([
            'group_id' => (int) $id,
            'name' => $name,
            'url' => (new \moodle_url('/group/index.php', ['id' => $course->id, 'group' => $id]))->out(false),
        ], 1, null, 'group', (int) $id);
    }

    /**
     * Output fields.
     *
     * @param string $profile Profile.
     * @return array
     */
    public static function output_fields(string $profile): array {
        return ['group_id', 'name', 'url'];
    }
}
