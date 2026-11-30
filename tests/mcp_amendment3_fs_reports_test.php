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

#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\read\get_lesson_attempts_overview::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\read\get_scorm_attempts_report::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\read\get_workshop_overview::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\read\get_feedback_analysis::class)]
/**
 * Activity reports of the teacher, amendment 3, C.4, fourth batch, built for the extended connection (D31).
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 *
 * @covers     \local_pluginiaconnect\local\tool\read\get_lesson_attempts_overview
 * @covers     \local_pluginiaconnect\local\tool\read\get_scorm_attempts_report
 * @covers     \local_pluginiaconnect\local\tool\read\get_workshop_overview
 * @covers     \local_pluginiaconnect\local\tool\read\get_feedback_analysis
 */
final class mcp_amendment3_fs_reports_test extends \advanced_testcase {
    /** @var array Tool => [minimum profile, scope, id argument] as amendment 3, C.4, says. */
    private const TOOLS = [
        'get_lesson_attempts_overview' => ['teacher', 'reports.read', 'lesson_id'],
        'get_scorm_attempts_report' => ['teacher', 'reports.read', 'scorm_id'],
        'get_workshop_overview' => ['teacher', 'reports.read', 'workshop_id'],
        'get_feedback_analysis' => ['teacher', 'reports.read', 'feedback_id'],
    ];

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
        foreach (['SECRET-', 'HIDDEN-INSTRUCTION'] as $absent) {
            $this->assertStringNotContainsString($absent, json_encode($result->envelope), $tool);
        }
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
     * The common denials: another course, a student connection and the base endpoint.
     *
     * @param string $tool Tool.
     * @param array $args Arguments that work for the teacher.
     * @param string $capability Capability that, prohibited for the tutor, denies the call.
     * @param int $cmid Course module.
     */
    private function assert_denials(string $tool, array $args, string $capability, int $cmid): void {
        global $DB;
        $generator = $this->getDataGenerator();
        $othercourse = $generator->create_course();
        $teacher2 = $generator->create_and_enrol($othercourse, 'editingteacher');
        $this->assertContains($this->code($teacher2, $tool, $args), ['permission_denied', 'not_found'], $tool);
        $this->assertNotSame('', $this->code($this->student, $tool, $args, 'student'), $tool);
        $this->assertSame('not_found', $this->code($this->teacher, $tool, $args, 'teacher', urls::ENDPOINT_BASE), $tool);
        $role = $DB->get_field('role', 'id', ['shortname' => 'teacher']);
        assign_capability($capability, CAP_PROHIBIT, $role, \context_module::instance($cmid)->id, true);
        $this->assertSame('permission_denied', $this->code($this->tutor, $tool, $args), $tool);
    }

    /**
     * The tools are of the extended connection, with the profile and scope of C.4, and start off.
     */
    public function test_tools_belong_to_the_extended_connection_and_start_off(): void {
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
            $this->assertArrayNotHasKey($tool, tool_registry::all_for_endpoint(urls::ENDPOINT_BASE));
        }
    }

    /**
     * The lesson overview gives grades from the grades table, applies groups and never reads the answers.
     */
    public function test_lesson_attempts_overview(): void {
        global $DB;
        $this->setAdminUser();
        $lesson = $this->getDataGenerator()->create_module('lesson', ['course' => $this->course->id, 'name' => 'Cells']);
        $this->setUser(null);
        foreach ([[$this->student, 40], [$this->student, 90], [$this->other, 55]] as $i => [$user, $grade]) {
            $DB->insert_record('lesson_grades', (object) ['lessonid' => $lesson->id, 'userid' => $user->id,
                'grade' => $grade, 'late' => 0, 'completed' => 1000 + $i]);
        }
        $args = ['lesson_id' => (int) $lesson->cmid];
        $data = $this->data($this->teacher, 'get_lesson_attempts_overview', $args);
        $rows = array_column($data['participants'], null, 'user_id');
        $this->assertSame(2, $rows[(int) $this->student->id]['attempts']);
        $this->assertEquals(90, $rows[(int) $this->student->id]['best_grade_percent']);
        $this->assertEquals(90, $rows[(int) $this->student->id]['last_grade_percent']);
        $this->assertSame(1, $rows[(int) $this->other->id]['attempts']);
        // Separate groups: the tutor of group A only sees Sam.
        $data = $this->data($this->tutor, 'get_lesson_attempts_overview', $args);
        $this->assertSame([(int) $this->student->id], array_column($data['participants'], 'user_id'));
        $data = $this->data($this->teacher, 'get_lesson_attempts_overview', $args + ['limit' => 1]);
        $this->assertCount(1, $data['participants']);
        $this->assertNotNull($this->run_tool($this->teacher, 'get_lesson_attempts_overview', $args + ['limit' => 1])
            ->envelope['meta']['next_cursor']);
        $this->assert_denials('get_lesson_attempts_overview', $args, 'mod/lesson:viewreports', (int) $lesson->cmid);
    }

    /**
     * The SCORM report counts attempts per participant and applies groups.
     */
    public function test_scorm_attempts_report(): void {
        $this->setAdminUser();
        $scorm = $this->getDataGenerator()->create_module('scorm', ['course' => $this->course->id, 'name' => 'Package']);
        $this->setUser(null);
        $args = ['scorm_id' => (int) $scorm->cmid];
        $data = $this->data($this->teacher, 'get_scorm_attempts_report', $args);
        // Like the core report: everyone who may track, students and the non-editing teacher.
        $ids = array_column($data['participants'], 'user_id');
        $this->assertContains((int) $this->student->id, $ids);
        $this->assertContains((int) $this->other->id, $ids);
        foreach ($data['participants'] as $row) {
            $this->assertSame(0, $row['attempts']);
            $this->assertNull($row['grade']);
        }
        $data = $this->data($this->tutor, 'get_scorm_attempts_report', $args);
        $ids = array_column($data['participants'], 'user_id');
        $this->assertContains((int) $this->student->id, $ids);
        $this->assertNotContains((int) $this->other->id, $ids);
        $this->assert_denials('get_scorm_attempts_report', $args, 'mod/scorm:viewreport', (int) $scorm->cmid);
    }

    /**
     * The workshop overview gives counts and grades, never texts nor who assessed whom.
     */
    public function test_workshop_overview(): void {
        global $DB;
        $this->setAdminUser();
        $workshop = $this->getDataGenerator()->create_module('workshop', ['course' => $this->course->id,
            'name' => 'Peer']);
        $this->setUser(null);
        $DB->set_field('workshop', 'phase', 30, ['id' => $workshop->id]);
        $submission = $DB->insert_record('workshop_submissions', (object) ['workshopid' => $workshop->id,
            'example' => 0, 'authorid' => $this->student->id, 'timecreated' => time(), 'timemodified' => time(),
            'title' => 'SECRET-TITLE', 'content' => 'SECRET-CONTENT', 'grade' => 80]);
        $DB->insert_record('workshop_assessments', (object) ['submissionid' => $submission,
            'reviewerid' => $this->other->id, 'weight' => 1, 'timecreated' => time(), 'timemodified' => time(),
            'feedbackauthor' => 'SECRET-FEEDBACK']);
        $args = ['workshop_id' => (int) $workshop->cmid];
        $data = $this->data($this->teacher, 'get_workshop_overview', $args);
        $this->assertSame('assessment', $data['phase']);
        $rows = array_column($data['participants'], null, 'user_id');
        $this->assertTrue($rows[(int) $this->student->id]['submitted']);
        $this->assertEquals(80, $rows[(int) $this->student->id]['submission_grade_percent']);
        $this->assertFalse($rows[(int) $this->other->id]['submitted']);
        $this->assertSame(1, $rows[(int) $this->other->id]['assessments_allocated']);
        $this->assertSame(0, $rows[(int) $this->other->id]['assessments_done']);
        $data = $this->data($this->tutor, 'get_workshop_overview', $args);
        $this->assertSame([(int) $this->student->id], array_column($data['participants'], 'user_id'));
        $this->assert_denials('get_workshop_overview', $args, 'mod/workshop:viewallassessments', (int) $workshop->cmid);
    }

    /**
     * The feedback analysis aggregates, never identifies and never returns free texts.
     */
    public function test_feedback_analysis(): void {
        global $DB;
        $feedback = $this->getDataGenerator()->create_module('feedback', ['course' => $this->course->id,
            'name' => 'Survey', 'anonymous' => 1]);
        $choice = $DB->insert_record('feedback_item', (object) ['feedback' => $feedback->id, 'template' => 0,
            'name' => 'Did you like it?', 'label' => '', 'presentation' => 'r>>>>>Yes|No', 'typ' => 'multichoice',
            'hasvalue' => 1, 'position' => 1, 'required' => 0, 'dependitem' => 0, 'dependvalue' => '', 'options' => '']);
        $text = $DB->insert_record('feedback_item', (object) ['feedback' => $feedback->id, 'template' => 0,
            'name' => 'Comments', 'label' => '', 'presentation' => '30|5', 'typ' => 'textarea',
            'hasvalue' => 1, 'position' => 2, 'required' => 0, 'dependitem' => 0, 'dependvalue' => '', 'options' => '']);
        foreach ([[$this->student, '1'], [$this->other, '2']] as [$user, $value]) {
            $completed = $DB->insert_record('feedback_completed', (object) ['feedback' => $feedback->id,
                'userid' => $user->id, 'timemodified' => time(), 'random_response' => 0, 'anonymous_response' => 1,
                'courseid' => $this->course->id]);
            $DB->insert_record('feedback_value', (object) ['course_id' => $this->course->id, 'item' => $choice,
                'completed' => $completed, 'tmp_completed' => 0, 'value' => $value]);
            $DB->insert_record('feedback_value', (object) ['course_id' => $this->course->id, 'item' => $text,
                'completed' => $completed, 'tmp_completed' => 0, 'value' => 'SECRET-FREE-TEXT']);
        }
        $args = ['feedback_id' => (int) $feedback->cmid];
        $data = $this->data($this->teacher, 'get_feedback_analysis', $args);
        $this->assertTrue($data['anonymous']);
        $this->assertSame(2, $data['responses']);
        $this->assertSame([['text' => 'Yes', 'count' => 1], ['text' => 'No', 'count' => 1]], $data['questions'][0]['options']);
        $this->assertSame(2, $data['questions'][1]['answered']);
        $json = json_encode($data);
        foreach (['user_id', (string) $this->student->firstname] as $absent) {
            $this->assertStringNotContainsString($absent, $json);
        }
        // Separate groups: the tutor of group A only counts Sam's response.
        $data = $this->data($this->tutor, 'get_feedback_analysis', $args);
        $this->assertSame(1, $data['responses']);
        // Fewer than 2 responses in the tutor's groups of an anonymous feedback: no answers, as in the core.
        $this->assertSame([], $data['questions']);
        $this->assertNotNull($data['note']);
        $this->assert_denials('get_feedback_analysis', $args, 'mod/feedback:viewreports', (int) $feedback->cmid);
    }
}
