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
 * Amendment 3, C.5: marks the course completion criterion "completion by role" as done for one student.
 *
 * Extended connection (D31), scope completion.write. Always with approval on the site. As course/togglecompletion.php
 * of the core: the course must track completion, the student must be tracked and the caller must hold, in the course,
 * the role that the criterion names (user_has_role_assignment), checked when it is requested and again when it is
 * applied. It can complete the course and so start certificates or enrolments that depend on it: the summary says so.
 * The course itself is completed by the scheduled task of the core, not at once. A criterion already done is refused as
 * nothing to change. Only ever marks as done; it never undoes a completion.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class mark_course_complete_by_role extends write_tool {
    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'mark_course_complete_by_role';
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
            'Mark course complete by role',
            'Requests marking, for one student, the course completion criterion that depends on a role the signed-in '
                . 'user holds in the course. It may complete the course, when the site next recalculates completion, '
                . 'and start what depends on it, such as certificates. It never undoes a completion.'
                . self::approval_text(),
            [
                'course_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Course.'],
                'user_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Student of the course.'],
            ] + self::control_properties(false),
            ['course_id', 'user_id'],
            self::result_schema([
                'course_id' => ['type' => 'integer'],
                'user_id' => ['type' => 'integer'],
                'changed' => ['type' => 'boolean'],
                'course_completed' => [
                    'type' => 'boolean',
                    'description' => 'Whether the course already counts as completed for the student right after the '
                        . 'change. Usually false: marking the criterion does not complete the course by itself, the site '
                        . 'recalculates course completion later with its scheduled tasks (cron).',
                ],
            ]),
            false,
            true,
            true
        );
    }

    /**
     * Requirements: the role of the criterion is checked by the tool itself.
     *
     * @return tool_requirement
     */
    public static function requirement(): tool_requirement {
        return new tool_requirement(profile::TEACHER, 'completion.write', [], true, tool_requirement::APPROVAL_APPROVAL);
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
     * Loads the course, the student and the criterion of a role the caller holds.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call context.
     * @return array [course, user, criterion, completion_criteria_completion, completion_info]
     */
    private static function plan(array $args, call_context $call): array {
        global $CFG, $DB;
        require_once($CFG->libdir . '/completionlib.php');
        require_once($CFG->dirroot . '/completion/criteria/completion_criteria_role.php');
        $course = self::course((int) $args['course_id']);
        $context = \context_course::instance($course->id);
        $completion = new \completion_info($course);
        if (!$completion->is_enabled()) {
            throw new tool_exception('conflict', 'This course does not track completion.');
        }
        $user = learner_target::learner($course, (int) $args['user_id'], $call->user);
        if (!$completion->is_tracked_user($user->id)) {
            throw new tool_exception('conflict', 'The completion of this student is not tracked in the course.');
        }
        $criterion = null;
        $rows = $DB->get_records(
            'course_completion_criteria',
            ['course' => $course->id, 'criteriatype' => COMPLETION_CRITERIA_TYPE_ROLE],
            'id'
        );
        foreach ($rows as $row) {
            if (user_has_role_assignment((int) $call->user->id, (int) $row->role, $context->id)) {
                $criterion = \completion_criteria_role::fetch(['id' => $row->id]);
                break;
            }
        }
        if (!$criterion) {
            throw new tool_exception('permission_denied', 'The course has no completion criterion for a role you hold here.');
        }
        $done = null;
        foreach ($completion->get_completions($user->id, COMPLETION_CRITERIA_TYPE_ROLE) as $item) {
            if ((int) $item->criteriaid === (int) $criterion->id) {
                $done = $item;
                break;
            }
        }
        if (!$done) {
            throw new tool_exception('conflict', 'The completion of this criterion cannot be marked for this student.');
        }
        if ($done->is_complete()) {
            throw new tool_exception('conflict', 'This criterion is already marked as done for this student: nothing to change.');
        }
        return [$course, $user, $criterion, $done, $completion];
    }

    /**
     * Description of the change.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call context.
     * @return string|null
     */
    public function preview(array $args, call_context $call): ?string {
        [$course, $user] = self::plan($args, $call);
        return "Mark the course completion criterion of your role as done for '"
            . self::label(learner_target::name($user, $course)) . "' in the course '"
            . self::label(format_string($course->fullname, true, ['context' => \context_course::instance($course->id)]))
            . "'. Currently not done. If it is the last criterion, the course becomes complete for the student when the "
            . 'site next recalculates completion (scheduled task), which may issue certificates or open enrolments that '
            . 'depend on it.';
    }

    /**
     * Applies the change.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call context.
     * @return tool_result
     */
    public function execute(array $args, call_context $call): tool_result {
        [$course, $user, $criterion, $done, $completion] = self::plan($args, $call);
        $criterion->complete($done);
        return new tool_result([
            'course_id' => (int) $course->id,
            'user_id' => (int) $user->id,
            'changed' => true,
            'course_completed' => (bool) $completion->is_course_complete($user->id),
        ], 1, null, 'course_completion_crit_compl', (int) $criterion->id);
    }

    /**
     * Output fields.
     *
     * @param string $profile Profile.
     * @return array
     */
    public static function output_fields(string $profile): array {
        return ['course_id', 'user_id', 'changed', 'course_completed'];
    }
}
