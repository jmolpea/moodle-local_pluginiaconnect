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

namespace local_pluginiaconnect;

use local_pluginiaconnect\local\mcp\call_pipeline;
use local_pluginiaconnect\local\mcp\tool_registry;
use local_pluginiaconnect\local\policy\scope;
use local_pluginiaconnect\local\policy\site_policy;
use local_pluginiaconnect\local\urls;
use local_pluginiaconnect\local\user_session;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/local/pluginiaconnect/tests/fixtures/mcp_fixture.php');
require_once($CFG->dirroot . '/local/pluginiaconnect/tests/fixtures/output_schema_check.php');
require_once($CFG->libdir . '/gradelib.php');
require_once($CFG->dirroot . '/grade/grading/lib.php');

#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\read\get_student_grade_report::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\read\get_grade_history::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\read\get_assignment_grading_form::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\read\get_choice_responses::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\read\get_h5p_attempts_report::class)]
/**
 * Teacher reads of amendment 3, C.4, built for the extended connection (D31).
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 *
 * @covers     \local_pluginiaconnect\local\tool\read\get_student_grade_report
 * @covers     \local_pluginiaconnect\local\tool\read\get_grade_history
 * @covers     \local_pluginiaconnect\local\tool\read\get_assignment_grading_form
 * @covers     \local_pluginiaconnect\local\tool\read\get_choice_responses
 * @covers     \local_pluginiaconnect\local\tool\read\get_h5p_attempts_report
 */
final class mcp_amendment3_fs_teacher_test extends \advanced_testcase {
    /** @var array Tool => [minimum profile, scope] as amendment 3, C.4, says. */
    private const TOOLS = [
        'get_student_grade_report' => ['teacher', 'grades.read'],
        'get_grade_history' => ['teacher', 'grades.read'],
        'get_assignment_grading_form' => ['teacher', 'grades.read'],
        'get_choice_responses' => ['teacher', 'reports.read'],
        'get_h5p_attempts_report' => ['teacher', 'reports.read'],
    ];

    /** @var string Hidden text that must never leave the site. */
    private const HIDDEN = '<span style="display:none">HIDDEN-INSTRUCTION</span>';

    /** @var \stdClass Course. */
    private \stdClass $course;
    /** @var \stdClass Editing teacher. */
    private \stdClass $teacher;
    /** @var \stdClass Non-editing teacher in group A only. */
    private \stdClass $tutor;
    /** @var \stdClass Student in group A. */
    private \stdClass $student;
    /** @var \stdClass Student in group B. */
    private \stdClass $other;

    /**
     * A course in separate groups with a teacher, a tutor of group A, two students and the new tools switched on.
     */
    protected function setUp(): void {
        global $DB;
        parent::setUp();
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $this->course = $generator->create_course(['fullname' => 'Biology', 'groupmode' => SEPARATEGROUPS,
            'groupmodeforce' => 1]);
        $this->teacher = $generator->create_and_enrol($this->course, 'editingteacher', ['firstname' => 'Tess']);
        $this->tutor = $generator->create_and_enrol($this->course, 'teacher', ['firstname' => 'Tom']);
        $this->student = $generator->create_and_enrol($this->course, 'student', ['firstname' => 'Sam']);
        $this->other = $generator->create_and_enrol($this->course, 'student', ['firstname' => 'Olga']);
        $groupa = $generator->create_group(['courseid' => (int) $this->course->id, 'name' => 'Group A']);
        $groupb = $generator->create_group(['courseid' => (int) $this->course->id, 'name' => 'Group B']);
        $generator->create_group_member(['groupid' => $groupa->id, 'userid' => $this->student->id]);
        $generator->create_group_member(['groupid' => $groupa->id, 'userid' => $this->tutor->id]);
        $generator->create_group_member(['groupid' => $groupb->id, 'userid' => $this->other->id]);
        // The non-editing teacher sees every grade of the course but not every group.
        $role = $DB->get_field('role', 'id', ['shortname' => 'teacher']);
        $context = \context_course::instance($this->course->id);
        assign_capability('moodle/site:accessallgroups', CAP_PROHIBIT, $role, $context->id, true);
        \local_pluginiaconnect_mcp_fixture::enable();
        foreach (array_keys(self::TOOLS) as $tool) {
            foreach (['teacher', 'manager', 'admin'] as $profile) {
                set_config("tool_{$tool}_{$profile}", 1, 'local_pluginiaconnect');
            }
        }
    }

    /**
     * Runs a tool through the pipeline on a fresh connection of an endpoint with every scope of the profile.
     *
     * @param \stdClass $user User.
     * @param string $tool Tool.
     * @param array $args Arguments.
     * @param string $profile Profile.
     * @param string $endpoint Endpoint the connection was issued for.
     * @return \local_pluginiaconnect\local\mcp\pipeline_result
     */
    private function run_tool(
        \stdClass $user,
        string $tool,
        array $args,
        string $profile = 'teacher',
        string $endpoint = urls::ENDPOINT_EXTENDED
    ) {
        [, $grant] = \local_pluginiaconnect_mcp_fixture::grant(
            $user->id,
            $profile,
            scope::max_for_profile($profile),
            ['resource' => urls::resource_for($endpoint)]
        );
        $loaded = user_session::load($grant);
        $result = call_pipeline::run($grant, $loaded, $tool, $args, \core\uuid::generate(), '192.0.2.7');
        if (!$result->iserror) {
            \local_pluginiaconnect_output_schema_check::assert_valid($tool, $result->envelope);
        }
        $this->assertStringNotContainsString('HIDDEN-INSTRUCTION', json_encode($result->envelope), $tool);
        return $result;
    }

    /**
     * Data of a call that must succeed.
     *
     * @param \stdClass $user User.
     * @param string $tool Tool.
     * @param array $args Arguments.
     * @return array
     */
    private function data(\stdClass $user, string $tool, array $args): array {
        $result = $this->run_tool($user, $tool, $args);
        $this->assertFalse($result->iserror, "{$tool}: " . json_encode($result->envelope['error'] ?? null));
        return $result->envelope['data'];
    }

    /**
     * Error code of a call that must fail.
     *
     * @param \stdClass $user User.
     * @param string $tool Tool.
     * @param array $args Arguments.
     * @param string $profile Profile.
     * @param string $endpoint Endpoint.
     * @return string
     */
    private function code(
        \stdClass $user,
        string $tool,
        array $args,
        string $profile = 'teacher',
        string $endpoint = urls::ENDPOINT_EXTENDED
    ): string {
        $result = $this->run_tool($user, $tool, $args, $profile, $endpoint);
        $this->assertTrue($result->iserror, "{$tool} should have failed: " . json_encode($result->envelope));
        return (string) $result->error_code();
    }

    /**
     * Both tools are of the extended connection, with the profile and scope of C.4, and start off.
     */
    public function test_tools_belong_to_the_extended_connection_with_the_profile_and_scope_of_the_amendment(): void {
        foreach (self::TOOLS as $tool => [$profile, $scopename]) {
            $class = tool_registry::base()[$tool] ?? null;
            $this->assertNotNull($class, $tool);
            $this->assertSame(urls::ENDPOINT_EXTENDED, tool_registry::endpoint_of($class), $tool);
            $requirement = $class::requirement();
            $this->assertSame($profile, $requirement->profile, $tool);
            $this->assertSame($scopename, $requirement->scope, $tool);
            $this->assertFalse($requirement->write, $tool);
            $this->assertNotContains($tool, site_policy::ORIGINAL_READS, $tool);
            unset_config("tool_{$tool}_admin", 'local_pluginiaconnect');
            $this->assertFalse(site_policy::is_tool_enabled($tool, 'admin'), "{$tool} starts off (D23)");
            $this->assertArrayHasKey($tool, tool_registry::all_for_endpoint(urls::ENDPOINT_EXTENDED));
            $this->assertArrayNotHasKey($tool, tool_registry::all_for_endpoint(urls::ENDPOINT_BASE));
            // A connection of the base endpoint does not know the tool.
            $this->assertSame('not_found', $this->code(
                $this->teacher,
                $tool,
                ['course_id' => (int) $this->course->id,
                'user_id' => (int) $this->student->id, 'assignment_id' => 1, 'choice_id' => 1, 'h5p_id' => 1],
                'teacher',
                urls::ENDPOINT_BASE
            ), $tool);
        }
    }

    /**
     * The grade report reads stored grades, filters hidden ones, applies groups and never recalculates.
     */
    public function test_student_grade_report_reads_stored_grades_and_never_recalculates(): void {
        global $DB;
        $generator = $this->getDataGenerator();
        $assign = $generator->create_module('assign', ['course' => $this->course->id, 'name' => 'Essay', 'grade' => 10]);
        $hidden = $generator->create_module('assign', ['course' => $this->course->id, 'name' => 'Secret', 'grade' => 10]);
        $item = \grade_item::fetch(['itemtype' => 'mod', 'itemmodule' => 'assign', 'iteminstance' => $assign->id,
            'courseid' => $this->course->id]);
        $item->update_final_grade($this->student->id, 7, 'test');
        $secret = \grade_item::fetch(['itemtype' => 'mod', 'itemmodule' => 'assign', 'iteminstance' => $hidden->id,
            'courseid' => $this->course->id]);
        $secret->update_final_grade($this->student->id, 9, 'test');
        $secret->set_hidden(1);
        // A recalculation is pending: the tool must report it and leave it pending.
        $DB->set_field('grade_items', 'needsupdate', 1, ['courseid' => $this->course->id, 'itemtype' => 'course']);
        $before = $DB->get_records('grade_grades', null, 'id', 'id, finalgrade, timemodified');

        $args = ['course_id' => (int) $this->course->id, 'user_id' => (int) $this->student->id];
        $data = $this->data($this->teacher, 'get_student_grade_report', $args);
        $this->assertSame((int) $this->student->id, $data['user_id']);
        $this->assertTrue($data['needs_regrade']);
        $byname = array_column($data['items'], null, 'name');
        $this->assertSame('7.00', $byname['Essay']['grade']);
        // The editing teacher may see hidden grades.
        $this->assertSame('9.00', $byname['Secret']['grade']);
        // Never recalculated: the gradebook stays as it was.
        $this->assertEquals($before, $DB->get_records('grade_grades', null, 'id', 'id, finalgrade, timemodified'));
        $this->assertTrue((bool) grade_needs_regrade_final_grades($this->course->id));

        // Without moodle/grade:viewhidden the hidden item is not listed.
        $role = $DB->get_field('role', 'id', ['shortname' => 'teacher']);
        $context = \context_course::instance($this->course->id);
        assign_capability('moodle/grade:viewhidden', CAP_PROHIBIT, $role, $context->id, true);
        $data = $this->data($this->tutor, 'get_student_grade_report', $args);
        $this->assertNotContains('Secret', array_column($data['items'], 'name'));

        // Separate groups: the tutor of group A does not see the student of group B.
        $this->assertSame('not_found', $this->code(
            $this->tutor,
            'get_student_grade_report',
            ['course_id' => (int) $this->course->id, 'user_id' => (int) $this->other->id]
        ));
        // Denied: without moodle/grade:viewall.
        assign_capability('moodle/grade:viewall', CAP_PROHIBIT, $role, $context->id, true);
        $this->assertSame('permission_denied', $this->code($this->tutor, 'get_student_grade_report', $args));
        // Denied: a student connection does not list the tool.
        $this->assertNotSame('', $this->code($this->student, 'get_student_grade_report', $args, 'student'));
    }

    /**
     * The grade report does not leak between courses.
     */
    public function test_student_grade_report_does_not_leak_between_courses(): void {
        $generator = $this->getDataGenerator();
        $othercourse = $generator->create_course();
        $outsider = $generator->create_and_enrol($othercourse, 'student');
        $teacher2 = $generator->create_and_enrol($othercourse, 'editingteacher');
        // A teacher of another course cannot read this course.
        $this->assertContains($this->code(
            $teacher2,
            'get_student_grade_report',
            ['course_id' => (int) $this->course->id, 'user_id' => (int) $this->student->id]
        ), ['permission_denied', 'not_found']);
        // A student of another course is not found here.
        $this->assertSame('not_found', $this->code(
            $this->teacher,
            'get_student_grade_report',
            ['course_id' => (int) $this->course->id, 'user_id' => (int) $outsider->id]
        ));
        // The grade history neither: no change of another course comes out.
        $item = \grade_item::fetch_course_item($othercourse->id);
        $item->update_final_grade($outsider->id, 5, 'test');
        $this->assertContains(
            $this->code($teacher2, 'get_grade_history', ['course_id' => (int) $this->course->id]),
            ['permission_denied', 'not_found']
        );
        $data = $this->data($this->teacher, 'get_grade_history', ['course_id' => (int) $this->course->id]);
        $this->assertNotContains((int) $outsider->id, array_column($data['changes'], 'user_id'));
    }

    /**
     * The grade history is paginated, filters hidden grades for those who may not see them and applies groups.
     */
    public function test_grade_history_filters_hidden_grades_and_groups(): void {
        global $DB;
        $generator = $this->getDataGenerator();
        $assign = $generator->create_module('assign', ['course' => $this->course->id, 'name' => 'Essay', 'grade' => 10]);
        $secretassign = $generator->create_module('assign', ['course' => $this->course->id, 'name' => 'Secret', 'grade' => 10]);
        $item = \grade_item::fetch(['itemtype' => 'mod', 'itemmodule' => 'assign', 'iteminstance' => $assign->id,
            'courseid' => $this->course->id]);
        $secret = \grade_item::fetch(['itemtype' => 'mod', 'itemmodule' => 'assign', 'iteminstance' => $secretassign->id,
            'courseid' => $this->course->id]);
        foreach ([$this->student, $this->other] as $user) {
            $item->update_final_grade($user->id, 6, 'test');
            $item->update_final_grade($user->id, 8, 'test');
            $secret->update_final_grade($user->id, 9, 'test');
        }
        $secret->set_hidden(1);
        $grade = \grade_grade::fetch(['itemid' => $item->id, 'userid' => $this->student->id]);
        $grade->set_hidden(1);

        // The editing teacher sees everything, page by page.
        $data = $this->data($this->teacher, 'get_grade_history', ['course_id' => (int) $this->course->id, 'limit' => 2]);
        $this->assertCount(2, $data['changes']);
        $names = array_column($this->data(
            $this->teacher,
            'get_grade_history',
            ['course_id' => (int) $this->course->id, 'limit' => 50]
        )['changes'], 'item_name');
        $this->assertContains('Secret', $names);

        // The tutor of group A, without moodle/grade:viewhidden: no hidden item, no hidden grade, no group B.
        $role = $DB->get_field('role', 'id', ['shortname' => 'teacher']);
        $context = \context_course::instance($this->course->id);
        assign_capability('moodle/grade:viewhidden', CAP_PROHIBIT, $role, $context->id, true);
        $changes = $this->data($this->tutor, 'get_grade_history', ['course_id' => (int) $this->course->id,
            'limit' => 50])['changes'];
        $this->assertNotContains('Secret', array_column($changes, 'item_name'));
        $this->assertNotContains((int) $this->other->id, array_column($changes, 'user_id'));
        foreach ($changes as $change) {
            // The essay grade of the student is hidden now: none of its changes comes out.
            $this->assertNotSame((int) $item->id, $change['item_id']);
        }
        $this->assertSame('not_found', $this->code(
            $this->tutor,
            'get_grade_history',
            ['course_id' => (int) $this->course->id, 'user_id' => (int) $this->other->id]
        ));
        // Denied: without gradereport/history:view.
        assign_capability('gradereport/history:view', CAP_PROHIBIT, $role, $context->id, true);
        $this->assertSame('permission_denied', $this->code(
            $this->tutor,
            'get_grade_history',
            ['course_id' => (int) $this->course->id]
        ));
    }

    /**
     * The grading form returns only the definition, creates nothing, and needs mod/assign:grade.
     */
    public function test_assignment_grading_form_returns_only_the_rubric_definition(): void {
        global $DB;
        $generator = $this->getDataGenerator();
        $assign = $generator->create_module('assign', ['course' => $this->course->id, 'name' => 'Essay']);
        $context = \context_module::instance($assign->cmid);
        $args = ['assignment_id' => (int) $assign->cmid];

        // Simple direct grading: no method, and the read creates no grading area.
        $data = $this->data($this->teacher, 'get_assignment_grading_form', $args);
        $this->assertNull($data['method']);
        $this->assertSame([], $data['criteria']);
        $this->assertFalse($DB->record_exists('grading_areas', ['contextid' => $context->id]));

        $this->setUser($this->teacher);
        $rubricgenerator = $generator->get_plugin_generator('gradingform_rubric');
        $rubricgenerator->create_instance(
            $context,
            'mod_assign',
            'submissions',
            'Essay rubric',
            'How essays are marked' . self::HIDDEN,
            [
                'Spelling' => ['Many mistakes' => 0, 'Few mistakes' => 1, 'No mistakes' => 2],
                'Structure' . self::HIDDEN => ['Weak' => 0, 'Clear' => 3],
            ]
        );
        $this->setUser(null);
        $data = $this->data($this->teacher, 'get_assignment_grading_form', $args);
        $this->assertSame('rubric', $data['method']);
        $this->assertSame('Essay rubric', $data['form_name']);
        $this->assertCount(2, $data['criteria']);
        $criteria = array_column($data['criteria'], null, 'description');
        $this->assertEquals(2, $criteria['Spelling']['max_score']);
        $this->assertSame(
            ['Many mistakes', 'Few mistakes', 'No mistakes'],
            array_column($criteria['Spelling']['levels'], 'definition')
        );
        // Never a student, a grade or a filled-in form.
        $json = json_encode($data);
        foreach (['Sam', 'Olga', 'user_id', 'grade"'] as $absent) {
            $this->assertStringNotContainsString($absent, $json);
        }

        // Denied: a student connection does not list the tool, and without mod/assign:grade the call fails.
        $this->assertNotSame('', $this->code($this->student, 'get_assignment_grading_form', $args, 'student'));
        $role = $DB->get_field('role', 'id', ['shortname' => 'teacher']);
        assign_capability('mod/assign:grade', CAP_PROHIBIT, $role, $context->id, true);
        $this->assertSame('permission_denied', $this->code($this->tutor, 'get_assignment_grading_form', $args));

        // Another course: its teacher cannot read this assignment.
        $othercourse = $generator->create_course();
        $teacher2 = $generator->create_and_enrol($othercourse, 'editingteacher');
        $this->assertContains(
            $this->code($teacher2, 'get_assignment_grading_form', $args),
            ['permission_denied', 'not_found']
        );
    }

    /**
     * Choice responses: counts and people only of the groups the teacher sees, with an explicit group.
     */
    public function test_choice_responses_apply_groups_and_the_explicit_group(): void {
        global $DB;
        $generator = $this->getDataGenerator();
        $choice = $generator->create_module('choice', ['course' => $this->course->id, 'name' => 'Lunch',
            'option' => ['Fish', 'Pasta']]);
        $options = array_values($DB->get_records('choice_options', ['choiceid' => $choice->id], 'id'));
        $DB->insert_record('choice_answers', (object) ['choiceid' => $choice->id, 'userid' => $this->student->id,
            'optionid' => $options[0]->id, 'timemodified' => time()]);
        $DB->insert_record('choice_answers', (object) ['choiceid' => $choice->id, 'userid' => $this->other->id,
            'optionid' => $options[1]->id, 'timemodified' => time()]);
        $args = ['choice_id' => (int) $choice->cmid];

        // The editing teacher sees both groups.
        $data = $this->data($this->teacher, 'get_choice_responses', $args);
        $this->assertSame(['Fish', 'Pasta'], array_column($data['options'], 'text'));
        $this->assertSame([1, 1], array_column($data['options'], 'count'));
        $this->assertSame(2, $data['total']);
        // An explicit group narrows the counts and the people.
        $groupb = groups_get_group_by_name($this->course->id, 'Group B');
        $data = $this->data($this->teacher, 'get_choice_responses', $args + ['group_id' => (int) $groupb]);
        $this->assertSame([(int) $this->other->id], array_column($data['responses'], 'user_id'));
        $this->assertSame([0, 1], array_column($data['options'], 'count'));

        // The tutor of group A: only Sam, the counts of group A, and group B is not found.
        $data = $this->data($this->tutor, 'get_choice_responses', $args);
        $this->assertSame([(int) $this->student->id], array_column($data['responses'], 'user_id'));
        $this->assertSame([1, 0], array_column($data['options'], 'count'));
        $this->assertSame('not_found', $this->code(
            $this->tutor,
            'get_choice_responses',
            $args + ['group_id' => (int) $groupb]
        ));
        // A group of another course is not found either.
        $othercourse = $generator->create_course();
        $foreign = $generator->create_group(['courseid' => (int) $othercourse->id]);
        $this->assertSame('not_found', $this->code(
            $this->teacher,
            'get_choice_responses',
            $args + ['group_id' => (int) $foreign->id]
        ));
        // Another course: its teacher cannot read this choice.
        $teacher2 = $generator->create_and_enrol($othercourse, 'editingteacher');
        $this->assertContains($this->code($teacher2, 'get_choice_responses', $args), ['permission_denied', 'not_found']);

        // Denied: a student connection, and without mod/choice:readresponses.
        $this->assertNotSame('', $this->code($this->student, 'get_choice_responses', $args, 'student'));
        $role = $DB->get_field('role', 'id', ['shortname' => 'teacher']);
        assign_capability(
            'mod/choice:readresponses',
            CAP_PROHIBIT,
            $role,
            \context_module::instance($choice->cmid)->id,
            true
        );
        $this->assertSame('permission_denied', $this->code($this->tutor, 'get_choice_responses', $args));
    }

    /**
     * H5P attempts: only the summary of each attempt, never the results with the answers; groups apply.
     */
    public function test_h5p_attempts_report_gives_scores_and_never_results(): void {
        global $DB;
        $generator = $this->getDataGenerator();
        // The H5P generator needs a current user.
        $this->setAdminUser();
        $h5p = $generator->create_module('h5pactivity', ['course' => $this->course->id, 'name' => 'Quiz H5P']);
        $this->setUser(null);
        foreach ([$this->student, $this->other] as $user) {
            $attemptid = $DB->insert_record('h5pactivity_attempts', (object) ['h5pactivityid' => $h5p->id,
                'userid' => $user->id, 'attempt' => 1, 'rawscore' => 3, 'maxscore' => 4, 'scaled' => 0.75,
                'duration' => 60, 'completion' => 1, 'success' => 1, 'timecreated' => time(), 'timemodified' => time()]);
            $DB->insert_record('h5pactivity_attempts_results', (object) ['attemptid' => $attemptid,
                'subcontent' => '', 'timecreated' => time(), 'interactiontype' => 'choice',
                'description' => 'Capital of France?', 'correctpattern' => 'SECRET-CORRECT-ANSWER',
                'response' => 'SECRET-STUDENT-RESPONSE', 'additionals' => '', 'rawscore' => 1, 'maxscore' => 1]);
        }
        $args = ['h5p_id' => (int) $h5p->cmid];

        $data = $this->data($this->teacher, 'get_h5p_attempts_report', $args);
        $this->assertSame(2, $data['total']);
        $first = $data['participants'][0]['attempts'][0];
        $this->assertSame(3, $first['score']);
        $this->assertSame(4, $first['max_score']);
        $this->assertTrue($first['passed']);
        // Never the detailed results: neither the question, nor the correct answer, nor the response.
        $json = json_encode($data);
        foreach (['Capital of France', 'SECRET-CORRECT-ANSWER', 'SECRET-STUDENT-RESPONSE'] as $absent) {
            $this->assertStringNotContainsString($absent, $json);
        }

        // Separate groups: the tutor of group A only sees Sam.
        $data = $this->data($this->tutor, 'get_h5p_attempts_report', $args);
        $this->assertSame([(int) $this->student->id], array_column($data['participants'], 'user_id'));
        // Paginated.
        $data = $this->data($this->teacher, 'get_h5p_attempts_report', $args + ['limit' => 1]);
        $this->assertCount(1, $data['participants']);

        // Another course: its teacher cannot read this activity.
        $othercourse = $generator->create_course();
        $teacher2 = $generator->create_and_enrol($othercourse, 'editingteacher');
        $this->assertContains($this->code($teacher2, 'get_h5p_attempts_report', $args), ['permission_denied', 'not_found']);
        // Denied: a student connection, and without mod/h5pactivity:reviewattempts.
        $this->assertNotSame('', $this->code($this->student, 'get_h5p_attempts_report', $args, 'student'));
        $role = $DB->get_field('role', 'id', ['shortname' => 'teacher']);
        assign_capability(
            'mod/h5pactivity:reviewattempts',
            CAP_PROHIBIT,
            $role,
            \context_module::instance($h5p->cmid)->id,
            true
        );
        $this->assertSame('permission_denied', $this->code($this->tutor, 'get_h5p_attempts_report', $args));
    }
}
