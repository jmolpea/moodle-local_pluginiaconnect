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

use local_pluginiaconnect\local\build\section_service;
use local_pluginiaconnect\local\policy\profile;
use local_pluginiaconnect\local\tool\call_context;
use local_pluginiaconnect\local\tool\tool_definition;
use local_pluginiaconnect\local\tool\tool_requirement;
use local_pluginiaconnect\local\tool\tool_result;
use local_pluginiaconnect\local\tool\write_tool;

/**
 * Amendment 4, B7: adds one section to a course, with a name, a summary, its visibility, an access restriction and,
 * optionally, its position.
 *
 * Course-building connection (E4-5), scope build.write, two-step confirmation (E4-7). The logic lives in
 * section_service, shared with apply_course_plan. Needs moodle/course:update, and moodle/course:sectionvisibility to
 * create it hidden. The section is recorded as created by the connector (E4-11).
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class create_section extends write_tool {
    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'create_section';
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
            'Create section',
            'Adds one section to a course: name, summary, whether students see it, an optional access restriction '
                . '(dates, completion of other activities, a minimum grade, groups) and an optional position; at the '
                . 'end by default. Activities are added afterwards with their own tool.'
                . self::two_step_text(true),
            [
                'course_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Course to add the section to.'],
            ] + section_service::schema(false)['properties'] + self::control_properties(),
            ['course_id'],
            self::result_schema(self::result_properties()),
            false,
            true,
            false
        );
    }

    /**
     * Properties of the result, shared with update_section.
     *
     * @return array
     */
    public static function result_properties(): array {
        return [
            'course_id' => ['type' => 'integer'],
            'section_id' => ['type' => 'integer'],
            'section_number' => ['type' => 'integer'],
            'section_name' => ['type' => 'string'],
            'visible' => ['type' => 'boolean'],
            'restricted' => ['type' => 'boolean'],
            'url' => ['type' => 'string', 'format' => 'uri'],
        ];
    }

    /**
     * Result of a created or changed section.
     *
     * @param \stdClass $course Course record.
     * @param \section_info $section Section.
     * @return array
     */
    public static function section_result(\stdClass $course, \section_info $section): array {
        return [
            'course_id' => (int) $course->id,
            'section_id' => (int) $section->id,
            'section_number' => (int) $section->section,
            'section_name' => self::label(course_get_format($course)->get_section_name($section)),
            'visible' => (bool) $section->visible,
            'restricted' => !empty($section->availability),
            'url' => (new \moodle_url('/course/section.php', ['id' => $section->id]))->out(false),
        ];
    }

    /**
     * Requirements (E4-8, E4-9).
     *
     * @return tool_requirement
     */
    public static function requirement(): tool_requirement {
        return new tool_requirement(
            profile::TEACHER,
            'build.write',
            ['moodle/course:update'],
            true,
            tool_requirement::APPROVAL_CONFIRM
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
     * The section sent, checked.
     *
     * @param array $args Validated arguments.
     * @return array [course record, section fields]
     */
    private static function plan(array $args): array {
        $course = self::course((int) $args['course_id']);
        $section = array_diff_key(self::change_args($args), ['course_id' => true]);
        section_service::validate($section, $course, [], '');
        return [$course, $section];
    }

    /**
     * Description of the change.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call context.
     * @return string|null
     */
    public function preview(array $args, call_context $call): ?string {
        [$course, $section] = self::plan($args);
        $name = self::label(format_string($course->fullname, true, ['context' => \context_course::instance($course->id)]));
        $where = isset($section['position']) ? 'at position ' . (int) $section['position'] : 'at the end';
        return "Add a section {$where} of the course '{$name}'. "
            . implode(' ', section_service::describe(array_diff_key($section, ['position' => true])));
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
        require_once($CFG->dirroot . '/course/lib.php');
        [$course, $section] = self::plan($args);
        $info = section_service::create($course, $section, [], (int) $call->user->id, $call->actionid, self::name());
        return new tool_result(self::section_result($course, $info), 1, null, 'course_section', (int) $info->id);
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
