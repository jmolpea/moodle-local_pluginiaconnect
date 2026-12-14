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

use local_pluginiaconnect\local\build\course_service;
use local_pluginiaconnect\local\build\dates;
use local_pluginiaconnect\local\policy\profile;
use local_pluginiaconnect\local\tool\call_context;
use local_pluginiaconnect\local\tool\tool_definition;
use local_pluginiaconnect\local\tool\tool_exception;
use local_pluginiaconnect\local\tool\tool_requirement;
use local_pluginiaconnect\local\tool\tool_result;
use local_pluginiaconnect\local\tool\write_tool;

/**
 * Amendment 4, B6: changes the settings of a course (summary, format, dates, completion, grades and reports shown to
 * students, forced language, visibility).
 *
 * Course-building connection (E4-5), scope build.write, two-step confirmation (E4-7). The logic lives in
 * course_service, shared with apply_course_plan. Needs moodle/course:update, and moodle/course:visibility or
 * moodle/course:setforcedlanguage for those two settings; making the course visible is always warned in the summary.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class update_course_settings extends write_tool {
    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'update_course_settings';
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
            'Update course settings',
            'Changes settings of one course: summary, format (topics or weeks), start and end dates, completion '
                . 'tracking, whether students see their grades and activity reports, forced language and visibility. '
                . 'Only the settings sent change, and the summary warns when the course would become visible to '
                . 'enrolled students.'
                . self::two_step_text(false),
            [
                'course_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Course to change.'],
            ] + course_service::settings_schema()['properties'] + self::control_properties(),
            ['course_id'],
            self::result_schema([
                'course_id' => ['type' => 'integer'],
                'full_name' => ['type' => 'string'],
                'format' => ['type' => 'string'],
                'visible' => ['type' => 'boolean'],
                'start_date' => ['type' => ['string', 'null'], 'format' => 'date-time'],
                'end_date' => ['type' => ['string', 'null'], 'format' => 'date-time'],
                'url' => ['type' => 'string', 'format' => 'uri'],
            ]),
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
     * The settings sent, checked.
     *
     * @param array $args Validated arguments.
     * @return array [course record, settings]
     */
    private static function plan(array $args): array {
        $course = self::course((int) $args['course_id']);
        $settings = array_diff_key(self::change_args($args), ['course_id' => true]);
        if (!$settings) {
            throw new tool_exception(
                'validation_error',
                'Nothing to change: send at least one of ' . implode(', ', course_service::SETTINGS) . '.'
            );
        }
        course_service::validate_settings($settings, $course, '');
        return [$course, $settings];
    }

    /**
     * Description of the change.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call context.
     * @return string|null
     */
    public function preview(array $args, call_context $call): ?string {
        [$course, $settings] = self::plan($args);
        $name = self::label(format_string($course->fullname, true, ['context' => \context_course::instance($course->id)]));
        return "Change the settings of the course '{$name}'. "
            . implode(' ', course_service::describe_settings($settings, $course));
    }

    /**
     * Applies the change.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call context.
     * @return tool_result
     */
    public function execute(array $args, call_context $call): tool_result {
        [$course, $settings] = self::plan($args);
        course_service::update_settings($course, $settings);
        $context = \context_course::instance($course->id);
        return new tool_result([
            'course_id' => (int) $course->id,
            'full_name' => self::label(format_string($course->fullname, true, ['context' => $context])),
            'format' => (string) $course->format,
            'visible' => !empty($course->visible),
            'start_date' => dates::iso((int) $course->startdate),
            'end_date' => dates::iso((int) $course->enddate),
            'url' => (new \moodle_url('/course/view.php', ['id' => $course->id]))->out(false),
        ], 1, null, 'course', (int) $course->id);
    }

    /**
     * Output fields.
     *
     * @param string $profile Profile.
     * @return array
     */
    public static function output_fields(string $profile): array {
        return ['course_id', 'full_name', 'format', 'visible', 'start_date', 'end_date', 'url'];
    }
}
