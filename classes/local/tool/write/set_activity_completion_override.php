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
use local_pluginiaconnect\local\tool\learner_target;
use local_pluginiaconnect\local\tool\tool_definition;
use local_pluginiaconnect\local\tool\tool_exception;
use local_pluginiaconnect\local\tool\tool_requirement;
use local_pluginiaconnect\local\tool\tool_result;
use local_pluginiaconnect\local\tool\write_tool;

/**
 * Amendment 3, C.5: overrides the completion of one activity for one student: completed or not completed.
 *
 * Extended connection (D31), scope completion.write. Always with approval on the site. Needs
 * moodle/course:overridecompletion in the course, checked when it is requested and again when it is applied, and
 * completion tracking switched on in the activity. Uses completion_info::update_state() with the override flag, as
 * the report of activity completion does. The person must be a student of the course that the caller sees, whose
 * completion is tracked. A request that would change nothing is refused, and so is "completed" for an activity
 * completed with a failing grade, which the core keeps as it is.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class set_activity_completion_override extends write_tool {
    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'set_activity_completion_override';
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
            'Set activity completion override',
            'Requests marking one activity as completed or not completed for one student, overriding what the site '
                . 'computed. Only for activities with completion tracking and students whose completion is tracked. '
                . 'A request for the state the activity already has is refused, and so is completed for an activity '
                . 'completed with a failing grade, which the site keeps as it is.'
                . self::approval_text(),
            [
                'cm_id' => ['type' => 'integer', 'minimum' => 1, 'description' => "Activity, as returned by 'get_course_outline'."],
                'user_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Student of the course.'],
                'completed' => ['type' => 'boolean', 'description' => 'True for completed, false for not completed.'],
            ] + self::control_properties(false),
            ['cm_id', 'user_id', 'completed'],
            self::result_schema([
                'cm_id' => ['type' => 'integer'],
                'user_id' => ['type' => 'integer'],
                'completed' => ['type' => 'boolean'],
                'changed' => ['type' => 'boolean'],
            ]),
            false,
            true,
            true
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
            'completion.write',
            ['moodle/course:overridecompletion'],
            true,
            tool_requirement::APPROVAL_APPROVAL
        );
    }

    /**
     * The course of the activity.
     *
     * @param array $args Validated arguments.
     * @return \context
     */
    public function resolve_context(array $args): \context {
        [$course] = self::plan($args);
        return \context_course::instance((int) $course->id);
    }

    /**
     * Loads the course, the activity and its completion.
     *
     * @param array $args Validated arguments.
     * @return array [course, cm_info, completion_info]
     */
    private static function plan(array $args): array {
        global $CFG;
        require_once($CFG->libdir . '/completionlib.php');
        $cm = get_coursemodule_from_id('', (int) $args['cm_id']);
        if (!$cm) {
            throw new tool_exception('not_found', self::ITEM_NOT_FOUND);
        }
        $course = self::course((int) $cm->course);
        $info = self::visible_activity($course, (int) $cm->id, 'Activity');
        $completion = new \completion_info($course);
        if (!$completion->is_enabled($info)) {
            throw new tool_exception('conflict', 'This activity does not track completion.');
        }
        return [$course, $info, $completion];
    }

    /**
     * How the summary names a completion state. A method, not a class constant: the constants of completionlib.php
     * are only defined once plan() loads it, and PHP evaluates the constants of a class when it is first used, which
     * outside PHPUnit is before that (found by dev/mcp-e2e-extended.sh).
     *
     * @param int $state Completion state.
     * @return string
     */
    private static function state_name(int $state): string {
        return [
            COMPLETION_INCOMPLETE => 'not completed',
            COMPLETION_COMPLETE => 'completed',
            COMPLETION_COMPLETE_PASS => 'completed, passed',
            COMPLETION_COMPLETE_FAIL => 'completed, failed',
        ][$state] ?? 'not completed';
    }

    /**
     * The student and the current state of the activity for them, refusing a request that would change nothing.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call context.
     * @param \stdClass $course Course.
     * @param \cm_info $info Activity.
     * @param \completion_info $completion Completion.
     * @return array [user, current completion state]
     */
    private static function target(
        array $args,
        call_context $call,
        \stdClass $course,
        \cm_info $info,
        \completion_info $completion
    ): array {
        $user = learner_target::learner($course, (int) $args['user_id'], $call->user);
        // As mark_course_complete_by_role and the completion report of the core: only tracked students (review 3).
        if (!$completion->is_tracked_user($user->id)) {
            throw new tool_exception('conflict', 'The completion of this student is not tracked in the course.');
        }
        $state = (int) $completion->get_data($info, false, (int) $user->id)->completionstate;
        if ($args['completed'] && $state === COMPLETION_COMPLETE_FAIL) {
            // The core (completion_info::update_state()) keeps a failed completion when asked for "completed" (review 3).
            throw new tool_exception('conflict', 'This activity is completed, failed, for this student; the site keeps '
                . 'that state when it is marked as completed: nothing to change.');
        }
        $complete = in_array($state, [COMPLETION_COMPLETE, COMPLETION_COMPLETE_PASS, COMPLETION_COMPLETE_FAIL], true);
        if ($complete === (bool) $args['completed']) {
            throw new tool_exception('conflict', 'This activity is already ' . self::state_name($state)
                . ' for this student: nothing to change.');
        }
        return [$user, $state];
    }

    /**
     * Description of the change.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call context.
     * @return string|null
     */
    public function preview(array $args, call_context $call): ?string {
        [$course, $info, $completion] = self::plan($args);
        [$user, $state] = self::target($args, $call, $course, $info, $completion);
        return "Mark the activity '" . self::label($info->get_formatted_name()) . "' as "
            . ($args['completed'] ? 'completed' : 'not completed') . " for '"
            . self::label(learner_target::name($user, $course)) . "'. Currently "
            . self::state_name($state) . '. It may change the completion of the course.';
    }

    /**
     * Applies the change.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call context.
     * @return tool_result
     */
    public function execute(array $args, call_context $call): tool_result {
        [$course, $info, $completion] = self::plan($args);
        require_capability('moodle/course:overridecompletion', \context_course::instance($course->id));
        [$user] = self::target($args, $call, $course, $info, $completion);
        $completion->update_state(
            $info,
            $args['completed'] ? COMPLETION_COMPLETE : COMPLETION_INCOMPLETE,
            (int) $user->id,
            true
        );
        return new tool_result([
            'cm_id' => (int) $info->id,
            'user_id' => (int) $user->id,
            'completed' => (bool) $args['completed'],
            'changed' => true,
        ], 1, null, 'course_modules_completion', (int) $info->id);
    }

    /**
     * Output fields.
     *
     * @param string $profile Profile.
     * @return array
     */
    public static function output_fields(string $profile): array {
        return ['cm_id', 'user_id', 'completed', 'changed'];
    }
}
