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

use local_pluginiaconnect\local\build\activity_service;
use local_pluginiaconnect\local\build\limits;
use local_pluginiaconnect\local\build\type_registry;
use local_pluginiaconnect\local\policy\profile;
use local_pluginiaconnect\local\tool\call_context;
use local_pluginiaconnect\local\tool\tool_definition;
use local_pluginiaconnect\local\tool\tool_exception;
use local_pluginiaconnect\local\tool\tool_requirement;
use local_pluginiaconnect\local\tool\tool_result;
use local_pluginiaconnect\local\tool\write_tool;

/**
 * Amendment 4, B10: changes one activity of a whitelisted type, created by the connector or not.
 *
 * Course-building connection (E4-5), scope build.write, teacher profile, two-step confirmation (E4-7). Only what is
 * sent changes: common fields, fields of the type, add-ons, and where the activity is (section and position). A thin
 * wrapper of activity_service. Needs moodle/course:manageactivities in the activity, and
 * moodle/course:activityvisibility to change its visibility. Changing the completion of an activity that students
 * already completed is refused, as are new options of a choice with answers.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class update_activity extends write_tool {
    /** @var string[] Arguments that are changes of the activity; the others name it or steer the call. */
    private const CHANGE_ARGS = ['name', 'intro', 'show_intro', 'visible', 'completion', 'availability', 'grade_category',
        'id_number', 'settings', 'addons', 'section_id', 'section_number', 'position'];

    /** @var string[] Arguments that move the activity. */
    private const MOVE_ARGS = ['section_id', 'section_number', 'position'];

    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'update_activity';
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
        $schema = activity_service::update_schema();
        $properties = [
            'course_module_id' => [
                'type' => 'integer', 'minimum' => 1,
                'description' => "Activity to change (cmid, as get_course_structure returns it).",
            ],
        ];
        foreach (self::CHANGE_ARGS as $name) {
            $properties[$name] = $schema['properties'][$name];
        }
        return new tool_definition(
            self::name(),
            'Update activity',
            "Changes one activity of a course whose type 'list_activity_types' returns, whether this connection created "
                . "it or not: common fields, fields of its type under 'settings', add-ons, or its section and position. "
                . 'Only the arguments sent change.'
                . self::two_step_text(false),
            $properties + self::control_properties(),
            ['course_module_id'],
            self::result_schema([
                'course_module_id' => ['type' => 'integer'],
                'type' => ['type' => 'string'],
                'name' => ['type' => 'string'],
                'section_number' => ['type' => 'integer'],
                'visible' => ['type' => 'boolean'],
                'url' => ['type' => 'string', 'format' => 'uri'],
            ]),
            false,
            true,
            true
        );
    }

    /**
     * Requirements (E4-7, E4-8, E4-9).
     *
     * @return tool_requirement
     */
    public static function requirement(): tool_requirement {
        return new tool_requirement(
            profile::TEACHER,
            'build.write',
            ['moodle/course:manageactivities'],
            true,
            tool_requirement::APPROVAL_CONFIRM
        );
    }

    /**
     * The activity.
     *
     * @param array $args Validated arguments.
     * @return \context
     */
    public function resolve_context(array $args): \context {
        $cm = get_coursemodule_from_id('', (int) $args['course_module_id']);
        if (!$cm || (int) $cm->course === SITEID) {
            throw new tool_exception('not_found', self::ITEM_NOT_FOUND);
        }
        return \context_module::instance($cm->id);
    }

    /**
     * Description of the change.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call context.
     * @return string|null
     */
    public function preview(array $args, call_context $call): ?string {
        [$course, $cm, $changes] = self::plan($args);
        $context = \context_course::instance($course->id);
        $lines = activity_service::describe(array_diff_key($changes, array_flip(self::MOVE_ARGS)) + ['type' => $cm->modname]);
        // The first line names the type and, when it changes, the new name: the activity is named by its current name.
        array_shift($lines);
        return "In the course '" . self::label(format_string($course->fullname, true, ['context' => $context]))
            . "', change the activity '" . self::label($cm->get_formatted_name()) . "' (" . self::type_title($cm->modname)
            . ', cmid ' . (int) $cm->id . '):' . "\n"
            . implode("\n", array_merge(self::head_changes($changes), $lines, self::move_line($course, $cm, $changes)));
    }

    /**
     * The line of a move, naming the target section as it is now (number, name and id).
     *
     * @param \stdClass $course Course record.
     * @param \cm_info $cm The activity.
     * @param array $changes Validated changes.
     * @return string[] One line, or none when the activity does not move.
     */
    private static function move_line(\stdClass $course, \cm_info $cm, array $changes): array {
        if (!array_intersect_key($changes, array_flip(self::MOVE_ARGS))) {
            return [];
        }
        $section = activity_service::placement_section($course, $cm->modname, $changes, (int) $cm->sectionnum, '');
        return ['  Move to section ' . (int) $section->section . " '" . self::label(get_section_name($course, $section))
            . "' (id " . (int) $section->id . ')' . (isset($changes['position']) ? ', position ' . (int) $changes['position']
            : ', at the end') . '.'];
    }

    /**
     * Applies the change.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call context.
     * @return tool_result
     */
    public function execute(array $args, call_context $call): tool_result {
        [$course, $cm, $changes] = self::plan($args);
        $cm = activity_service::update($course, $cm, $changes, []);
        $url = $cm->url ?? new \moodle_url('/course/view.php', ['id' => $course->id], 'section-' . (int) $cm->sectionnum);
        return new tool_result([
            'course_module_id' => (int) $cm->id,
            'type' => $cm->modname,
            'name' => self::label($cm->get_formatted_name()),
            'section_number' => (int) $cm->sectionnum,
            'visible' => (bool) $cm->visible,
            'url' => $url->out(false),
        ], 1, null, 'course_module', (int) $cm->id);
    }

    /**
     * Output fields.
     *
     * @param string $profile Profile.
     * @return array
     */
    public static function output_fields(string $profile): array {
        return ['course_module_id', 'type', 'name', 'section_number', 'visible', 'url'];
    }

    /**
     * Checks the arguments against the activity.
     *
     * @param array $args Validated arguments.
     * @return array [course, cm_info, changes]
     */
    private static function plan(array $args): array {
        if (limits::args_bytes(self::change_args($args)) > limits::MAX_ARGS_BYTES) {
            throw new tool_exception('validation_error', 'The arguments are larger than ' . limits::MAX_ARGS_BYTES
                . ' bytes.');
        }
        $record = get_coursemodule_from_id('', (int) $args['course_module_id']);
        if (!$record) {
            throw new tool_exception('not_found', self::ITEM_NOT_FOUND);
        }
        $course = self::course((int) $record->course);
        $cm = self::visible_activity($course, (int) $record->id, 'Activity');
        $changes = array_intersect_key($args, array_flip(self::CHANGE_ARGS));
        if (!$changes) {
            throw new tool_exception('validation_error', 'Nothing to change: send at least one of '
                . implode(', ', self::CHANGE_ARGS) . '.');
        }
        activity_service::validate($changes, $course, [], '', true, $cm);
        return [$course, $cm, $changes];
    }

    /**
     * Lines for the changes of the name and the visibility, which describe() puts in its first line.
     *
     * @param array $changes Changes.
     * @return string[]
     */
    private static function head_changes(array $changes): array {
        $lines = [];
        if (isset($changes['name'])) {
            $lines[] = "  New name: '" . self::label(clean_param((string) $changes['name'], PARAM_TEXT)) . "'.";
        }
        if (array_key_exists('visible', $changes)) {
            $lines[] = '  ' . ($changes['visible'] ? 'Visible to students.' : 'Hidden from students.');
        }
        return $lines;
    }

    /**
     * Title of a type.
     *
     * @param string $modname Module name.
     * @return string
     */
    private static function type_title(string $modname): string {
        $class = type_registry::get($modname);
        return $class !== null ? $class::title() : $modname;
    }
}
