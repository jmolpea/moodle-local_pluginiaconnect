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
use local_pluginiaconnect\local\tool\tool_exception;
use local_pluginiaconnect\local\tool\tool_requirement;
use local_pluginiaconnect\local\tool\tool_result;
use local_pluginiaconnect\local\tool\write_tool;

/**
 * Amendment 4, B8: changes one section of a course: name, summary, visibility, access restriction, or moves it.
 *
 * Course-building connection (E4-5), scope build.write, two-step confirmation (E4-7). Works on any section of the
 * course, created by the connector or not, including the general section (section 0), which can be renamed and given a
 * summary but not hidden, restricted nor moved. A section of a subsection activity is changed through the activity.
 * The logic lives in section_service. Needs moodle/course:update, plus moodle/course:sectionvisibility to hide or show
 * and moodle/course:movesections to move.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class update_section extends write_tool {
    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'update_section';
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
            'Update section',
            'Changes one section of a course, only in what is sent: its name, summary, whether students see it (hiding '
                . 'it hides its activities), its access restriction, or its position. It works on any section, including '
                . 'the general one (number 0), which can only be renamed or given a summary.'
                . self::two_step_text(false),
            [
                'course_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Course of the section.'],
                'section_id' => [
                    'type' => 'integer', 'minimum' => 1,
                    'description' => "Identifier of the section (not its number), as returned by 'get_course_structure' "
                        . "or 'create_section'.",
                ],
            ] + section_service::schema(true)['properties'] + self::control_properties(),
            ['course_id', 'section_id'],
            self::result_schema(create_section::result_properties()),
            false,
            true,
            true
        );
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
     * The section and the changes, checked.
     *
     * @param array $args Validated arguments.
     * @return array [course record, section_info, changes]
     */
    private static function plan(array $args): array {
        $course = self::course((int) $args['course_id']);
        $section = get_fast_modinfo($course)->get_section_info_by_id((int) $args['section_id']);
        if (!$section) {
            throw new tool_exception('not_found', self::ITEM_NOT_FOUND);
        }
        $changes = array_diff_key(self::change_args($args), ['course_id' => true, 'section_id' => true]);
        section_service::validate_update($course, $section, $changes, [], '');
        return [$course, $section, $changes];
    }

    /**
     * Description of the change.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call context.
     * @return string|null
     */
    public function preview(array $args, call_context $call): ?string {
        global $CFG;
        require_once($CFG->dirroot . '/course/lib.php');
        [$course, $section, $changes] = self::plan($args);
        $name = self::label(format_string($course->fullname, true, ['context' => \context_course::instance($course->id)]));
        $current = self::label(course_get_format($course)->get_section_name($section));
        return "Change the section '{$current}' (number {$section->section}) of the course '{$name}'. "
            . implode(' ', section_service::describe($changes));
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
        [$course, $section, $changes] = self::plan($args);
        $info = section_service::update($course, $section, $changes, []);
        return new tool_result(create_section::section_result($course, $info), 1, null, 'course_section', (int) $info->id);
    }

    /**
     * Output fields.
     *
     * @param string $profile Profile.
     * @return array
     */
    public static function output_fields(string $profile): array {
        return array_keys(create_section::result_properties());
    }
}
