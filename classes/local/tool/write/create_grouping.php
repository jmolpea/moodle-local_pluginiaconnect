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
 * Amendment 3, C.5: creates one empty grouping in a course.
 *
 * Extended connection (D31), scope groups.write. Always with approval on the site. Needs moodle/course:managegroups in
 * the course, checked when it is requested and again when it is applied. Name and description in plain text.
 * Additive: it never changes nor deletes an existing grouping.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class create_grouping extends write_tool {
    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'create_grouping';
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
            'Create grouping',
            'Requests the creation of one empty grouping in a course, with a name and an optional description. '
                . "Groups are added to it with 'assign_group_to_grouping'. It never changes an existing grouping."
                . self::approval_text(),
            [
                'course_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Course of the grouping.'],
                'name' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 254, 'description' => 'Name of the grouping.'],
                'description' => ['type' => 'string', 'maxLength' => 2000, 'description' => 'Optional, plain text.'],
            ] + self::control_properties(false),
            ['course_id', 'name'],
            self::result_schema([
                'grouping_id' => ['type' => 'integer'],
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
     * Name and description as they will be stored, refused when the name is taken.
     *
     * @param array $args Validated arguments.
     * @param \stdClass $course Course.
     * @return array [name, description]
     */
    private static function texts(array $args, \stdClass $course): array {
        $name = trim(clean_param(self::caller_text((string) $args['name'], 254), PARAM_TEXT));
        if ($name === '') {
            throw new tool_exception('validation_error', "'name' cannot be empty.");
        }
        if (groups_get_grouping_by_name($course->id, $name)) {
            throw new tool_exception('conflict', 'A grouping with this name already exists in the course.');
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
        $course = self::course((int) $args['course_id']);
        [$name, $description] = self::texts($args, $course);
        return "Create the empty grouping '" . self::label($name) . "' in the course '"
            . self::label(format_string($course->fullname, true, ['context' => \context_course::instance($course->id)]))
            . "'. " . ($description === '' ? 'No description.' : "Description: '" . self::label($description) . "'.");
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
        $course = self::course((int) $args['course_id']);
        require_capability('moodle/course:managegroups', \context_course::instance($course->id));
        [$name, $description] = self::texts($args, $course);
        $id = groups_create_grouping((object) [
            'courseid' => $course->id,
            'name' => $name,
            'description' => s($description),
            'descriptionformat' => FORMAT_HTML,
        ]);
        return new tool_result([
            'grouping_id' => (int) $id,
            'name' => $name,
            'url' => (new \moodle_url('/group/groupings.php', ['id' => $course->id]))->out(false),
        ], 1, null, 'grouping', (int) $id);
    }

    /**
     * Output fields.
     *
     * @param string $profile Profile.
     * @return array
     */
    public static function output_fields(string $profile): array {
        return ['grouping_id', 'name', 'url'];
    }
}
