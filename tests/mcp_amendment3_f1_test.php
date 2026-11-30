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
use local_pluginiaconnect\local\tool\read\get_ai_usage_report;
use local_pluginiaconnect\local\urls;
use local_pluginiaconnect\local\user_session;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/local/pluginiaconnect/tests/fixtures/mcp_fixture.php');
require_once($CFG->dirroot . '/local/pluginiaconnect/tests/fixtures/output_schema_check.php');

/**
 * The 16 tools of amendment 3, phase 1, built in the second batch, and the forum reads for students.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_pluginiaconnect\local\tool\read\list_course_insights
 * @covers     \local_pluginiaconnect\local\tool\read\get_ai_usage_report
 * @covers     \local_pluginiaconnect\local\tool\write\create_custom_report
 * @covers     \local_pluginiaconnect\local\tool\read\list_course_groups
 * @covers     \local_pluginiaconnect\local\tool\read\list_assignment_status
 * @covers     \local_pluginiaconnect\local\tool\read\get_gradebook_matrix
 * @covers     \local_pluginiaconnect\local\tool\read\get_course_completion_criteria
 * @covers     \local_pluginiaconnect\local\tool\read\list_my_calendar_events
 * @covers     \local_pluginiaconnect\local\tool\read\get_my_assignment_status
 * @covers     \local_pluginiaconnect\local\tool\read\list_my_quiz_attempts
 * @covers     \local_pluginiaconnect\local\tool\read\get_activity_content
 * @covers     \local_pluginiaconnect\local\tool\read\list_course_contacts
 * @covers     \local_pluginiaconnect\local\tool\read\search_glossary
 * @covers     \local_pluginiaconnect\local\tool\read\get_my_activity_results
 * @covers     \local_pluginiaconnect\local\tool\read\list_my_badges
 * @covers     \local_pluginiaconnect\local\tool\read\list_my_learning_plans
 * @covers     \local_pluginiaconnect\local\tool\own_grade
 */
final class mcp_amendment3_f1_test extends \advanced_testcase {
    /** @var array Tool => [minimum profile, scope, write] as amendment 3, C.1 to C.3, says. */
    private const TOOLS = [
        'list_course_insights' => ['teacher', 'reports.read', false],
        'get_ai_usage_report' => ['teacher', 'reports.read', false],
        'create_custom_report' => ['manager', 'reports.write', true],
        'list_course_groups' => ['teacher', 'participants.read', false],
        'list_assignment_status' => ['teacher', 'grades.read', false],
        'get_gradebook_matrix' => ['teacher', 'grades.read', false],
        'get_course_completion_criteria' => ['teacher', 'reports.read', false],
        'list_my_calendar_events' => ['student', 'courses.read', false],
        'get_my_assignment_status' => ['student', 'grades.read', false],
        'list_my_quiz_attempts' => ['student', 'grades.read', false],
        'get_activity_content' => ['student', 'courses.read', false],
        'list_course_contacts' => ['student', 'courses.read', false],
        'search_glossary' => ['student', 'courses.read', false],
        'get_my_activity_results' => ['student', 'grades.read', false],
        'list_my_badges' => ['student', 'profile', false],
        'list_my_learning_plans' => ['student', 'profile', false],
    ];

    /** @var string Hidden text that must never leave the site. */
    private const HIDDEN = '<span style="display:none">HIDDEN-INSTRUCTION</span>';

    /** @var \stdClass Course. */
    private \stdClass $course;
    /** @var \stdClass Editing teacher. */
    private \stdClass $teacher;
    /** @var \stdClass Student in group A. */
    private \stdClass $student;
    /** @var \stdClass Student in group B. */
    private \stdClass $other;
    /** @var \stdClass Group A. */
    private \stdClass $groupa;
    /** @var \stdClass Group B. */
    private \stdClass $groupb;

    /**
     * A course with a teacher, two students in two groups and every new tool switched on.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $this->course = $generator->create_course(['fullname' => 'Biology', 'groupmode' => SEPARATEGROUPS,
            'groupmodeforce' => 1, 'enablecompletion' => 1]);
        $this->teacher = $generator->create_and_enrol($this->course, 'editingteacher', ['firstname' => 'Tess']);
        $this->student = $generator->create_and_enrol($this->course, 'student', ['firstname' => 'Sam']);
        $this->other = $generator->create_and_enrol($this->course, 'student', ['firstname' => 'Olga']);
        $this->groupa = $generator->create_group(['courseid' => (int) $this->course->id, 'name' => 'Group A']);
        $this->groupb = $generator->create_group(['courseid' => (int) $this->course->id, 'name' => 'Group B']);
        $generator->create_group_member(['groupid' => $this->groupa->id, 'userid' => $this->student->id]);
        $generator->create_group_member(['groupid' => $this->groupb->id, 'userid' => $this->other->id]);
        \local_pluginiaconnect_mcp_fixture::enable();
        $tools = array_merge(array_keys(self::TOOLS), ['list_course_forums', 'list_forum_discussions', 'get_forum_discussion']);
        foreach ($tools as $tool) {
            foreach (['student', 'teacher', 'manager', 'admin'] as $profile) {
                set_config("tool_{$tool}_{$profile}", 1, 'local_pluginiaconnect');
            }
        }
    }

    /**
     * Runs a tool through the pipeline on a fresh connection with every scope of the profile.
     *
     * @param \stdClass $user User.
     * @param string $tool Tool.
     * @param array $args Arguments.
     * @param string $profile Profile.
     * @param mixed $grant Grant to reuse.
     * @return array [pipeline result, grant]
     */
    private function run_tool(\stdClass $user, string $tool, array $args, string $profile, $grant = null): array {
        if ($grant === null) {
            [, $grant] = \local_pluginiaconnect_mcp_fixture::grant($user->id, $profile, scope::max_for_profile($profile));
        }
        $loaded = user_session::load($grant);
        $result = call_pipeline::run($grant, $loaded, $tool, $args, \core\uuid::generate(), '192.0.2.7');
        \local_pluginiaconnect_output_schema_check::assert_valid($tool, $result->envelope);
        $this->assertStringNotContainsString('HIDDEN-INSTRUCTION', json_encode($result->envelope), $tool);
        return [$result, $grant];
    }

    /**
     * Data of a call that must succeed.
     *
     * @param \stdClass $user User.
     * @param string $tool Tool.
     * @param array $args Arguments.
     * @param string $profile Profile.
     * @return array
     */
    private function data(\stdClass $user, string $tool, array $args, string $profile): array {
        [$result] = $this->run_tool($user, $tool, $args, $profile);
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
     * @return string
     */
    private function code(\stdClass $user, string $tool, array $args, string $profile): string {
        [$result] = $this->run_tool($user, $tool, $args, $profile);
        $this->assertTrue($result->iserror, "{$tool} should have failed: " . json_encode($result->envelope));
        return (string) $result->error_code();
    }

    public function test_tools_have_the_profile_and_scope_of_the_amendment_and_start_off(): void {
        foreach (self::TOOLS as $tool => [$profile, $scopename, $write]) {
            $class = tool_registry::is_base($tool) ? tool_registry::base()[$tool] : null;
            $this->assertNotNull($class, $tool);
            $requirement = $class::requirement();
            $this->assertSame($profile, $requirement->profile, $tool);
            $this->assertSame($scopename, $requirement->scope, $tool);
            $this->assertSame($write, $requirement->write, $tool);
            $this->assertNotContains($tool, site_policy::ORIGINAL_READS, $tool);
            unset_config("tool_{$tool}_admin", 'local_pluginiaconnect');
            $this->assertFalse(site_policy::is_tool_enabled($tool, 'admin'), "{$tool} starts off (D23)");
        }
        // The new write scope belongs to the reports area and to managers; forum reads are open to students.
        $this->assertSame('reports', scope::area_of('reports.write'));
        $this->assertTrue(scope::is_write('reports.write'));
        $this->assertSame('manager', scope::minimum_profile('reports.write'));
        $this->assertSame('student', scope::minimum_profile('forums.read'));
        $this->assertSame('teacher', scope::minimum_profile('forums.write'));
        foreach (['list_course_forums', 'list_forum_discussions', 'get_forum_discussion'] as $tool) {
            $this->assertSame('student', tool_registry::get($tool)::requirement()->profile, $tool);
        }
        foreach (['post_forum_discussion', 'reply_to_forum_post'] as $tool) {
            $this->assertSame('teacher', tool_registry::get($tool)::requirement()->profile, $tool);
        }
        // What the sixth and seventh batches built (part E included) is only in the extended connection (D31); the role
        // assignment of C.5 is not built (D29 c).
        $this->assertFalse(tool_registry::is_base('assign_course_role'));
        $extended = ['approve_data_export_request', 'deny_data_request', 'award_badge', 'list_my_conversations',
            'read_my_conversation', 'reply_my_conversation', 'send_message_to_cohort'];
        foreach ($extended as $built) {
            $this->assertSame(urls::ENDPOINT_EXTENDED, tool_registry::endpoint_of(tool_registry::base()[$built]), $built);
        }
    }

    public function test_a_student_connection_sees_the_student_tools_and_the_forum_reads_only(): void {
        $usable = array_keys(site_policy::usable_tools('student', scope::max_for_profile('student')));
        foreach (self::TOOLS as $tool => [$profile]) {
            $this->assertSame($profile === 'student', in_array($tool, $usable, true), $tool);
        }
        foreach (['list_course_forums', 'list_forum_discussions', 'get_forum_discussion'] as $tool) {
            $this->assertContains($tool, $usable);
        }
        $this->assertNotContains('post_forum_discussion', $usable);
        $this->assertNotContains('reply_to_forum_post', $usable);
    }

    public function test_teacher_reads_of_groups_assignments_gradebook_and_completion(): void {
        $generator = $this->getDataGenerator();
        $data = $this->data($this->teacher, 'list_course_groups', ['course_id' => (int) $this->course->id], 'teacher');
        $this->assertEqualsCanonicalizing(['Group A', 'Group B'], array_column($data['groups'], 'name'));
        $this->assertSame([1, 1], array_column($data['groups'], 'member_count'));
        $members = $this->data($this->teacher, 'list_course_groups', ['course_id' => (int) $this->course->id,
            'group_id' => (int) $this->groupa->id], 'teacher');
        $this->assertSame([(int) $this->student->id], array_column($members['members'], 'user_id'));

        // A teacher without access to all groups only sees their own groups.
        $plain = $generator->create_and_enrol($this->course, 'teacher', ['firstname' => 'Nora']);
        $generator->create_group_member(['groupid' => $this->groupb->id, 'userid' => $plain->id]);
        $data = $this->data($plain, 'list_course_groups', ['course_id' => (int) $this->course->id], 'teacher');
        $this->assertSame(['Group B'], array_column($data['groups'], 'name'));
        $this->assertSame('not_found', $this->code($plain, 'list_course_groups', ['course_id' => (int) $this->course->id,
            'group_id' => (int) $this->groupa->id], 'teacher'));

        $assign = $generator->create_module('assign', ['course' => (int) $this->course->id, 'name' => 'Essay',
            'assignsubmission_onlinetext_enabled' => 1, 'duedate' => time() + DAYSECS]);
        $status = $this->data($this->teacher, 'list_assignment_status', ['assignment_id' => $assign->cmid], 'teacher');
        $this->assertSame(2, $status['total']);
        $this->assertSame(['none', 'none'], array_column($status['students'], 'submission_status'));
        $status = $this->data($plain, 'list_assignment_status', ['assignment_id' => $assign->cmid], 'teacher');
        $this->assertSame(
            [(int) $this->other->id],
            array_map(fn($s) => $s['student']['user_id'], $status['students']),
            'Separate groups apply'
        );
        // A student cannot even hold a teacher connection.
        $this->assertSame('profile_not_allowed', $this->code(
            $this->student,
            'list_assignment_status',
            ['assignment_id' => (int) $assign->cmid],
            'teacher'
        ));

        $item = $generator->create_grade_item(['courseid' => (int) $this->course->id, 'itemname' => 'Lab', 'grademax' => 10]);
        $hidden = $generator->create_grade_item(['courseid' => (int) $this->course->id, 'itemname' => 'Secret', 'hidden' => 1]);
        $gradeitem = \grade_item::fetch(['id' => $item->id]);
        $gradeitem->update_final_grade($this->student->id, 7, 'test');
        $matrix = $this->data($this->teacher, 'get_gradebook_matrix', ['course_id' => (int) $this->course->id], 'teacher');
        $this->assertContains('Lab', array_column($matrix['items'], 'name'));
        $this->assertSame(2, $matrix['total']);
        $row = array_values(array_filter($matrix['students'], fn($s) => $s['user_id'] === (int) $this->student->id))[0];
        $cell = array_values(array_filter($row['grades'], fn($g) => $g['item_id'] === (int) $item->id))[0];
        $this->assertSame('7.00', $cell['grade']);
        // The editing teacher may see hidden grades; a role without moodle/grade:viewhidden does not see the item.
        $this->assertContains('Secret', array_column($matrix['items'], 'name'));
        $roleid = (int) array_key_first(get_archetype_roles('editingteacher'));
        assign_capability('moodle/grade:viewhidden', CAP_PROHIBIT, $roleid, \context_course::instance((int) $this->course->id));
        $matrix = $this->data($this->teacher, 'get_gradebook_matrix', ['course_id' => (int) $this->course->id], 'teacher');
        $this->assertNotContains('Secret', array_column($matrix['items'], 'name'));
        $this->assertNotNull($hidden);

        $criteria = $this->data(
            $this->teacher,
            'get_course_completion_criteria',
            ['course_id' => (int) $this->course->id],
            'teacher'
        );
        $this->assertTrue($criteria['completion_enabled']);
        $this->assertSame([], $criteria['criteria']);
        $this->assertSame('all', $criteria['aggregation']);
    }

    public function test_insights_and_ai_usage(): void {
        set_config('enableanalytics', 1);
        $data = $this->data($this->teacher, 'list_course_insights', ['course_id' => (int) $this->course->id], 'teacher');
        $this->assertSame([], $data['insights'], 'No model has predictions in a new course');
        set_config('enableanalytics', 0);
        $this->assertSame('conflict', $this->code(
            $this->teacher,
            'list_course_insights',
            ['course_id' => (int) $this->course->id],
            'teacher'
        ));
        $this->assertSame('profile_not_allowed', $this->code(
            $this->student,
            'list_course_insights',
            ['course_id' => (int) $this->course->id],
            'teacher'
        ));

        $args = ['course_id' => (int) $this->course->id, 'from' => gmdate('Y-m-d\TH:i:s\Z', time() - 10 * DAYSECS),
            'to' => gmdate('Y-m-d\TH:i:s\Z', time() + 60)];
        if (!get_ai_usage_report::available()) {
            // Moodle 4.5: the tool is neither listed nor run (D27).
            $this->assertNull(tool_registry::get('get_ai_usage_report'));
            [$result] = $this->run_tool($this->teacher, 'get_ai_usage_report', $args, 'teacher');
            $this->assertTrue($result->iserror);
            return;
        }
        global $DB;
        $context = \context_course::instance((int) $this->course->id);
        $actionid = 0;
        foreach ([[$this->student, 1, 10], [$this->other, 1, 20], [$this->other, 0, 5]] as [$user, $success, $tokens]) {
            $DB->insert_record('ai_action_register', (object) ['actionname' => 'generate_text', 'actionid' => ++$actionid,
                'success' => $success, 'userid' => $user->id, 'contextid' => $context->id, 'provider' => 'aiprovider_openai',
                'errormessage' => self::HIDDEN, 'timecreated' => time() - HOURSECS, 'prompttokens' => $tokens,
                'completiontokens' => 1, 'courseid' => (int) $this->course->id]);
        }
        $DB->insert_record('ai_action_register', (object) ['actionname' => 'generate_text', 'actionid' => ++$actionid,
            'success' => 1, 'userid' => $this->student->id, 'contextid' => $context->id, 'provider' => 'aiprovider_azureai',
            'timecreated' => time() - HOURSECS, 'prompttokens' => 1, 'completiontokens' => 1,
            'courseid' => (int) $this->course->id]);
        $usage = $this->data($this->teacher, 'get_ai_usage_report', $args, 'teacher');
        $this->assertSame(
            ['aiprovider_azureai', 'aiprovider_openai'],
            array_column($usage['usage'], 'provider'),
            'One row per action and provider'
        );
        $usage['usage'] = array_values(array_filter($usage['usage'], fn($u) => $u['provider'] === 'aiprovider_openai'));
        $this->assertSame(3, $usage['usage'][0]['requests']);
        $this->assertSame(2, $usage['usage'][0]['successful']);
        $this->assertSame(35, $usage['usage'][0]['prompt_tokens']);
        // A teacher of group B only counts group B.
        $plain = $this->getDataGenerator()->create_and_enrol($this->course, 'teacher');
        $this->getDataGenerator()->create_group_member(['groupid' => $this->groupb->id, 'userid' => $plain->id]);
        assign_capability('report/aiusage:view', CAP_ALLOW, (int) array_key_first(get_archetype_roles('teacher')), $context);
        $usage = $this->data($plain, 'get_ai_usage_report', $args, 'teacher');
        $this->assertSame(['aiprovider_openai'], array_column($usage['usage'], 'provider'));
        $this->assertSame(2, $usage['usage'][0]['requests']);
    }

    public function test_create_custom_report_is_two_step_and_only_adds(): void {
        global $DB;
        set_config('enablecustomreports', 1);
        $admin = get_admin();
        $before = $DB->count_records('reportbuilder_report');
        $args = ['name' => 'New users ' . self::HIDDEN, 'source' => 'users', 'columns' => ['user:fullname', 'user:email']];
        [$first, $grant] = $this->run_tool($admin, 'create_custom_report', $args, 'admin');
        $this->assertSame(
            'confirmation_required',
            $first->envelope['status'],
            json_encode($first->envelope['error'] ?? null)
        );
        $this->assertSame($before, $DB->count_records('reportbuilder_report'), 'Nothing is created on the first call');
        [$second] = $this->run_tool(
            $admin,
            'create_custom_report',
            $args + ['confirm_token' => $first->envelope['data']['confirm_token']],
            'admin',
            $grant
        );
        $this->assertSame('ok', $second->envelope['status'], json_encode($second->envelope['error'] ?? null));
        $id = $second->envelope['data']['report_id'];
        $this->assertSame($before + 1, $DB->count_records('reportbuilder_report'));
        $this->assertSame(2, $DB->count_records('reportbuilder_column', ['reportid' => $id]));
        $this->assertSame(0, $DB->count_records('reportbuilder_audience', ['reportid' => $id]));
        $this->assertSame(0, $DB->count_records('reportbuilder_schedule', ['reportid' => $id]));
        $this->assertSame(0, $DB->count_records('reportbuilder_filter', ['reportid' => $id]));
        $this->assertStringNotContainsString('<', (string) $DB->get_field('reportbuilder_report', 'name', ['id' => $id]));

        // A column the source does not offer, or a source outside the closed list, is refused before anything exists.
        $this->assertSame('validation_error', $this->code(
            $admin,
            'create_custom_report',
            ['name' => 'X', 'source' => 'users', 'columns' => ['course:fullname']],
            'admin'
        ));
        $this->assertSame('validation_error', $this->code(
            $admin,
            'create_custom_report',
            ['name' => 'X', 'source' => 'messages', 'columns' => ['user:fullname']],
            'admin'
        ));
        $this->assertSame($before + 1, $DB->count_records('reportbuilder_report'));
        // A teacher may not create reports.
        $this->assertNotSame('confirmation_required', $this->run_tool(
            $this->teacher,
            'create_custom_report',
            $args,
            'teacher'
        )[0]->envelope['status']);
    }

    public function test_student_reads_of_content_calendar_glossary_and_contacts(): void {
        global $CFG;
        $generator = $this->getDataGenerator();
        $page = $generator->create_module('page', ['course' => (int) $this->course->id,
            'content' => 'Cells divide.' . self::HIDDEN]);
        $data = $this->data($this->student, 'get_activity_content', ['activity_id' => $page->cmid], 'student');
        $this->assertSame('Cells divide.', trim($data['text']));
        $url = $generator->create_module('url', ['course' => (int) $this->course->id,
            'externalurl' => 'https://example.org/path?token=secret']);
        $data = $this->data($this->student, 'get_activity_content', ['activity_id' => $url->cmid], 'student');
        $this->assertSame('example.org', $data['external_host']);
        $this->assertStringNotContainsString('secret', json_encode($data));
        $hiddenpage = $generator->create_module('page', ['course' => (int) $this->course->id, 'visible' => 0]);
        $this->assertSame('not_found', $this->code(
            $this->student,
            'get_activity_content',
            ['activity_id' => $hiddenpage->cmid],
            'student'
        ));
        $book = $generator->create_module('book', ['course' => (int) $this->course->id]);
        $bookgen = $generator->get_plugin_generator('mod_book');
        $bookgen->create_chapter(['bookid' => $book->id, 'title' => 'One', 'content' => 'First', 'pagenum' => 1]);
        $secret = $bookgen->create_chapter(['bookid' => $book->id, 'title' => 'Two', 'content' => 'Hidden', 'hidden' => 1,
            'pagenum' => 2]);
        $bookgen->create_chapter(['bookid' => $book->id, 'title' => 'Two dot one', 'content' => 'Under hidden',
            'subchapter' => 1, 'pagenum' => 3]);
        $data = $this->data($this->student, 'get_activity_content', ['activity_id' => $book->cmid], 'student');
        $this->assertSame(['One'], array_column($data['chapters'], 'title'));
        $this->assertSame('not_found', $this->code(
            $this->student,
            'get_activity_content',
            ['activity_id' => $book->cmid, 'chapter_id' => $secret->id],
            'student'
        ));

        $glossary = $generator->create_module('glossary', ['course' => (int) $this->course->id]);
        $gg = $generator->get_plugin_generator('mod_glossary');
        $gg->create_content($glossary, ['concept' => 'Mitosis', 'definition' => 'Cell division', 'approved' => 1]);
        $gg->create_content($glossary, ['concept' => 'Meiosis', 'definition' => 'Pending', 'approved' => 0,
            'userid' => $this->other->id]);
        $data = $this->data($this->student, 'search_glossary', ['glossary_id' => $glossary->cmid], 'student');
        $this->assertSame(['Mitosis'], array_column($data['entries'], 'concept'));
        $data = $this->data(
            $this->student,
            'search_glossary',
            ['glossary_id' => $glossary->cmid, 'search' => 'division'],
            'student'
        );
        $this->assertCount(1, $data['entries']);

        $this->setUser($this->teacher);
        $event = (object) ['name' => 'Field trip', 'courseid' => (int) $this->course->id, 'groupid' => 0, 'userid' => 0,
            'modulename' => '', 'instance' => 0, 'eventtype' => 'course', 'timestart' => time() + DAYSECS, 'timeduration' => 0];
        require_once($CFG->dirroot . '/calendar/lib.php');
        $mine = clone $event;
        \calendar_event::create($event, false);
        $mine->name = 'Olga private';
        $mine->courseid = 0;
        $mine->userid = $this->other->id;
        $mine->eventtype = 'user';
        \calendar_event::create($mine, false);
        $this->setUser(null);
        $range = ['from' => gmdate('Y-m-d\TH:i:s\Z', time()), 'to' => gmdate('Y-m-d\TH:i:s\Z', time() + 5 * DAYSECS)];
        $data = $this->data($this->student, 'list_my_calendar_events', $range, 'student');
        $names = array_column($data['events'], 'name');
        $this->assertContains('Field trip', $names);
        $this->assertNotContains('Olga private', $names);
        $this->assertSame('limit_exceeded', $this->code(
            $this->student,
            'list_my_calendar_events',
            ['from' => $range['from'], 'to' => gmdate('Y-m-d\TH:i:s\Z', time() + 90 * DAYSECS)],
            'student'
        ));

        set_config('coursecontact', (string) array_key_first(get_archetype_roles('editingteacher')));
        $data = $this->data($this->student, 'list_course_contacts', ['course_id' => (int) $this->course->id], 'student');
        $this->assertSame([(int) $this->teacher->id], array_column($data['contacts'], 'user_id'));
        $this->assertStringNotContainsString('@', json_encode($data['contacts']));
    }

    public function test_student_reads_of_own_results(): void {
        $generator = $this->getDataGenerator();
        $assign = $generator->create_module('assign', ['course' => (int) $this->course->id, 'duedate' => time() + DAYSECS]);
        $data = $this->data($this->student, 'get_my_assignment_status', ['assignment_id' => $assign->cmid], 'student');
        $this->assertSame('none', $data['submission_status']);
        $this->assertNull($data['grade']);
        $this->assertNotNull($data['due_date']);

        $quiz = $generator->create_module('quiz', ['course' => (int) $this->course->id]);
        $data = $this->data($this->student, 'list_my_quiz_attempts', ['quiz_id' => $quiz->cmid], 'student');
        $this->assertSame([], $data['attempts']);
        $this->assertArrayNotHasKey('questions', $data);

        $lesson = $generator->create_module('lesson', ['course' => (int) $this->course->id]);
        $data = $this->data($this->student, 'get_my_activity_results', ['activity_id' => $lesson->cmid], 'student');
        $this->assertSame(0, $data['attempt_count']);
        $this->assertSame('validation_error', $this->code(
            $this->student,
            'get_my_activity_results',
            ['activity_id' => $quiz->cmid],
            'student'
        ));

        set_config('enablebadges', 1);
        $data = $this->data($this->student, 'list_my_badges', [], 'student');
        $this->assertSame([], $data['badges']);
        set_config('enabled', 1, 'core_competency');
        $data = $this->data($this->student, 'list_my_learning_plans', [], 'student');
        $this->assertSame([], $data['plans']);
        set_config('enabled', 0, 'core_competency');
        $this->assertSame('conflict', $this->code($this->student, 'list_my_learning_plans', [], 'student'));
    }

    public function test_calendar_shows_the_user_override_of_a_quiz(): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/quiz/locallib.php');
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => (int) $this->course->id,
            'timeclose' => time() + 2 * DAYSECS]);
        $this->setAdminUser();
        \mod_quiz\quiz_settings::create((int) $quiz->id)->get_override_manager()->save_override([
            'userid' => (int) $this->student->id, 'timeclose' => time() + 3 * DAYSECS,
        ]);
        $this->setUser(null);
        // Core keeps the override event without course and with the student's id.
        $this->assertTrue($DB->record_exists('event', ['modulename' => 'quiz', 'instance' => $quiz->id, 'courseid' => 0,
            'userid' => $this->student->id]));
        $range = ['from' => gmdate('Y-m-d\TH:i:s\Z', time()), 'to' => gmdate('Y-m-d\TH:i:s\Z', time() + 5 * DAYSECS)];
        $data = $this->data($this->student, 'list_my_calendar_events', $range, 'student');
        $quizevents = array_values(array_filter($data['events'], fn($e) => $e['activity_type'] === 'quiz'));
        $this->assertCount(1, $quizevents, json_encode($data['events']));
        $this->assertSame((int) $this->course->id, $quizevents[0]['course_id']);
        $this->assertSame(gmdate('Y-m-d\TH', time() + 3 * DAYSECS), substr($quizevents[0]['start'], 0, 13));
        // Another student sees the general date, never the override.
        $data = $this->data($this->other, 'list_my_calendar_events', $range, 'student');
        $quizevents = array_values(array_filter($data['events'], fn($e) => $e['activity_type'] === 'quiz'));
        $this->assertCount(1, $quizevents);
        $this->assertSame(gmdate('Y-m-d\TH', time() + 2 * DAYSECS), substr($quizevents[0]['start'], 0, 13));
    }

    public function test_quiz_marks_follow_the_review_options_and_never_carry_answers(): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/quiz/locallib.php');
        $generator = $this->getDataGenerator();
        $quiz = $generator->create_module('quiz', ['course' => (int) $this->course->id, 'sumgrades' => 1, 'grade' => 10]);
        $questions = $generator->get_plugin_generator('core_question');
        $category = $questions->create_question_category();
        $question = $questions->create_question('truefalse', null, ['category' => $category->id,
            'questiontext' => 'The cell is the unit of life.']);
        quiz_add_quiz_question($question->id, $quiz);
        $quizgen = $generator->get_plugin_generator('mod_quiz');
        // The core starts the attempt for the current user.
        $this->setUser($this->student);
        $attempt = $quizgen->create_attempt($quiz->id, $this->student->id);
        $quizgen->submit_responses($attempt->id, [1 => 'True'], false, true);
        $this->setUser(null);
        $data = $this->data($this->student, 'list_my_quiz_attempts', ['quiz_id' => (int) $quiz->cmid], 'student');
        $this->assertCount(1, $data['attempts']);
        $this->assertSame('finished', $data['attempts'][0]['state']);
        $this->assertNotNull($data['attempts'][0]['grade'], 'Marks are shown with the default review options');
        $this->assertStringNotContainsString('unit of life', json_encode($data));
        $this->assertStringNotContainsString('True', json_encode($data));
        // Review options that hide the marks hide them here too.
        $DB->set_field('quiz', 'reviewmarks', 0, ['id' => $quiz->id]);
        \cache_helper::purge_all();
        $data = $this->data($this->student, 'list_my_quiz_attempts', ['quiz_id' => (int) $quiz->cmid], 'student');
        $this->assertNull($data['attempts'][0]['grade']);
    }

    public function test_students_read_forums_with_the_rules_of_core(): void {
        $generator = $this->getDataGenerator();
        $forum = $generator->create_module('forum', ['course' => (int) $this->course->id, 'groupmode' => SEPARATEGROUPS]);
        $fg = $generator->get_plugin_generator('mod_forum');
        $mine = $fg->create_discussion(['course' => (int) $this->course->id, 'forum' => $forum->id, 'userid' => $this->student->id,
            'groupid' => $this->groupa->id, 'name' => 'Group A topic']);
        $theirs = $fg->create_discussion(['course' => (int) $this->course->id, 'forum' => $forum->id, 'userid' => $this->other->id,
            'groupid' => $this->groupb->id, 'name' => 'Group B topic']);
        $data = $this->data($this->student, 'list_forum_discussions', ['forum_id' => (int) $forum->cmid], 'student');
        $this->assertSame(['Group A topic'], array_column($data['discussions'], 'subject_user_content'));
        $forums = $this->data($this->student, 'list_course_forums', ['course_id' => (int) $this->course->id], 'student');
        $counts = array_column($forums['forums'], 'discussions', 'forum_id');
        $this->assertSame(1, $counts[(int) $forum->cmid], 'Discussions of other groups are not counted');
        $this->assertSame('not_found', $this->code(
            $this->student,
            'get_forum_discussion',
            ['discussion_id' => (int) $theirs->id],
            'student'
        ));
        $this->assertNotEmpty($this->data(
            $this->student,
            'get_forum_discussion',
            ['discussion_id' => (int) $mine->id],
            'student'
        )['posts']);
        $this->resetDebugging();

        // Q and A: a student who has not posted sees the question but not the answers of others.
        $qanda = $generator->create_module('forum', ['course' => (int) $this->course->id, 'type' => 'qanda']);
        $question = $fg->create_discussion(['course' => (int) $this->course->id, 'forum' => $qanda->id,
            'userid' => $this->teacher->id, 'name' => 'Question']);
        $fg->create_post(['discussion' => $question->id, 'parent' => $question->firstpost, 'userid' => $this->other->id,
            'message' => 'Answer of Olga']);
        $posts = $this->data(
            $this->student,
            'get_forum_discussion',
            ['discussion_id' => (int) $question->id],
            'student'
        )['posts'];
        $this->resetDebugging();
        $this->assertStringNotContainsString('Answer of Olga', json_encode($posts));
        $fg->create_post(['discussion' => $question->id, 'parent' => $question->firstpost, 'userid' => $this->student->id,
            'message' => 'Answer of Sam', 'created' => time(), 'modified' => time()]);
        $posts = $this->data($this->student, 'get_forum_discussion', ['discussion_id' => (int) $question->id], 'student')['posts'];
        $this->resetDebugging();
        $this->assertStringNotContainsString('Answer of Olga', json_encode($posts), 'Still within the editing time');
        $this->assertStringContainsString('Answer of Sam', json_encode($posts));

        // Students cannot post.
        [$result] = $this->run_tool($this->student, 'reply_to_forum_post', ['post_id' => (int) $question->firstpost,
            'message' => 'Hi'], 'student');
        $this->assertTrue($result->iserror);
    }
}
