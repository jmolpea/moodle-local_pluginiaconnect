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

namespace local_pluginiaconnect\local\tool\read;

use local_pluginiaconnect\local\policy\profile;
use local_pluginiaconnect\local\tool\assign_helper;
use local_pluginiaconnect\local\tool\base_tool;
use local_pluginiaconnect\local\tool\call_context;
use local_pluginiaconnect\local\tool\people;
use local_pluginiaconnect\local\tool\tool_definition;
use local_pluginiaconnect\local\tool\tool_exception;
use local_pluginiaconnect\local\tool\tool_requirement;
use local_pluginiaconnect\local\tool\tool_result;

/**
 * Amendment 3, C.3.20: submission, grading and extension status of every student of an assignment.
 *
 * Needs mod/assign:grade or mod/assign:viewgrades in the activity. The students are those of the grading table of
 * the caller (assign_helper::gradable_users()): separate groups and marker allocation apply, and with anonymous
 * submissions the identities stay hidden. Every student counts for the exposure budget. No submission content.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class list_assignment_status extends base_tool {
    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'list_assignment_status';
    }

    /**
     * Tool definition.
     *
     * @return tool_definition
     */
    public static function definition(): tool_definition {
        return new tool_definition(
            self::name(),
            'List assignment status',
            'Lists, for every student of an assignment that the signed-in teacher grades or whose grades they see, '
                . 'the submission status, whether it is graded, the marking workflow state and any extension. Separate '
                . 'groups and marker allocation apply, and with anonymous submissions the identities stay hidden. '
                . 'The content of the submissions is never returned.',
            [
                'assignment_id' => [
                    'type' => 'integer', 'minimum' => 1,
                    'description' => "Identifier of the assignment activity, as returned by 'get_course_outline'.",
                ],
            ] + self::paging_properties(),
            ['assignment_id'],
            [
                'type' => 'object',
                'properties' => [
                    'assignment_id' => ['type' => 'integer'],
                    'name' => ['type' => 'string'],
                    'due_date' => ['type' => ['string', 'null'], 'format' => 'date-time'],
                    'students' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'student' => assign_helper::student_schema(),
                                'submission_status' => ['type' => 'string'],
                                'graded' => ['type' => 'boolean'],
                                'workflow_state' => ['type' => ['string', 'null']],
                                'extension_due' => ['type' => ['string', 'null'], 'format' => 'date-time'],
                            ],
                        ],
                    ],
                    'total' => ['type' => 'integer'],
                    'url' => ['type' => 'string', 'format' => 'uri'],
                ],
            ]
        );
    }

    /**
     * Requirements.
     *
     * @return tool_requirement
     */
    public static function requirement(): tool_requirement {
        return new tool_requirement(profile::TEACHER, 'grades.read');
    }

    /**
     * Students are other users.
     *
     * @return bool
     */
    public static function returns_third_party_data(): bool {
        return true;
    }

    /**
     * The assignment the call is about.
     *
     * @param array $args Validated arguments.
     * @return \context
     */
    public function resolve_context(array $args): \context {
        [$cm] = self::activity('assign', (int) $args['assignment_id'], 'Assignment');
        return \context_module::instance($cm->id);
    }

    /**
     * Runs the tool.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call data.
     * @return tool_result
     */
    public function execute(array $args, call_context $call): tool_result {
        global $DB;
        [$cm, $course] = self::activity('assign', (int) $args['assignment_id'], 'Assignment');
        $info = self::visible_activity($course, (int) $cm->id, 'Assignment');
        $context = \context_module::instance($info->id);
        if (!has_any_capability(['mod/assign:grade', 'mod/assign:viewgrades'], $context, $call->user)) {
            throw new tool_exception('permission_denied', 'You do not have permission to do this here.');
        }
        $assign = assign_helper::load($info, $course);
        $instance = $assign->get_instance();
        // Accepted exception to "reading never writes" (review 3): with anonymous submissions (blind marking),
        // gradable_users() -> get_uniqueid_for_user() inserts the participant number into assign_user_mapping the first
        // time a user is listed, exactly as the core grading page does. It adds a mapping row only, never changes or
        // deletes data.
        $users = array_filter(assign_helper::gradable_users($assign, $course, $call->user), static fn($user) =>
            (int) $user->id !== (int) $call->user->id);
        [$page, $next] = self::page($users, $args);
        $flags = [];
        if ($page) {
            [$in, $params] = $DB->get_in_or_equal(array_map(fn($u) => (int) $u->id, $page), SQL_PARAMS_NAMED, 'u');
            $flags = $DB->get_records_select(
                'assign_user_flags',
                "assignment = :assignment AND userid {$in}",
                $params + ['assignment' => $instance->id],
                '',
                'userid, extensionduedate, workflowstate'
            );
        }
        $emails = people::may_see_emails($call);
        $students = [];
        foreach ($page as $user) {
            $submission = assign_helper::submission($assign, (int) $user->id);
            $grade = $assign->get_user_grade((int) $user->id, false);
            $flag = $flags[(int) $user->id] ?? null;
            $students[] = [
                'student' => assign_helper::student($assign, $user, $call, $emails),
                'submission_status' => $submission ? (string) $submission->status : 'none',
                'graded' => $grade && $grade->grade !== null && (float) $grade->grade >= 0,
                'workflow_state' => !empty($instance->markingworkflow) && $flag && $flag->workflowstate !== ''
                    ? (string) $flag->workflowstate : null,
                'extension_due' => $flag && (int) $flag->extensionduedate > 0 ? self::iso((int) $flag->extensionduedate) : null,
            ];
        }
        $result = new tool_result([
            'assignment_id' => (int) $info->id,
            'name' => self::label($info->get_formatted_name()),
            'due_date' => self::iso((int) $instance->duedate),
            'students' => $students,
            'total' => count($users),
            'url' => (new \moodle_url('/mod/assign/view.php', ['id' => $info->id, 'action' => 'grading']))->out(false),
        ], count($students), $next);
        $result->thirdparty = count($students);
        return $result;
    }

    /**
     * Output fields.
     *
     * @param string $profile Profile of the token.
     * @return array
     */
    public static function output_fields(string $profile): array {
        if (!profile::at_least($profile, profile::TEACHER)) {
            return [];
        }
        return ['assignment_id', 'name', 'due_date', 'total', 'url',
            'students' => ['*' => ['student' => assign_helper::student_fields($profile), 'submission_status', 'graded',
                'workflow_state', 'extension_due']]];
    }
}
