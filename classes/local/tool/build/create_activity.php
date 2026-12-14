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
use local_pluginiaconnect\local\build\provenance;
use local_pluginiaconnect\local\policy\profile;
use local_pluginiaconnect\local\tool\call_context;
use local_pluginiaconnect\local\tool\tool_definition;
use local_pluginiaconnect\local\tool\tool_exception;
use local_pluginiaconnect\local\tool\tool_requirement;
use local_pluginiaconnect\local\tool\tool_result;
use local_pluginiaconnect\local\tool\write_tool;

/**
 * Amendment 4, B9: creates one activity of a whitelisted type in a section of a course.
 *
 * Course-building connection (E4-5), scope build.write, teacher profile, two-step confirmation (E4-7). A thin wrapper of
 * activity_service, which apply_course_plan shares: the preview validates and describes the activity, the execution
 * validates again, creates it (with its add-ons, the questions of a quiz and the activities of a subsection) and records
 * the provenance of everything it created. Needs moodle/course:manageactivities and mod/TYPE:addinstance in the course.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class create_activity extends write_tool {
    /** @var string[] Arguments that make the activity (spec 3.1); the others place it or steer the call. */
    private const ACTIVITY_ARGS = ['type', 'name', 'intro', 'show_intro', 'visible', 'completion', 'availability',
        'grade_category', 'id_number', 'settings', 'addons', 'questions', 'activities'];

    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'create_activity';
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
        $activity = activity_service::common_schema();
        $properties = [
            'course_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Course of the activity.'],
        ] + activity_service::move_properties();
        $properties['section_id']['description'] = 'Id of the section to create the activity in, as get_course_structure '
            . 'and create_section return it. Preferred to section_number: it does not change when sections are added or '
            . 'moved. One of the two is required.';
        $properties['section_number']['description'] = 'Number of the section to create the activity in (0 is the '
            . 'general section; the section of a subsection has its own number), when section_id is not sent.';
        foreach (self::ACTIVITY_ARGS as $name) {
            $properties[$name] = $activity['properties'][$name];
        }
        return new tool_definition(
            self::name(),
            'Create activity',
            "Creates one activity or resource of a type returned by 'list_activity_types' in a section of a course, with "
                . "the common fields, the fields of its type under 'settings' and optional add-ons; a quiz may bring its "
                . 'questions and a subsection the activities inside it.'
                . self::two_step_text(true),
            $properties + self::control_properties(),
            ['course_id', 'type'],
            self::result_schema([
                'course_module_id' => ['type' => 'integer'],
                'type' => ['type' => 'string'],
                'name' => ['type' => 'string'],
                'section_number' => ['type' => 'integer'],
                'visible' => ['type' => 'boolean'],
                'url' => ['type' => 'string', 'format' => 'uri'],
                'created_course_module_ids' => ['type' => 'array', 'items' => ['type' => 'integer']],
            ]),
            false,
            true,
            false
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
     * The course.
     *
     * @param array $args Validated arguments.
     * @return \context
     */
    public function resolve_context(array $args): \context {
        return \context_course::instance((int) self::course((int) $args['course_id'])->id);
    }

    /**
     * Description of the change.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call context.
     * @return string|null
     */
    public function preview(array $args, call_context $call): ?string {
        [$course, $activity, $section] = self::plan($args);
        $context = \context_course::instance($course->id);
        $lines = activity_service::describe($activity);
        $where = "In the course '" . self::label(format_string($course->fullname, true, ['context' => $context]))
            . "', section " . (int) $section->section . " '"
            . self::label(get_section_name($course, $section)) . "' (id " . (int) $section->id . ')'
            . (isset($args['position']) ? ', at position ' . (int) $args['position'] : ', at the end') . ', create:';
        return $where . "\n" . implode("\n", $lines);
    }

    /**
     * Applies the change.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call context.
     * @return tool_result
     */
    public function execute(array $args, call_context $call): tool_result {
        [$course, $activity, $section] = self::plan($args);
        $cm = activity_service::create(
            $course,
            (int) $section->section,
            $activity,
            [],
            (int) $call->user->id,
            $call->actionid,
            self::name()
        );
        if (isset($args['position'])) {
            activity_service::move($course, $cm, (int) $section->section, (int) $args['position'], '');
        }
        $cm = get_fast_modinfo($course->id)->get_cm($cm->id);
        $created = [(int) $cm->id];
        $own = activity_service::subsection_section($cm);
        if ($own !== null) {
            foreach (get_fast_modinfo($course->id)->sections[$own->section] ?? [] as $cmid) {
                if (provenance::is_built(provenance::ACTIVITY, (int) $cmid)) {
                    $created[] = (int) $cmid;
                }
            }
        }
        $url = $cm->url ?? new \moodle_url('/course/view.php', ['id' => $course->id], 'section-' . (int) $cm->sectionnum);
        return new tool_result([
            'course_module_id' => (int) $cm->id,
            'type' => $cm->modname,
            'name' => self::label($cm->get_formatted_name()),
            'section_number' => (int) $cm->sectionnum,
            'visible' => (bool) $cm->visible,
            'url' => $url->out(false),
            'created_course_module_ids' => $created,
        ], count($created), null, 'course_module', (int) $cm->id);
    }

    /**
     * Output fields.
     *
     * @param string $profile Profile.
     * @return array
     */
    public static function output_fields(string $profile): array {
        return ['course_module_id', 'type', 'name', 'section_number', 'visible', 'url', 'created_course_module_ids'];
    }

    /**
     * Checks the arguments against the course: the activity and the section it goes in.
     *
     * @param array $args Validated arguments.
     * @return array [course, activity, section_info]
     */
    private static function plan(array $args): array {
        if (limits::args_bytes(self::change_args($args)) > limits::MAX_ARGS_BYTES) {
            throw new tool_exception('validation_error', 'The arguments are larger than ' . limits::MAX_ARGS_BYTES
                . ' bytes.');
        }
        $course = self::course((int) $args['course_id']);
        $activity = array_intersect_key($args, array_flip(self::ACTIVITY_ARGS));
        $knownrefs = activity_service::refs_of($activity, '');
        activity_service::validate($activity, $course, $knownrefs, '');
        // By id when sent: a section inserted between the preview and the execution cannot move the activity elsewhere.
        $section = activity_service::placement_section($course, (string) $args['type'], $args, null, '');
        return [$course, $activity, $section];
    }
}
