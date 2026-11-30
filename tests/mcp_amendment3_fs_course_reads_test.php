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

#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\read\list_pending_entries::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\read\list_course_badges::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\read\get_student_competencies::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\read\get_participant_profile::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\read\list_course_notes::class)]
/**
 * Course reads of the teacher, amendment 3, C.4, fourth batch, built for the extended connection (D31).
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 *
 * @covers     \local_pluginiaconnect\local\tool\read\list_pending_entries
 * @covers     \local_pluginiaconnect\local\tool\read\list_course_badges
 * @covers     \local_pluginiaconnect\local\tool\read\get_student_competencies
 * @covers     \local_pluginiaconnect\local\tool\read\get_participant_profile
 * @covers     \local_pluginiaconnect\local\tool\read\list_course_notes
 */
final class mcp_amendment3_fs_course_reads_test extends \advanced_testcase {
    /** @var array Tool => [minimum profile, scope] as amendment 3, C.4, says. */
    private const TOOLS = [
        'list_pending_entries' => ['teacher', 'reports.read'],
        'list_course_badges' => ['teacher', 'reports.read'],
        'get_student_competencies' => ['teacher', 'reports.read'],
        'get_participant_profile' => ['teacher', 'participants.read'],
        'list_course_notes' => ['teacher', 'participants.read'],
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
        $this->student = $generator->create_and_enrol($this->course, 'student', ['firstname' => 'Sam',
            'city' => 'Lisbon', 'idnumber' => 'SECRET-IDNUMBER']);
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
     */
    private function assert_denials(string $tool, array $args): void {
        $generator = $this->getDataGenerator();
        $othercourse = $generator->create_course();
        $teacher2 = $generator->create_and_enrol($othercourse, 'editingteacher');
        $this->assertContains($this->code($teacher2, $tool, $args), ['permission_denied', 'not_found'], $tool);
        $this->assertNotSame('', $this->code($this->student, $tool, $args, 'student'), $tool);
        $this->assertSame('not_found', $this->code($this->teacher, $tool, $args, 'teacher', urls::ENDPOINT_BASE), $tool);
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
     * Pending glossary entries and database records, with groups applied and no field values.
     */
    public function test_pending_entries(): void {
        global $DB;
        $generator = $this->getDataGenerator();
        $this->setAdminUser();
        $glossary = $generator->create_module('glossary', ['course' => $this->course->id, 'name' => 'Terms']);
        $data = $generator->create_module('data', ['course' => $this->course->id, 'name' => 'Records', 'approval' => 1]);
        $this->setUser(null);
        foreach ([$this->student, $this->other] as $user) {
            $DB->insert_record('glossary_entries', (object) ['glossaryid' => $glossary->id, 'userid' => $user->id,
                'concept' => 'Cell ' . $user->firstname, 'definition' => 'Unit of life', 'definitionformat' => FORMAT_HTML,
                'definitiontrust' => 0, 'attachment' => '', 'timecreated' => time(), 'timemodified' => time(),
                'teacherentry' => 0, 'sourceglossaryid' => 0, 'usedynalink' => 0, 'casesensitive' => 0,
                'fullmatch' => 0, 'approved' => 0]);
        }
        $DB->insert_record('glossary_entries', (object) ['glossaryid' => $glossary->id, 'userid' => $this->student->id,
            'concept' => 'Approved', 'definition' => 'x', 'definitionformat' => FORMAT_HTML, 'definitiontrust' => 0,
            'attachment' => '', 'timecreated' => time(), 'timemodified' => time(), 'teacherentry' => 0,
            'sourceglossaryid' => 0, 'usedynalink' => 0, 'casesensitive' => 0, 'fullmatch' => 0, 'approved' => 1]);
        $DB->insert_record('data_records', (object) ['userid' => $this->student->id, 'groupid' => 0,
            'dataid' => $data->id, 'timecreated' => time(), 'timemodified' => time(), 'approved' => 0]);
        $args = ['course_id' => (int) $this->course->id];
        $result = $this->data($this->teacher, 'list_pending_entries', $args);
        $this->assertSame(3, $result['total']);
        $this->assertNotContains('Approved', array_column($result['entries'], 'concept'));
        $record = array_values(array_filter($result['entries'], fn($e) => $e['type'] === 'data'))[0];
        $this->assertNull($record['definition']);
        // Separate groups apply where the activity has groups (database); a glossary has none, as in the core.
        $groupb = $DB->get_field('groups', 'id', ['courseid' => $this->course->id, 'name' => 'Group B']);
        $DB->insert_record('data_records', (object) ['userid' => $this->other->id, 'groupid' => $groupb,
            'dataid' => $data->id, 'timecreated' => time(), 'timemodified' => time(), 'approved' => 0]);
        $result = $this->data($this->teacher, 'list_pending_entries', $args);
        $this->assertSame(4, $result['total']);
        $result = $this->data($this->tutor, 'list_pending_entries', $args);
        $records = array_filter($result['entries'], fn($e) => $e['type'] === 'data');
        $this->assertSame([(int) $this->student->id], array_values(array_column($records, 'author_id')));
        // Without the approval capability, nothing of that activity.
        $this->prohibit('mod/glossary:approve');
        $result = $this->data($this->tutor, 'list_pending_entries', $args);
        $this->assertSame(['data'], array_values(array_unique(array_column($result['entries'], 'type'))));
        $this->assert_denials('list_pending_entries', $args);
    }

    /**
     * Course badges with holders among the visible participants.
     */
    public function test_course_badges(): void {
        global $CFG, $DB;
        $CFG->enablebadges = 1;
        $CFG->badges_allowcoursebadges = 1;
        $badgeid = $DB->insert_record('badge', (object) ['name' => 'Explorer', 'description' => 'Visited all',
            'timecreated' => time(), 'timemodified' => time(), 'usercreated' => 2, 'usermodified' => 2,
            'issuername' => 'School', 'expiredate' => null, 'expireperiod' => null, 'type' => 2,
            'courseid' => $this->course->id, 'messagesubject' => 's', 'message' => 'm', 'attachment' => 1,
            'notification' => 0, 'status' => 1, 'version' => '', 'language' => 'en']);
        foreach ([$this->student, $this->other] as $user) {
            $DB->insert_record('badge_issued', (object) ['badgeid' => $badgeid, 'userid' => $user->id,
                'uniquehash' => sha1($user->id . 'x'), 'dateissued' => time(), 'visible' => 1]);
        }
        $args = ['course_id' => (int) $this->course->id];
        $result = $this->data($this->teacher, 'list_course_badges', $args);
        $this->assertSame(2, $result['badges'][0]['holders']);
        $result = $this->data($this->tutor, 'list_course_badges', $args);
        $this->assertSame(1, $result['badges'][0]['holders']);
        $result = $this->data($this->tutor, 'list_course_badges', $args + ['badge_id' => $badgeid]);
        $this->assertSame([(int) $this->student->id], array_column($result['holders'], 'user_id'));
        // A badge of another course is not found.
        $other = $DB->insert_record('badge', (object) ['name' => 'Elsewhere', 'description' => '', 'timecreated' => time(),
            'timemodified' => time(), 'usercreated' => 2, 'usermodified' => 2, 'issuername' => 'School', 'type' => 2,
            'courseid' => $this->getDataGenerator()->create_course()->id, 'messagesubject' => 's', 'message' => 'm',
            'attachment' => 1, 'notification' => 0, 'status' => 1, 'version' => '', 'language' => 'en']);
        $this->assertSame('not_found', $this->code($this->teacher, 'list_course_badges', $args + ['badge_id' => $other]));
        $this->assert_denials('list_course_badges', $args);
        $this->prohibit('moodle/badges:viewawarded');
        $this->assertSame('permission_denied', $this->code($this->tutor, 'list_course_badges', $args));
    }

    /**
     * Competencies of a student in the course, groups applied.
     */
    public function test_student_competencies(): void {
        set_config('enabled', 1, 'core_competency');
        $this->setAdminUser();
        $lpg = $this->getDataGenerator()->get_plugin_generator('core_competency');
        $framework = $lpg->create_framework();
        $competency = $lpg->create_competency(['competencyframeworkid' => $framework->get('id'), 'shortname' => 'Mitosis']);
        $lpg->create_course_competency(['courseid' => $this->course->id, 'competencyid' => $competency->get('id')]);
        $lpg->create_user_competency_course(['courseid' => $this->course->id, 'userid' => $this->student->id,
            'competencyid' => $competency->get('id'), 'grade' => 2, 'proficiency' => 1]);
        $this->setUser(null);
        $args = ['course_id' => (int) $this->course->id, 'user_id' => (int) $this->student->id];
        $result = $this->data($this->teacher, 'get_student_competencies', $args);
        $this->assertSame('Mitosis', $result['competencies'][0]['short_name']);
        $this->assertTrue($result['competencies'][0]['proficient']);
        $this->assertNotNull($result['competencies'][0]['rating']);
        $this->assertSame('not_found', $this->code(
            $this->tutor,
            'get_student_competencies',
            ['course_id' => (int) $this->course->id, 'user_id' => (int) $this->other->id]
        ));
        $this->assert_denials('get_student_competencies', $args);
        $this->prohibit('moodle/competency:usercompetencyview');
        $this->assertSame('permission_denied', $this->code($this->tutor, 'get_student_competencies', $args));
    }

    /**
     * The participant profile never gives the ID number and applies groups and hidden fields.
     */
    public function test_participant_profile(): void {
        global $CFG;
        $args = ['course_id' => (int) $this->course->id, 'user_id' => (int) $this->student->id];
        $result = $this->data($this->teacher, 'get_participant_profile', $args);
        $this->assertSame((int) $this->student->id, $result['user_id']);
        $this->assertSame('Lisbon', $result['city']);
        $this->assertContains('Group A', $result['groups']);
        $this->assertNotEmpty($result['roles']);
        $this->assertSame('not_found', $this->code(
            $this->tutor,
            'get_participant_profile',
            ['course_id' => (int) $this->course->id, 'user_id' => (int) $this->other->id]
        ));
        // A hidden field is not given to who may not see hidden fields.
        $CFG->hiddenuserfields = 'city';
        $this->prohibit('moodle/course:viewhiddenuserfields');
        $this->assertNull($this->data($this->tutor, 'get_participant_profile', $args)['city']);
        $this->assert_denials('get_participant_profile', $args);
        $this->prohibit('moodle/user:viewdetails');
        $this->assertSame('permission_denied', $this->code($this->tutor, 'get_participant_profile', $args));
    }

    /**
     * Course notes: personal ones only of their author, groups applied.
     */
    public function test_course_notes(): void {
        global $CFG, $DB;
        $CFG->enablenotes = 1;
        $add = function (\stdClass $about, string $state, \stdClass $author, string $text) use ($DB): void {
            $DB->insert_record('post', (object) ['module' => 'notes', 'courseid' => $this->course->id,
                'userid' => $about->id, 'content' => $text, 'format' => FORMAT_PLAIN, 'publishstate' => $state,
                'usermodified' => $author->id, 'created' => time(), 'lastmodified' => time(), 'subject' => '',
                'summary' => null]);
        };
        $add($this->student, 'public', $this->teacher, 'Course note on Sam');
        $add($this->other, 'site', $this->teacher, 'Site note on Olga');
        $add($this->student, 'draft', $this->teacher, 'Personal note of Tess');
        $args = ['course_id' => (int) $this->course->id];
        // The tutor neither sees the personal note of another teacher nor the student of group B.
        $result = $this->data($this->tutor, 'list_course_notes', $args);
        $this->assertSame(['Course note on Sam'], array_column($result['notes'], 'text'));
        $result = $this->run_tool($this->teacher, 'list_course_notes', $args);
        $this->assertFalse($result->iserror);
        $this->assertSame(3, $result->envelope['data']['total']);
        $result = $this->data($this->tutor, 'list_course_notes', $args + ['user_id' => (int) $this->student->id]);
        $this->assertSame(1, $result['total']);
        $this->assertSame('not_found', $this->code(
            $this->tutor,
            'list_course_notes',
            $args + ['user_id' => (int) $this->other->id]
        ));
        $this->assert_denials('list_course_notes', $args);
        $this->prohibit('moodle/notes:view');
        $this->assertSame('permission_denied', $this->code($this->tutor, 'list_course_notes', $args));
    }
}
