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
use local_pluginiaconnect\local\policy\scope;
use local_pluginiaconnect\local\urls;
use local_pluginiaconnect\local\user_session;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/local/pluginiaconnect/tests/fixtures/mcp_fixture.php');
require_once($CFG->dirroot . '/local/pluginiaconnect/tests/fixtures/output_schema_check.php');
require_once($CFG->libdir . '/gradelib.php');

/**
 * Review 3: fixes of the teacher reads (feedback anonymity, grade totals, pending records, roles, group members, chunks).
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 *
 * @covers     \local_pluginiaconnect\local\tool\read\get_feedback_analysis
 * @covers     \local_pluginiaconnect\local\tool\read\get_grade_history
 * @covers     \local_pluginiaconnect\local\tool\read\list_pending_entries
 * @covers     \local_pluginiaconnect\local\tool\read\get_participant_profile
 * @covers     \local_pluginiaconnect\local\tool\read\list_course_groups
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\read\get_feedback_analysis::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\read\get_grade_history::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\read\list_pending_entries::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\read\get_participant_profile::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\read\list_course_groups::class)]
final class review3_teacher_reads_test extends \advanced_testcase {
    /** @var string[] Tools of the extended connection under test. */
    private const EXTENDED = ['get_feedback_analysis', 'get_grade_history', 'list_pending_entries', 'get_participant_profile'];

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
    /** @var \stdClass Group A. */
    private \stdClass $groupa;
    /** @var \stdClass Group B. */
    private \stdClass $groupb;

    /**
     * A course in separate groups with a teacher, a tutor of group A, two students and the tools switched on.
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
        $this->groupa = $generator->create_group(['courseid' => (int) $this->course->id, 'name' => 'Group A']);
        $this->groupb = $generator->create_group(['courseid' => (int) $this->course->id, 'name' => 'Group B']);
        $generator->create_group_member(['groupid' => $this->groupa->id, 'userid' => $this->student->id]);
        $generator->create_group_member(['groupid' => $this->groupa->id, 'userid' => $this->tutor->id]);
        $generator->create_group_member(['groupid' => $this->groupb->id, 'userid' => $this->other->id]);
        $this->prohibit('moodle/site:accessallgroups');
        \local_pluginiaconnect_mcp_fixture::enable();
        foreach (array_merge(self::EXTENDED, ['list_course_groups']) as $tool) {
            foreach (['teacher', 'manager', 'admin'] as $profile) {
                set_config("tool_{$tool}_{$profile}", 1, 'local_pluginiaconnect');
            }
        }
    }

    /**
     * Prohibits a capability to the non-editing teacher in the course.
     *
     * @param string $capability Capability.
     */
    private function prohibit(string $capability): void {
        global $DB;
        $role = $DB->get_field('role', 'id', ['shortname' => 'teacher']);
        assign_capability($capability, CAP_PROHIBIT, $role, \context_course::instance($this->course->id)->id, true);
    }

    /**
     * Data of a call that must succeed, on the endpoint of the tool.
     *
     * @param \stdClass $user User.
     * @param string $tool Tool.
     * @param array $args Arguments.
     * @return array
     */
    private function data(\stdClass $user, string $tool, array $args): array {
        $options = in_array($tool, self::EXTENDED, true)
            ? ['resource' => urls::resource_for(urls::ENDPOINT_EXTENDED)] : [];
        [, $grant] = \local_pluginiaconnect_mcp_fixture::grant(
            $user->id,
            'teacher',
            scope::max_for_profile('teacher'),
            $options
        );
        $result = call_pipeline::run($grant, user_session::load($grant), $tool, $args, \core\uuid::generate(), '192.0.2.7');
        $this->assertFalse($result->iserror, "{$tool}: " . json_encode($result->envelope['error'] ?? null));
        \local_pluginiaconnect_output_schema_check::assert_valid($tool, $result->envelope);
        return $result->envelope['data'];
    }

    /**
     * Adds a response to a feedback.
     *
     * @param \stdClass $feedback Feedback instance.
     * @param int $itemid Multiple choice item.
     * @param \stdClass $user Respondent.
     * @param string $value Option chosen.
     */
    private function respond(\stdClass $feedback, int $itemid, \stdClass $user, string $value): void {
        global $DB;
        $completed = $DB->insert_record('feedback_completed', (object) ['feedback' => $feedback->id,
            'userid' => $user->id, 'timemodified' => time(), 'random_response' => 0,
            'anonymous_response' => (int) $feedback->anonymous, 'courseid' => $this->course->id]);
        $DB->insert_record('feedback_value', (object) ['course_id' => $this->course->id, 'item' => $itemid,
            'completed' => $completed, 'tmp_completed' => 0, 'value' => $value]);
    }

    /**
     * Finding 1: an anonymous feedback seen through groups gives no answers below 2 responses, as core.
     */
    public function test_feedback_analysis_hides_answers_of_a_single_anonymous_response_in_the_groups(): void {
        global $DB;
        $generator = $this->getDataGenerator();
        $results = [];
        foreach ([1 => 'Anonymous', 2 => 'Named'] as $anonymous => $name) {
            $feedback = $generator->create_module('feedback', ['course' => $this->course->id, 'name' => $name,
                'anonymous' => $anonymous]);
            $item = $DB->insert_record('feedback_item', (object) ['feedback' => $feedback->id, 'template' => 0,
                'name' => 'Did you like it?', 'label' => '', 'presentation' => 'r>>>>>Yes|No', 'typ' => 'multichoice',
                'hasvalue' => 1, 'position' => 1, 'required' => 0, 'dependitem' => 0, 'dependvalue' => '', 'options' => '']);
            $this->respond($feedback, $item, $this->student, '1');
            $this->respond($feedback, $item, $this->other, '2');
            $results[$name] = [$feedback, $item];
        }
        [$feedback, $item] = $results['Anonymous'];
        $args = ['feedback_id' => (int) $feedback->cmid];

        // The tutor of group A counts one anonymous response: no answers, and a note says why.
        $data = $this->data($this->tutor, 'get_feedback_analysis', $args);
        $this->assertTrue($data['anonymous']);
        $this->assertSame(1, $data['responses']);
        $this->assertSame([], $data['questions']);
        $this->assertNotEmpty($data['note']);

        // The editing teacher sees every group: no group filter, so the answers are given.
        $data = $this->data($this->teacher, 'get_feedback_analysis', $args);
        $this->assertSame(2, $data['responses']);
        $this->assertSame([1, 1], array_column($data['questions'][0]['options'], 'count'));
        $this->assertNull($data['note']);

        // A second response in group A reaches the minimum.
        $third = $generator->create_and_enrol($this->course, 'student', ['firstname' => 'Ana']);
        $generator->create_group_member(['groupid' => $this->groupa->id, 'userid' => $third->id]);
        $this->respond($feedback, $item, $third, '1');
        $data = $this->data($this->tutor, 'get_feedback_analysis', $args);
        $this->assertSame(2, $data['responses']);
        $this->assertSame([2, 0], array_column($data['questions'][0]['options'], 'count'));
        $this->assertNull($data['note']);

        // A feedback that is not anonymous has no minimum.
        [$named] = $results['Named'];
        $data = $this->data($this->tutor, 'get_feedback_analysis', ['feedback_id' => (int) $named->cmid]);
        $this->assertFalse($data['anonymous']);
        $this->assertSame(1, $data['responses']);
        $this->assertSame([1, 0], array_column($data['questions'][0]['options'], 'count'));
    }

    /**
     * Finding 2: course and category totals stay out of the grade history without moodle/grade:viewhidden.
     */
    public function test_grade_history_leaves_out_totals_without_viewhidden(): void {
        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $this->course->id, 'name' => 'Essay',
            'grade' => 10]);
        $item = \grade_item::fetch(['itemtype' => 'mod', 'itemmodule' => 'assign', 'iteminstance' => $assign->id,
            'courseid' => $this->course->id]);
        $item->update_final_grade($this->student->id, 7, 'test');
        $courseitem = \grade_item::fetch_course_item($this->course->id);
        $courseitem->update_final_grade($this->student->id, 70, 'test');
        $args = ['course_id' => (int) $this->course->id, 'limit' => 50];

        // The editing teacher may see hidden grades: the course total comes out.
        $ids = array_column($this->data($this->teacher, 'get_grade_history', $args)['changes'], 'item_id');
        $this->assertContains((int) $courseitem->id, $ids);
        $this->assertContains((int) $item->id, $ids);

        // The tutor may see hidden grades too, until the capability is taken away.
        $this->assertContains(
            (int) $courseitem->id,
            array_column($this->data($this->tutor, 'get_grade_history', $args)['changes'], 'item_id')
        );
        $this->prohibit('moodle/grade:viewhidden');
        $ids = array_column($this->data($this->tutor, 'get_grade_history', $args)['changes'], 'item_id');
        $this->assertNotContains((int) $courseitem->id, $ids);
        $this->assertContains((int) $item->id, $ids);
    }

    /**
     * Finding 7: with more learners than one IN list holds, the history is read in chunks and keeps its order.
     */
    public function test_grade_history_reads_learners_in_chunks_and_keeps_the_order(): void {
        global $DB;
        $generator = $this->getDataGenerator();
        $assign = $generator->create_module('assign', ['course' => $this->course->id, 'name' => 'Essay', 'grade' => 10]);
        $item = \grade_item::fetch(['itemtype' => 'mod', 'itemmodule' => 'assign', 'iteminstance' => $assign->id,
            'courseid' => $this->course->id]);
        // 505 more learners, so that the list of the course is cut into two chunks of 500.
        $role = (int) $DB->get_field('role', 'id', ['shortname' => 'student']);
        $users = [];
        for ($i = 0; $i < 505; $i++) {
            $user = $generator->create_user();
            $generator->enrol_user($user->id, $this->course->id, $role);
            $users[] = $user;
        }
        // One change for six learners spread over both chunks, each at a known time.
        $picked = [$users[0], $users[504], $users[250], $users[503], $users[1], $users[499]];
        $base = time() - 1000;
        foreach ($picked as $i => $user) {
            $item->update_final_grade($user->id, $i + 1, 'test');
            $DB->set_field('grade_grades_history', 'timemodified', $base + $i, ['userid' => $user->id]);
        }
        // The order a single query would give: newest first, then the highest id.
        $expected = array_map('intval', $DB->get_fieldset_sql(
            "SELECT h.userid
               FROM {grade_grades_history} h
               JOIN {grade_items} gi ON gi.id = h.itemid
              WHERE gi.courseid = :courseid
           ORDER BY h.timemodified DESC, h.id DESC",
            ['courseid' => $this->course->id]
        ));
        $this->assertGreaterThan(4, count($expected));
        $this->assertLessThanOrEqual(50, count($expected));
        $args = ['course_id' => (int) $this->course->id, 'limit' => 4];
        $first = $this->data($this->teacher, 'get_grade_history', $args);
        $this->assertSame(array_slice($expected, 0, 4), array_column($first['changes'], 'user_id'));
        $all = array_column($this->data(
            $this->teacher,
            'get_grade_history',
            ['course_id' => (int) $this->course->id, 'limit' => 50]
        )['changes'], 'user_id');
        $this->assertSame($expected, $all);
        // The second page continues where the first stopped.
        [, $grant] = \local_pluginiaconnect_mcp_fixture::grant(
            $this->teacher->id,
            'teacher',
            scope::max_for_profile('teacher'),
            ['resource' => urls::resource_for(urls::ENDPOINT_EXTENDED)]
        );
        $loaded = user_session::load($grant);
        $result = call_pipeline::run($grant, $loaded, 'get_grade_history', $args, \core\uuid::generate(), '192.0.2.7');
        $cursor = $result->envelope['meta']['next_cursor'];
        $this->assertNotNull($cursor);
        $second = $this->data($this->teacher, 'get_grade_history', $args + ['cursor' => $cursor]);
        $this->assertSame(array_slice($expected, 4, 4), array_column($second['changes'], 'user_id'));
    }

    /**
     * Findings 3 and 4: only databases that require approval, and groups by the group of the record.
     */
    public function test_pending_records_need_approval_and_follow_the_group_of_the_record(): void {
        global $DB;
        $generator = $this->getDataGenerator();
        $this->setAdminUser();
        $open = $generator->create_module('data', ['course' => $this->course->id, 'name' => 'Open', 'approval' => 0]);
        $moderated = $generator->create_module('data', ['course' => $this->course->id, 'name' => 'Moderated',
            'approval' => 1]);
        $this->setUser(null);
        $add = function (\stdClass $data, \stdClass $user, int $groupid) use ($DB): int {
            return (int) $DB->insert_record('data_records', (object) ['userid' => $user->id, 'groupid' => $groupid,
                'dataid' => $data->id, 'timecreated' => time(), 'timemodified' => time(), 'approved' => 0]);
        };
        // A database without approval: its records are not pending, whatever their flag.
        $add($open, $this->student, 0);
        $everyone = $add($moderated, $this->other, 0);
        $ingroupa = $add($moderated, $this->other, (int) $this->groupa->id);
        $ingroupb = $add($moderated, $this->student, (int) $this->groupb->id);
        $args = ['course_id' => (int) $this->course->id];

        $result = $this->data($this->teacher, 'list_pending_entries', $args);
        $this->assertSame(3, $result['total']);
        $this->assertSame(['Moderated'], array_values(array_unique(array_column($result['entries'], 'activity_name'))));
        $this->assertEqualsCanonicalizing([$everyone, $ingroupa, $ingroupb], array_column($result['entries'], 'entry_id'));

        // The tutor of group A: the records of "all participants" and of group A, whoever wrote them; not group B.
        $result = $this->data($this->tutor, 'list_pending_entries', $args);
        $this->assertEqualsCanonicalizing([$everyone, $ingroupa], array_column($result['entries'], 'entry_id'));
    }

    /**
     * Finding 5: roles shown follow $CFG->profileroles unless the caller may assign roles.
     */
    public function test_participant_profile_roles_follow_profileroles(): void {
        global $CFG, $DB;
        $context = \context_course::instance($this->course->id);
        $studentrole = (int) $DB->get_field('role', 'id', ['shortname' => 'student']);
        $teacherrole = (int) $DB->get_field('role', 'id', ['shortname' => 'teacher']);
        role_assign($teacherrole, $this->student->id, $context->id);
        $CFG->profileroles = (string) $studentrole;
        $args = ['course_id' => (int) $this->course->id, 'user_id' => (int) $this->student->id];
        $studentname = role_get_name($DB->get_record('role', ['id' => $studentrole]), $context);
        $teachername = role_get_name($DB->get_record('role', ['id' => $teacherrole]), $context);

        // The tutor cannot assign roles: only the roles of the site setting.
        $this->assertFalse(has_capability('moodle/role:assign', $context, $this->tutor));
        $this->assertSame([$studentname], $this->data($this->tutor, 'get_participant_profile', $args)['roles']);

        // The editing teacher may assign roles: every role they may view.
        $roles = $this->data($this->teacher, 'get_participant_profile', $args)['roles'];
        $this->assertContains($studentname, $roles);
        $this->assertContains($teachername, $roles);

        // No role in the setting: none for the tutor.
        $CFG->profileroles = '';
        $this->assertSame([], $this->data($this->tutor, 'get_participant_profile', $args)['roles']);
    }

    /**
     * Finding 6: members of a group are only enrolled users, suspended ones only for who sees them.
     */
    public function test_group_members_leave_out_suspended_and_unenrolled_users(): void {
        global $DB;
        // Sam's enrolment is suspended; a former participant is still in group A.
        $instance = $DB->get_record('enrol', ['courseid' => $this->course->id, 'enrol' => 'manual'], '*', MUST_EXIST);
        $DB->set_field('user_enrolments', 'status', ENROL_USER_SUSPENDED, ['enrolid' => $instance->id,
            'userid' => $this->student->id]);
        $former = $this->getDataGenerator()->create_user(['firstname' => 'Fred']);
        $DB->insert_record('groups_members', (object) ['groupid' => $this->groupa->id, 'userid' => $former->id,
            'timeadded' => time(), 'component' => '', 'itemid' => 0]);
        $args = ['course_id' => (int) $this->course->id];
        $members = $args + ['group_id' => (int) $this->groupa->id];

        // The editing teacher sees suspended users: Sam and the tutor, never the user who is not enrolled.
        $ids = array_column($this->data($this->teacher, 'list_course_groups', $members)['members'], 'user_id');
        $this->assertEqualsCanonicalizing([(int) $this->student->id, (int) $this->tutor->id], $ids);
        $groups = array_column($this->data($this->teacher, 'list_course_groups', $args)['groups'], null, 'name');
        $this->assertSame(2, $groups['Group A']['member_count']);

        // Without moodle/course:viewsuspendedusers, Sam is neither listed nor counted.
        $this->prohibit('moodle/course:viewsuspendedusers');
        $ids = array_column($this->data($this->tutor, 'list_course_groups', $members)['members'], 'user_id');
        $this->assertSame([(int) $this->tutor->id], $ids);
        $groups = array_column($this->data($this->tutor, 'list_course_groups', $args)['groups'], null, 'name');
        $this->assertSame(1, $groups['Group A']['member_count']);
    }
}
