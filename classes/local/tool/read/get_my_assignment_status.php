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
use local_pluginiaconnect\local\tool\own_grade;
use local_pluginiaconnect\local\tool\tool_definition;
use local_pluginiaconnect\local\tool\tool_requirement;
use local_pluginiaconnect\local\tool\tool_result;

/**
 * Amendment 3, C.2.11: the signed-in student's own status in one assignment.
 *
 * Needs mod/assign:view and mod/assign:submit in the activity (verified in 4.5 and 5.3, mod/assign/db/access.php).
 * The dates are the ones that apply to the user (relative dates, overrides) and the extension granted to them. The
 * grade and the feedback come from the gradebook, which only receives them once released (marking workflow) and
 * which keeps the grader out of sight; hidden grades stay hidden. No files.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class get_my_assignment_status extends base_tool {
    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'get_my_assignment_status';
    }

    /**
     * Tool definition.
     *
     * @return tool_definition
     */
    public static function definition(): tool_definition {
        return new tool_definition(
            self::name(),
            'Get my assignment status',
            'Returns the status of the signed-in student in one assignment: whether they submitted, the dates that '
                . 'apply to them including any extension, and the grade and feedback once they are released to them. '
                . 'Hidden grades stay hidden and no files are returned.',
            [
                'assignment_id' => [
                    'type' => 'integer', 'minimum' => 1,
                    'description' => "Identifier of the assignment activity, as returned by 'get_course_outline'.",
                ],
            ],
            ['assignment_id'],
            [
                'type' => 'object',
                'properties' => [
                    'assignment_id' => ['type' => 'integer'],
                    'name' => ['type' => 'string'],
                    'submission_status' => ['type' => 'string'],
                    'submitted_at' => ['type' => ['string', 'null'], 'format' => 'date-time'],
                    'opens' => ['type' => ['string', 'null'], 'format' => 'date-time'],
                    'due_date' => ['type' => ['string', 'null'], 'format' => 'date-time'],
                    'cut_off_date' => ['type' => ['string', 'null'], 'format' => 'date-time'],
                    'extension_due' => ['type' => ['string', 'null'], 'format' => 'date-time'],
                    'grade' => ['type' => ['string', 'null']],
                    'feedback' => ['type' => ['string', 'null']],
                    'graded_at' => ['type' => ['string', 'null'], 'format' => 'date-time'],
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
        return new tool_requirement(profile::STUDENT, 'grades.read', ['mod/assign:view', 'mod/assign:submit']);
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
        $assign = assign_helper::load($info, $course);
        $userid = (int) $call->user->id;
        $assign->update_effective_access($userid);
        $own = $assign->get_instance($userid);
        $submission = assign_helper::submission($assign, $userid);
        $extension = (int) $DB->get_field(
            'assign_user_flags',
            'extensionduedate',
            ['assignment' => $own->id, 'userid' => $userid]
        );
        $grade = own_grade::of($course, 'assign', (int) $own->id, $call->user);
        $submitted = $submission && $submission->status === ASSIGN_SUBMISSION_STATUS_SUBMITTED;
        return new tool_result([
            'assignment_id' => (int) $info->id,
            'name' => self::label($info->get_formatted_name()),
            'submission_status' => $submission ? (string) $submission->status : 'none',
            'submitted_at' => $submitted ? self::iso((int) $submission->timemodified) : null,
            'opens' => self::iso((int) $own->allowsubmissionsfromdate),
            'due_date' => self::iso((int) $own->duedate),
            'cut_off_date' => self::iso((int) $own->cutoffdate),
            'extension_due' => $extension > 0 ? self::iso($extension) : null,
            'grade' => $grade['grade'],
            'feedback' => $grade['feedback'],
            'graded_at' => self::iso($grade['graded_at']),
            'url' => (new \moodle_url('/mod/assign/view.php', ['id' => $info->id]))->out(false),
        ], 1);
    }

    /**
     * Output fields.
     *
     * @param string $profile Profile of the token.
     * @return array
     */
    public static function output_fields(string $profile): array {
        return ['assignment_id', 'name', 'submission_status', 'submitted_at', 'opens', 'due_date', 'cut_off_date',
            'extension_due', 'grade', 'feedback', 'graded_at', 'url'];
    }
}
