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

use local_pluginiaconnect\local\guardrail\action_store;
use local_pluginiaconnect\local\guardrail\approval_service;
use local_pluginiaconnect\local\mcp\call_pipeline;
use local_pluginiaconnect\local\mcp\tool_registry;
use local_pluginiaconnect\local\policy\scope;
use local_pluginiaconnect\local\policy\site_policy;
use local_pluginiaconnect\local\tool\tool_requirement;
use local_pluginiaconnect\local\urls;
use local_pluginiaconnect\local\user_session;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/local/pluginiaconnect/tests/fixtures/mcp_fixture.php');
require_once($CFG->dirroot . '/local/pluginiaconnect/tests/fixtures/output_schema_check.php');

#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\write\approve_glossary_entry::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\write\approve_database_entry::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\write\create_cohort::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\write\add_cohort_member::class)]
/**
 * Writes of amendment 3, C.5, fourth batch, built for the extended connection (D31): always with approval on the site.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 *
 * @covers     \local_pluginiaconnect\local\tool\write\approve_glossary_entry
 * @covers     \local_pluginiaconnect\local\tool\write\approve_database_entry
 * @covers     \local_pluginiaconnect\local\tool\write\create_cohort
 * @covers     \local_pluginiaconnect\local\tool\write\add_cohort_member
 */
final class mcp_amendment3_fs_writes_test extends \advanced_testcase {
    /** @var array Tool => [minimum profile, scope]. */
    private const TOOLS = [
        'approve_glossary_entry' => ['teacher', 'content.write'],
        'approve_database_entry' => ['teacher', 'content.write'],
        'create_cohort' => ['manager', 'manage.write'],
        'add_cohort_member' => ['manager', 'enrol.write'],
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
        \local_pluginiaconnect_output_schema_check::assert_valid($tool, $result->envelope);
        return $result;
    }

    /**
     * Requests a change, checks it is pending and that nothing changed, then approves it on the site.
     *
     * @param \stdClass $user User.
     * @param string $tool Tool.
     * @param array $args Arguments.
     * @param callable $state Returns what the change would alter.
     * @param string $profile Profile.
     * @return array [state of the action, summary]
     */
    private function approve(
        \stdClass $user,
        string $tool,
        array $args,
        callable $state,
        string $profile = 'teacher'
    ): array {
        $before = $state();
        $result = $this->run_tool($user, $tool, $args, $profile);
        $this->assertFalse($result->iserror, "{$tool}: " . json_encode($result->envelope['error'] ?? null));
        $this->assertSame('approval_pending', $result->envelope['status'], $tool);
        $this->assertSame($before, $state(), "{$tool} changed something before approval");
        $data = $result->envelope['data'];
        $this->setUser($user);
        $action = approval_service::load((int) $data['action_id'], (int) $user->id);
        $hash = hash('sha256', approval_service::current_summary($action, $user));
        [$outcome] = approval_service::approve((int) $action->id, $user, $hash, \core\uuid::generate(), null);
        $this->setUser(null);
        return [$outcome, $data['summary']];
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
     * Both writes are of the extended connection, always with approval on the site, and start off.
     */
    public function test_writes_belong_to_the_extended_connection_and_always_need_approval(): void {
        foreach (self::TOOLS as $tool => [$profile, $scopename]) {
            $class = tool_registry::base()[$tool] ?? null;
            $this->assertNotNull($class, $tool);
            $this->assertSame(urls::ENDPOINT_EXTENDED, tool_registry::endpoint_of($class), $tool);
            $requirement = $class::requirement();
            $this->assertSame($profile, $requirement->profile, $tool);
            $this->assertSame($scopename, $requirement->scope, $tool);
            $this->assertTrue($requirement->write, $tool);
            $this->assertSame(tool_requirement::APPROVAL_APPROVAL, $requirement->approval, $tool);
            $this->assertArrayNotHasKey('confirm_token', $class::definition()->properties, $tool);
            foreach ([null, 'claude', site_policy::ACTOR_COWORK] as $actor) {
                $this->assertSame(tool_requirement::APPROVAL_APPROVAL, site_policy::approval_mode($tool, $actor), $tool);
            }
            unset_config("tool_{$tool}_admin", 'local_pluginiaconnect');
            $this->assertFalse(site_policy::is_tool_enabled($tool, 'admin'), "{$tool} starts off (D23)");
            $args = ['entry_id' => 1, 'approved' => true, 'name' => 'X', 'cohort_id' => 1, 'user_id' => 1];
            $args = array_intersect_key($args, $class::definition()->properties);
            $this->assertSame('not_found', $this->code(get_admin(), $tool, $args, 'admin', urls::ENDPOINT_BASE), $tool);
        }
    }

    /**
     * A glossary entry is approved only after the approval on the site, and its approval can be withdrawn.
     */
    public function test_approve_glossary_entry(): void {
        global $DB;
        $this->setAdminUser();
        $glossary = $this->getDataGenerator()->create_module('glossary', ['course' => $this->course->id]);
        $this->setUser(null);
        $entry = $DB->insert_record('glossary_entries', (object) ['glossaryid' => $glossary->id,
            'userid' => $this->student->id, 'concept' => 'Cell', 'definition' => 'Unit of life',
            'definitionformat' => FORMAT_HTML, 'definitiontrust' => 0, 'attachment' => '', 'timecreated' => time(),
            'timemodified' => time(), 'teacherentry' => 0, 'sourceglossaryid' => 0, 'usedynalink' => 0,
            'casesensitive' => 0, 'fullmatch' => 0, 'approved' => 0]);
        $state = fn() => $DB->get_field('glossary_entries', 'approved', ['id' => $entry]);
        $sink = $this->redirectEvents();
        [$outcome, $summary] = $this->approve(
            $this->teacher,
            'approve_glossary_entry',
            ['entry_id' => $entry, 'approved' => true],
            $state
        );
        $this->assertSame('executed', $outcome);
        $this->assertStringContainsString("'Cell'", $summary);
        $this->assertEquals(1, $state());
        $this->assertContains(\mod_glossary\event\entry_approved::class, array_map('get_class', $sink->get_events()));
        $sink->close();
        [$outcome] = $this->approve(
            $this->teacher,
            'approve_glossary_entry',
            ['entry_id' => $entry, 'approved' => false],
            $state
        );
        $this->assertSame('executed', $outcome);
        $this->assertEquals(0, $state());
        // Still there: withdrawing the approval hides, never deletes.
        $this->assertTrue($DB->record_exists('glossary_entries', ['id' => $entry]));
        // Denied: without mod/glossary:approve, from another course and for a student connection.
        $role = $DB->get_field('role', 'id', ['shortname' => 'teacher']);
        assign_capability('mod/glossary:approve', CAP_PROHIBIT, $role, \context_module::instance($glossary->cmid)->id, true);
        $args = ['entry_id' => $entry, 'approved' => true];
        $this->assertSame('permission_denied', $this->code($this->tutor, 'approve_glossary_entry', $args));
        $teacher2 = $this->getDataGenerator()->create_and_enrol($this->getDataGenerator()->create_course(), 'editingteacher');
        $this->assertContains($this->code($teacher2, 'approve_glossary_entry', $args), ['permission_denied', 'not_found']);
        $this->assertNotSame('', $this->code($this->student, 'approve_glossary_entry', $args, 'student'));
        $this->assertSame('not_found', $this->code(
            $this->teacher,
            'approve_glossary_entry',
            ['entry_id' => 999999, 'approved' => true]
        ));
    }

    /**
     * A database record is approved only after the approval on the site; groups apply.
     */
    public function test_approve_database_entry(): void {
        global $DB;
        $this->setAdminUser();
        $data = $this->getDataGenerator()->create_module('data', ['course' => $this->course->id, 'approval' => 1]);
        $this->setUser(null);
        $mine = $DB->insert_record('data_records', (object) ['userid' => $this->student->id, 'groupid' => 0,
            'dataid' => $data->id, 'timecreated' => time(), 'timemodified' => time(), 'approved' => 0]);
        $theirs = $DB->insert_record('data_records', (object) ['userid' => $this->other->id, 'groupid' => 0,
            'dataid' => $data->id, 'timecreated' => time(), 'timemodified' => time(), 'approved' => 0]);
        $state = fn() => $DB->get_field('data_records', 'approved', ['id' => $mine]);
        [$outcome] = $this->approve(
            $this->teacher,
            'approve_database_entry',
            ['entry_id' => $mine, 'approved' => true],
            $state
        );
        $this->assertSame('executed', $outcome);
        $this->assertEquals(1, $state());
        // Separate groups: an editing teacher of group A only, without access to all groups, cannot act on a record
        // of group B.
        $groupteacher = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
        $groupa = $DB->get_field('groups', 'id', ['courseid' => $this->course->id, 'name' => 'Group A']);
        $this->getDataGenerator()->create_group_member(['groupid' => $groupa, 'userid' => $groupteacher->id]);
        $role = $DB->get_field('role', 'id', ['shortname' => 'editingteacher']);
        assign_capability(
            'moodle/site:accessallgroups',
            CAP_PROHIBIT,
            $role,
            \context_course::instance($this->course->id)->id,
            true
        );
        $this->assertSame('not_found', $this->code(
            $groupteacher,
            'approve_database_entry',
            ['entry_id' => $theirs, 'approved' => true]
        ));
        $this->assertEquals(0, $DB->get_field('data_records', 'approved', ['id' => $theirs]));
        $this->assertNotSame('', $this->code(
            $this->student,
            'approve_database_entry',
            ['entry_id' => $mine, 'approved' => false],
            'student'
        ));
        $this->assertSame(0, $DB->count_records(action_store::TABLE, ['status' => 'pending']));
    }

    /**
     * A cohort is created empty only after the approval on the site.
     */
    public function test_create_cohort(): void {
        global $DB;
        $manager = $this->manager();
        $state = fn() => $DB->count_records('cohort');
        [$outcome, $summary] = $this->approve($manager, 'create_cohort', ['name' => 'Year 1 <b>2027</b>',
            'description' => 'All first-year students'], $state, 'manager');
        $this->assertSame('executed', $outcome);
        $this->assertStringContainsString('Year 1', $summary);
        // The stored description is in the summary the user approves, so the approval is tied to it.
        $this->assertStringContainsString("Description: 'All first-year students'", $summary);
        [, $empty] = $this->approve($manager, 'create_cohort', ['name' => 'Year 2'], $state, 'manager');
        $this->assertStringContainsString('No description.', $empty);
        // The description of the extended connection does not promise the status tool of the standard one.
        $description = tool_registry::describe(tool_registry::get('create_cohort'))['description'];
        $this->assertStringNotContainsString('get_pending_action_status', $description);
        $this->assertStringContainsString(
            'get_pending_action_status',
            tool_registry::describe(tool_registry::get('set_user_suspension'))['description']
        );
        $cohort = $DB->get_record(
            'cohort',
            ['contextid' => \context_system::instance()->id, 'name' => 'Year 1 2027'],
            '*',
            MUST_EXIST
        );
        $this->assertSame('', (string) $cohort->component);
        $this->assertStringNotContainsString('<b>', $cohort->name);
        $this->assertSame(0, $DB->count_records('cohort_members', ['cohortid' => $cohort->id]));
        // A teacher connection cannot create cohorts.
        $this->assertNotSame('', $this->code($this->teacher, 'create_cohort', ['name' => 'Nope'], 'teacher'));
    }

    /**
     * Adding a member lists every synchronised course and refuses roles other than teacher or student.
     */
    public function test_add_cohort_member(): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/cohort/lib.php');
        $manager = $this->manager();
        $cohort = $this->getDataGenerator()->create_cohort(['name' => 'Year 1']);
        $studentrole = (int) $DB->get_field('role', 'id', ['shortname' => 'student']);
        set_config('enrol_plugins_enabled', $CFG->enrol_plugins_enabled . ',cohort');
        $enrol = enrol_get_plugin('cohort');
        $enrol->add_instance($this->course, ['customint1' => $cohort->id, 'roleid' => $studentrole]);
        $newcomer = $this->getDataGenerator()->create_user(['firstname' => 'Nora']);
        $state = fn() => $DB->count_records('cohort_members', ['cohortid' => $cohort->id]);
        $args = ['cohort_id' => (int) $cohort->id, 'user_id' => (int) $newcomer->id];
        [$outcome, $summary] = $this->approve($manager, 'add_cohort_member', $args, $state, 'manager');
        $this->assertSame('executed', $outcome);
        $this->assertStringContainsString("'Biology'", $summary);
        $this->assertSame(1, $state());
        // Never an administrator nor the own account: the same not_found as an account that does not exist.
        $this->assertSame('not_found', $this->code(
            $manager,
            'add_cohort_member',
            ['cohort_id' => (int) $cohort->id, 'user_id' => (int) get_admin()->id],
            'manager'
        ));
        $this->assertSame('not_found', $this->code(
            $manager,
            'add_cohort_member',
            ['cohort_id' => (int) $cohort->id, 'user_id' => (int) $manager->id],
            'manager'
        ));
        // A synchronised course that gives the manager role: refused.
        $managerrole = (int) $DB->get_field('role', 'id', ['shortname' => 'manager']);
        $other = $this->getDataGenerator()->create_course(['fullname' => 'Admin course']);
        $enrol->add_instance($other, ['customint1' => $cohort->id, 'roleid' => $managerrole]);
        $this->assertSame('permission_denied', $this->code(
            $manager,
            'add_cohort_member',
            ['cohort_id' => (int) $cohort->id, 'user_id' => (int) $this->student->id],
            'manager'
        ));
        // A cohort managed by a plugin: refused.
        $managed = $this->getDataGenerator()->create_cohort(['name' => 'Synced', 'component' => 'auth_ldap']);
        $this->assertSame('conflict', $this->code(
            $manager,
            'add_cohort_member',
            ['cohort_id' => (int) $managed->id, 'user_id' => (int) $this->student->id],
            'manager'
        ));
        $this->assertNotSame('', $this->code($this->teacher, 'add_cohort_member', $args, 'teacher'));

        // A cohort that also gives roles, report access, learning plans or badges: refused, whatever the courses.
        $uses = [
            'tool_cohortroles' => fn(int $id) => $DB->insert_record('tool_cohortroles', (object) ['cohortid' => $id,
                'roleid' => $studentrole, 'userid' => $this->other->id, 'timecreated' => time(), 'timemodified' => time(),
                'usermodified' => 2]),
            'competency_templatecohort' => fn(int $id) => $DB->insert_record('competency_templatecohort', (object) [
                'templateid' => 1, 'cohortid' => $id, 'timecreated' => time(), 'timemodified' => time(), 'usermodified' => 2]),
            'badge_criteria_param' => fn(int $id) => $DB->insert_record('badge_criteria_param', (object) ['critid' => 1,
                'name' => 'cohort_' . $id, 'value' => $id]),
            'reportbuilder_audience' => fn(int $id) => $DB->insert_record('reportbuilder_audience', (object) [
                'reportid' => 1, 'classname' => 'core_cohort\reportbuilder\audience\cohortmember',
                'configdata' => json_encode(['cohorts' => [$id]]), 'usercreated' => 2, 'usermodified' => 2,
                'timecreated' => time(), 'timemodified' => time()]),
        ];
        foreach ($uses as $table => $create) {
            $used = $this->getDataGenerator()->create_cohort(['name' => "Used by {$table}"]);
            $create((int) $used->id);
            $this->assertSame('conflict', $this->code(
                $manager,
                'add_cohort_member',
                ['cohort_id' => (int) $used->id, 'user_id' => (int) $newcomer->id],
                'manager'
            ), $table);
        }
        // The answer for an administrator does not reveal that the id is one.
        $result = $this->run_tool(
            $manager,
            'add_cohort_member',
            ['cohort_id' => (int) $cohort->id, 'user_id' => (int) get_admin()->id],
            'manager'
        );
        $this->assertStringNotContainsStringIgnoringCase('administrator', json_encode($result->envelope['error'] ?? []));
    }

    /**
     * A site manager.
     *
     * @return \stdClass
     */
    private function manager(): \stdClass {
        global $DB;
        $manager = $this->getDataGenerator()->create_user(['firstname' => 'Mona']);
        $this->getDataGenerator()->role_assign((int) $DB->get_field('role', 'id', ['shortname' => 'manager']), $manager->id);
        return $manager;
    }
}
