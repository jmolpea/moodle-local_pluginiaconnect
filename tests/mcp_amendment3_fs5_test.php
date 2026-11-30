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

#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\read\list_my_notifications::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\read\list_data_requests::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\read\get_policy_acceptance_summary::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\read\get_accessibility_summary::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\read\get_extended_action_status::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\write\create_group::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\write\add_group_member::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\write\create_grouping::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\write\assign_group_to_grouping::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\write\set_activity_completion_override::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\write\mark_course_complete_by_role::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\write\create_course_event::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\write\add_student_note::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\write\set_manual_grade_item_value::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\write\set_enrolment_dates::class)]
/**
 * Fifth batch of amendment 3 (encargo 1126-05), all in the extended connection (D31): the last four reads, the status
 * tool of the extended connection and ten writes of the teacher and the manager, always with approval on the site.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 *
 * @covers     \local_pluginiaconnect\local\tool\read\list_my_notifications
 * @covers     \local_pluginiaconnect\local\tool\read\list_data_requests
 * @covers     \local_pluginiaconnect\local\tool\read\get_policy_acceptance_summary
 * @covers     \local_pluginiaconnect\local\tool\read\get_accessibility_summary
 * @covers     \local_pluginiaconnect\local\tool\read\get_extended_action_status
 * @covers     \local_pluginiaconnect\local\tool\write\create_group
 * @covers     \local_pluginiaconnect\local\tool\write\add_group_member
 * @covers     \local_pluginiaconnect\local\tool\write\create_grouping
 * @covers     \local_pluginiaconnect\local\tool\write\assign_group_to_grouping
 * @covers     \local_pluginiaconnect\local\tool\write\set_activity_completion_override
 * @covers     \local_pluginiaconnect\local\tool\write\mark_course_complete_by_role
 * @covers     \local_pluginiaconnect\local\tool\write\create_course_event
 * @covers     \local_pluginiaconnect\local\tool\write\add_student_note
 * @covers     \local_pluginiaconnect\local\tool\write\set_manual_grade_item_value
 * @covers     \local_pluginiaconnect\local\tool\write\set_enrolment_dates
 */
final class mcp_amendment3_fs5_test extends \advanced_testcase {
    /** @var array Tool => [minimum profile, scope, write]. */
    private const TOOLS = [
        'list_my_notifications' => ['student', 'notifications.read', false],
        'list_data_requests' => ['admin', 'privacy.read', false],
        'get_policy_acceptance_summary' => ['admin', 'privacy.read', false],
        'get_accessibility_summary' => ['admin', 'reports.read', false],
        'get_extended_action_status' => ['student', 'profile', false],
        'create_group' => ['teacher', 'groups.write', true],
        'add_group_member' => ['teacher', 'groups.write', true],
        'create_grouping' => ['teacher', 'groups.write', true],
        'assign_group_to_grouping' => ['teacher', 'groups.write', true],
        'set_activity_completion_override' => ['teacher', 'completion.write', true],
        'mark_course_complete_by_role' => ['teacher', 'completion.write', true],
        'create_course_event' => ['teacher', 'calendar.write', true],
        'add_student_note' => ['teacher', 'notes.write', true],
        'set_manual_grade_item_value' => ['teacher', 'grades.write', true],
        'set_enrolment_dates' => ['manager', 'enrol.write', true],
    ];

    /** @var \stdClass Course with completion. */
    private \stdClass $course;
    /** @var \stdClass Editing teacher. */
    private \stdClass $teacher;
    /** @var \stdClass Non-editing teacher. */
    private \stdClass $tutor;
    /** @var \stdClass Student. */
    private \stdClass $student;
    /** @var \stdClass Group of the course. */
    private \stdClass $group;

    /**
     * A course with completion, a teacher, a tutor, a student, a group and the new tools switched on.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $this->course = $generator->create_course(['fullname' => 'Biology', 'enablecompletion' => 1]);
        $this->teacher = $generator->create_and_enrol($this->course, 'editingteacher', ['firstname' => 'Tess']);
        $this->tutor = $generator->create_and_enrol($this->course, 'teacher', ['firstname' => 'Tom']);
        $this->student = $generator->create_and_enrol($this->course, 'student', ['firstname' => 'Sam']);
        $this->group = $generator->create_group(['courseid' => (int) $this->course->id, 'name' => 'Group A']);
        \local_pluginiaconnect_mcp_fixture::enable();
        foreach (array_keys(self::TOOLS) as $tool) {
            foreach (['student', 'teacher', 'manager', 'admin'] as $profile) {
                set_config("tool_{$tool}_{$profile}", 1, 'local_pluginiaconnect');
            }
        }
    }

    /**
     * A grant of an endpoint with every scope of the profile.
     *
     * @param \stdClass $user User.
     * @param string $profile Profile.
     * @param string $endpoint Endpoint.
     * @return \local_pluginiaconnect\local\oauth\grant_context
     */
    private function grant(\stdClass $user, string $profile, string $endpoint = urls::ENDPOINT_EXTENDED) {
        [, $grant] = \local_pluginiaconnect_mcp_fixture::grant(
            $user->id,
            $profile,
            scope::max_for_profile($profile),
            ['resource' => urls::resource_for($endpoint)]
        );
        return $grant;
    }

    /**
     * Runs a tool through the pipeline.
     *
     * @param \stdClass $user User.
     * @param string $tool Tool.
     * @param array $args Arguments.
     * @param string $profile Profile.
     * @param mixed $grant Grant to use; a fresh one of the extended connection when null.
     * @return \local_pluginiaconnect\local\mcp\pipeline_result
     */
    private function run_tool(\stdClass $user, string $tool, array $args, string $profile = 'teacher', $grant = null) {
        $grant = $grant ?? $this->grant($user, $profile);
        // Ids read from the database are strings; an assistant sends integers.
        foreach ($args as $key => $value) {
            if (str_ends_with((string) $key, '_id') && is_string($value)) {
                $args[$key] = (int) $value;
            }
        }
        $result = call_pipeline::run($grant, user_session::load($grant), $tool, $args, \core\uuid::generate(), '192.0.2.7');
        \local_pluginiaconnect_output_schema_check::assert_valid($tool, $result->envelope);
        return $result;
    }

    /**
     * Data of a read that must succeed.
     *
     * @param \stdClass $user User.
     * @param string $tool Tool.
     * @param array $args Arguments.
     * @param string $profile Profile.
     * @return array
     */
    private function data(\stdClass $user, string $tool, array $args, string $profile): array {
        $result = $this->run_tool($user, $tool, $args, $profile);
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
     * @param mixed $grant Grant.
     * @return string
     */
    private function code(\stdClass $user, string $tool, array $args, string $profile = 'teacher', $grant = null): string {
        $result = $this->run_tool($user, $tool, $args, $profile, $grant);
        $this->assertTrue($result->iserror, "{$tool} should have failed: " . json_encode($result->envelope));
        return (string) $result->error_code();
    }

    /**
     * Requests a change, checks nothing changed while pending, approves it and returns the outcome.
     *
     * @param \stdClass $user User.
     * @param string $tool Tool.
     * @param array $args Arguments.
     * @param callable $state What the change alters.
     * @param string $profile Profile.
     * @param mixed $grant Grant.
     * @return array [outcome, summary, action id]
     */
    private function approve(
        \stdClass $user,
        string $tool,
        array $args,
        callable $state,
        string $profile = 'teacher',
        $grant = null
    ): array {
        $before = $state();
        $result = $this->run_tool($user, $tool, $args, $profile, $grant);
        $this->assertFalse($result->iserror, "{$tool}: " . json_encode($result->envelope['error'] ?? null));
        $this->assertSame('approval_pending', $result->envelope['status'], $tool);
        $this->assertSame($before, $state(), "{$tool} changed something before approval");
        $data = $result->envelope['data'];
        $this->setUser($user);
        $action = approval_service::load((int) $data['action_id'], (int) $user->id);
        $hash = hash('sha256', approval_service::current_summary($action, $user));
        [$outcome] = approval_service::approve((int) $action->id, $user, $hash, \core\uuid::generate(), null);
        $this->setUser(null);
        return [$outcome, $data['summary'], (int) $data['action_id']];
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

    /**
     * Every tool of the batch is of the extended connection, starts off and is unknown on the standard one; every
     * write needs approval on the site and points to the status tool of its own connection.
     */
    public function test_catalogue_entries(): void {
        foreach (self::TOOLS as $tool => [$profile, $scopename, $write]) {
            $class = tool_registry::base()[$tool] ?? null;
            $this->assertNotNull($class, $tool);
            $this->assertSame(urls::ENDPOINT_EXTENDED, tool_registry::endpoint_of($class), $tool);
            $requirement = $class::requirement();
            $this->assertSame($profile, $requirement->profile, $tool);
            $this->assertSame($scopename, $requirement->scope, $tool);
            $this->assertSame($write, $requirement->write, $tool);
            if ($write) {
                $this->assertSame(tool_requirement::APPROVAL_APPROVAL, $requirement->approval, $tool);
                $this->assertArrayNotHasKey('confirm_token', $class::definition()->properties, $tool);
                $this->assertArrayHasKey('idempotency_key', $class::definition()->properties, $tool);
                foreach ([null, 'claude', site_policy::ACTOR_COWORK] as $actor) {
                    $this->assertSame(tool_requirement::APPROVAL_APPROVAL, site_policy::approval_mode($tool, $actor), $tool);
                }
                $description = tool_registry::describe($class)['description'];
                $this->assertStringContainsString('get_extended_action_status', $description, $tool);
                $this->assertStringNotContainsString('get_pending_action_status', $description, $tool);
            }
            unset_config("tool_{$tool}_admin", 'local_pluginiaconnect');
            $this->assertFalse(site_policy::is_tool_enabled($tool, 'admin'), "{$tool} starts off (D23)");
            set_config("tool_{$tool}_admin", 1, 'local_pluginiaconnect');
            $grant = $this->grant(get_admin(), 'admin', urls::ENDPOINT_BASE);
            $this->assertSame('not_found', $this->code(get_admin(), $tool, [], 'admin', $grant), $tool);
        }
        // The new scopes are known, only removable, and the standard connection advertises none of them.
        foreach (
            ['notifications.read', 'privacy.read', 'groups.write', 'completion.write', 'calendar.write',
                'notes.write'] as $name
        ) {
            $this->assertTrue(scope::is_valid($name), $name);
            $this->assertNotNull(scope::area_of($name), $name);
            $this->assertNotContains($name, site_policy::advertised_scopes(urls::ENDPOINT_BASE), $name);
        }
        $this->assertLessThanOrEqual(
            tool_registry::MAX_PER_CONNECTION,
            count(tool_registry::all_for_endpoint(urls::ENDPOINT_EXTENDED))
        );
    }

    /**
     * Only the user's own notifications, in plain text, and nothing marked as read.
     */
    public function test_list_my_notifications(): void {
        global $DB;
        $row = ['useridfrom' => $this->teacher->id, 'subject' => '<b>Graded</b>', 'fullmessage' => 'Your essay was graded',
            'fullmessageformat' => FORMAT_PLAIN, 'fullmessagehtml' => '', 'smallmessage' => '<p>Your essay was graded</p>',
            'component' => 'mod_assign', 'eventtype' => 'assign_notification', 'timecreated' => time()];
        $DB->insert_record('notifications', (object) ($row + ['useridto' => $this->student->id]));
        $DB->insert_record('notifications', (object) (['subject' => 'Not yours'] + $row + ['useridto' => $this->tutor->id]));
        $unread = $DB->count_records_select('notifications', 'timeread IS NULL AND useridto = ?', [$this->student->id]);
        $data = $this->data($this->student, 'list_my_notifications', [], 'student');
        $this->assertSame($DB->count_records('notifications', ['useridto' => $this->student->id]), $data['total']);
        $subjects = array_column($data['notifications'], 'subject');
        $this->assertContains('Graded', $subjects);
        $this->assertNotContains('Not yours', $subjects);
        $mine = $data['notifications'][array_search('Graded', $subjects, true)];
        $this->assertSame('Your essay was graded', $mine['extract']);
        $this->assertFalse($mine['read']);
        $this->assertSame($unread, $DB->count_records_select(
            'notifications',
            'timeread IS NULL AND useridto = ?',
            [$this->student->id]
        ));
    }

    /**
     * Data requests: only for the privacy officer of the site.
     */
    public function test_list_data_requests(): void {
        global $DB;
        $DB->insert_record('tool_dataprivacy_request', (object) ['type' => 1, 'comments' => 'Please send my data',
            'commentsformat' => FORMAT_PLAIN, 'userid' => $this->student->id, 'requestedby' => $this->student->id,
            'status' => 0, 'dpo' => 0, 'dpocomment' => '', 'dpocommentformat' => FORMAT_PLAIN, 'usermodified' => 2,
            'timecreated' => time(), 'timemodified' => time()]);
        $data = $this->data(get_admin(), 'list_data_requests', [], 'admin');
        $this->assertSame(1, $data['total']);
        $this->assertSame('export', $data['requests'][0]['type']);
        $this->assertSame('pending', $data['requests'][0]['state']);
        $this->assertTrue($data['requests'][0]['requested_by_user']);
        $this->assertSame(0, $this->data(get_admin(), 'list_data_requests', ['state' => 'complete'], 'admin')['total']);
        // Only the administrator profile, and only a privacy officer (every site administrator is one for the core).
        $this->assertNotSame('', $this->code($this->manager(), 'list_data_requests', [], 'manager'));
    }

    /**
     * Policies: only totals of the current versions.
     */
    public function test_get_policy_acceptance_summary(): void {
        global $DB;
        $policy = $DB->insert_record('tool_policy', (object) ['sortorder' => 1, 'currentversionid' => null]);
        $version = $DB->insert_record('tool_policy_versions', (object) ['name' => 'Privacy', 'type' => 1, 'audience' => 0,
            'archived' => 0, 'usermodified' => 2, 'timecreated' => time(), 'timemodified' => time(), 'policyid' => $policy,
            'agreementstyle' => 0, 'optional' => 0, 'revision' => 'v1', 'summary' => '', 'summaryformat' => FORMAT_HTML,
            'content' => '', 'contentformat' => FORMAT_HTML]);
        $DB->set_field('tool_policy', 'currentversionid', $version, ['id' => $policy]);
        foreach ([[$this->student, 1], [$this->tutor, 1], [$this->teacher, 0]] as [$user, $status]) {
            $DB->insert_record('tool_policy_acceptances', (object) ['policyversionid' => $version, 'userid' => $user->id,
                'status' => $status, 'lang' => 'en', 'usermodified' => $user->id, 'timecreated' => time(),
                'timemodified' => time()]);
        }
        $data = $this->data(get_admin(), 'get_policy_acceptance_summary', [], 'admin');
        $this->assertCount(1, $data['policies']);
        $this->assertSame('Privacy', $data['policies'][0]['name']);
        $this->assertSame('privacy', $data['policies'][0]['type']);
        $this->assertSame(2, $data['policies'][0]['accepted']);
        $this->assertSame(1, $data['policies'][0]['declined']);
        $this->assertStringNotContainsString((string) $this->student->id . '"', json_encode($data['policies']));
    }

    /**
     * Accessibility: what the toolkit already computed, never a new analysis.
     */
    public function test_get_accessibility_summary(): void {
        global $DB;
        $DB->insert_record('tool_brickfield_summary', (object) ['courseid' => $this->course->id, 'status' => 1,
            'activities' => 3, 'activitiespassed' => 2, 'activitiesfailed' => 1, 'errorschecktype1' => 4,
            'errorschecktype2' => 1]);
        $before = $DB->count_records('tool_brickfield_schedule');
        $data = $this->data(get_admin(), 'get_accessibility_summary', [], 'admin');
        $this->assertSame(1, $data['total']);
        $this->assertSame('Biology', $data['courses'][0]['course']);
        $this->assertSame(5, $data['courses'][0]['errors']);
        $this->assertSame($before, $DB->count_records('tool_brickfield_schedule'));
        $this->assertNotSame('', $this->code($this->manager(), 'get_accessibility_summary', [], 'manager'));
    }

    /**
     * Groups and groupings: created, filled and joined only after approval; the status tool of the extended
     * connection follows the action of its own grant only.
     */
    public function test_groups_and_status(): void {
        global $DB;
        $grant = $this->grant($this->teacher, 'teacher');
        $groups = fn() => $DB->count_records('groups', ['courseid' => $this->course->id]);
        [$outcome, $summary, $actionid] = $this->approve($this->teacher, 'create_group', ['course_id' => $this->course->id,
            'name' => 'Lab <i>B</i>', 'description' => 'Thursday lab'], $groups, 'teacher', $grant);
        $this->assertSame('executed', $outcome);
        $this->assertStringContainsString("Description: 'Thursday lab'", $summary);
        $group = $DB->get_record('groups', ['courseid' => $this->course->id, 'name' => 'Lab B'], '*', MUST_EXIST);
        $this->assertSame('', (string) $group->enrolmentkey);
        // Status of the action: only with the same grant of the extended connection.
        $status = $this->run_tool($this->teacher, 'get_extended_action_status', ['action_id' => $actionid], 'teacher', $grant);
        $this->assertFalse($status->iserror, json_encode($status->envelope));
        $this->assertSame('executed', $status->envelope['data']['state']);
        $this->assertSame((int) $group->id, $status->envelope['data']['result']['group_id']);
        $this->assertSame('not_found', $this->code($this->teacher, 'get_extended_action_status', ['action_id' => $actionid]));
        $base = $this->grant($this->teacher, 'teacher', urls::ENDPOINT_BASE);
        $this->assertSame('not_found', $this->code(
            $this->teacher,
            'get_pending_action_status',
            ['action_id' => $actionid],
            'teacher',
            $base
        ));
        $this->assertSame('not_found', $this->code(
            $this->teacher,
            'get_extended_action_status',
            ['action_id' => $actionid],
            'teacher',
            $base
        ));
        // A name already used, a tutor without moodle/course:managegroups, a teacher of another course.
        $this->assertSame('conflict', $this->code($this->teacher, 'create_group', ['course_id' => $this->course->id,
            'name' => 'Group A']));
        $this->assertSame('permission_denied', $this->code($this->tutor, 'create_group', ['course_id' => $this->course->id,
            'name' => 'X']));
        $outsider = $this->getDataGenerator()->create_and_enrol($this->getDataGenerator()->create_course(), 'editingteacher');
        $this->assertContains(
            $this->code($outsider, 'create_group', ['course_id' => $this->course->id, 'name' => 'X']),
            ['permission_denied', 'not_found']
        );

        // Members: a student of the course only; never oneself nor an administrator.
        $members = fn() => $DB->count_records('groups_members', ['groupid' => $group->id]);
        [$outcome] = $this->approve($this->teacher, 'add_group_member', ['group_id' => $group->id,
            'user_id' => $this->student->id], $members);
        $this->assertSame('executed', $outcome);
        $this->assertTrue(groups_is_member($group->id, $this->student->id));
        foreach ([$this->teacher->id, get_admin()->id, $outsider->id] as $userid) {
            $this->assertSame('not_found', $this->code($this->teacher, 'add_group_member', ['group_id' => $group->id,
                'user_id' => $userid]));
        }

        // Groupings: created, and only groups of the same course join them.
        $groupings = fn() => $DB->count_records('groupings', ['courseid' => $this->course->id]);
        [$outcome] = $this->approve($this->teacher, 'create_grouping', ['course_id' => $this->course->id,
            'name' => 'Labs'], $groupings);
        $this->assertSame('executed', $outcome);
        $grouping = $DB->get_record('groupings', ['courseid' => $this->course->id, 'name' => 'Labs'], '*', MUST_EXIST);
        $joined = fn() => $DB->count_records('groupings_groups', ['groupingid' => $grouping->id]);
        [$outcome] = $this->approve($this->teacher, 'assign_group_to_grouping', ['group_id' => $group->id,
            'grouping_id' => $grouping->id], $joined);
        $this->assertSame('executed', $outcome);
        $this->assertSame(1, $joined());
        $foreign = $this->getDataGenerator()->create_group(['courseid' => (int) $this->getDataGenerator()->create_course()->id]);
        $this->assertSame('not_found', $this->code($this->teacher, 'assign_group_to_grouping', ['group_id' => $foreign->id,
            'grouping_id' => $grouping->id]));
    }

    /**
     * Completion: an override of one activity and the criterion of the teacher's role.
     */
    public function test_completion(): void {
        global $CFG, $DB;
        require_once($CFG->libdir . '/completionlib.php');
        $page = $this->getDataGenerator()->create_module('page', ['course' => $this->course->id,
            'completion' => COMPLETION_TRACKING_MANUAL]);
        $cm = get_fast_modinfo($this->course)->get_cm($page->cmid);
        $completion = new \completion_info($this->course);
        $state = fn() => (int) $completion->get_data($cm, false, $this->student->id)->completionstate;
        [$outcome, $summary] = $this->approve($this->teacher, 'set_activity_completion_override', ['cm_id' => $cm->id,
            'user_id' => $this->student->id, 'completed' => true], $state);
        $this->assertSame('executed', $outcome);
        $this->assertStringContainsString('Currently not completed', $summary);
        $this->assertSame(COMPLETION_COMPLETE, $state());
        $this->assertSame('permission_denied', $this->code($this->tutor, 'set_activity_completion_override', [
            'cm_id' => $cm->id, 'user_id' => $this->student->id, 'completed' => false]));

        $role = (int) $DB->get_field('role', 'id', ['shortname' => 'editingteacher']);
        $criterion = $DB->insert_record('course_completion_criteria', (object) ['course' => $this->course->id,
            'criteriatype' => COMPLETION_CRITERIA_TYPE_ROLE, 'role' => $role]);
        $done = fn() => (int) $DB->get_field('course_completion_crit_compl', 'timecompleted', ['userid' => $this->student->id,
            'criteriaid' => $criterion]);
        [$outcome, $summary] = $this->approve($this->teacher, 'mark_course_complete_by_role', [
            'course_id' => $this->course->id, 'user_id' => $this->student->id], $done);
        $this->assertSame('executed', $outcome);
        $this->assertStringContainsString('certificates', $summary);
        $this->assertGreaterThan(0, $done());
        // A tutor holds no role of a criterion.
        $this->assertSame('permission_denied', $this->code($this->tutor, 'mark_course_complete_by_role', [
            'course_id' => $this->course->id, 'user_id' => $this->student->id]));
    }

    /**
     * Calendar events and notes about students.
     */
    public function test_event_and_note(): void {
        global $DB;
        $events = fn() => $DB->count_records('event', ['courseid' => $this->course->id]);
        [$outcome] = $this->approve($this->teacher, 'create_course_event', ['course_id' => $this->course->id,
            'name' => 'Field trip', 'start' => '2027-03-01T10:00:00+01:00', 'duration_minutes' => 90], $events);
        $this->assertSame('executed', $outcome);
        $all = $DB->get_records('event', ['courseid' => $this->course->id], 'id DESC');
        $event = reset($all);
        $this->assertSame('Field trip', $event->name);
        $this->assertSame('course', $event->eventtype);
        $this->assertEquals(5400, $event->timeduration);
        $this->assertSame('permission_denied', $this->code($this->tutor, 'create_course_event', [
            'course_id' => $this->course->id, 'name' => 'X', 'start' => '2027-03-01T10:00:00+01:00']));
        $other = $this->getDataGenerator()->create_group(['courseid' => $this->getDataGenerator()->create_course()->id]);
        $this->assertSame('not_found', $this->code($this->teacher, 'create_course_event', [
            'course_id' => $this->course->id, 'group_id' => $other->id, 'name' => 'X', 'start' => '2027-03-01T10:00:00+01:00']));

        $notes = fn() => $DB->count_records('post', ['module' => 'notes', 'userid' => $this->student->id]);
        [$outcome, $summary] = $this->approve($this->teacher, 'add_student_note', ['course_id' => $this->course->id,
            'user_id' => $this->student->id, 'text' => 'Needs help with <b>cells</b>', 'visibility' => 'personal'], $notes);
        $this->assertSame('executed', $outcome);
        $this->assertStringContainsString('Only you will see it', $summary);
        $note = $DB->get_record('post', ['module' => 'notes', 'userid' => $this->student->id], '*', MUST_EXIST);
        $this->assertSame('draft', $note->publishstate);
        $this->assertSame((int) $this->teacher->id, (int) $note->usermodified);
        $this->assertStringNotContainsString('<b>', $note->content);
        $this->assertSame('not_found', $this->code($this->teacher, 'add_student_note', ['course_id' => $this->course->id,
            'user_id' => $this->tutor->id, 'text' => 'X', 'visibility' => 'course']));
    }

    /**
     * Manual grade items: only manual, numeric, unlocked and within range.
     */
    public function test_set_manual_grade_item_value(): void {
        global $CFG, $DB;
        require_once($CFG->libdir . '/gradelib.php');
        $item = $this->getDataGenerator()->create_grade_item(['courseid' => $this->course->id, 'itemtype' => 'manual',
            'itemname' => 'Oral exam', 'grademax' => 10, 'grademin' => 0]);
        $grade = fn() => ($g = \grade_grade::fetch(['itemid' => $item->id, 'userid' => $this->student->id]))
            ? (float) $g->finalgrade : null;
        $args = ['grade_item_id' => (int) $item->id, 'user_id' => (int) $this->student->id, 'grade' => 7.5];
        [$outcome, $summary] = $this->approve($this->teacher, 'set_manual_grade_item_value', $args, $grade);
        $this->assertSame('executed', $outcome);
        $this->assertStringContainsString('from no grade', $summary);
        $this->assertSame(7.5, $grade());
        $this->assertSame('validation_error', $this->code(
            $this->teacher,
            'set_manual_grade_item_value',
            ['grade' => 11] + $args
        ));
        $this->assertSame('permission_denied', $this->code($this->tutor, 'set_manual_grade_item_value', $args));
        $course = \grade_item::fetch_course_item($this->course->id);
        $this->assertSame('conflict', $this->code(
            $this->teacher,
            'set_manual_grade_item_value',
            ['grade_item_id' => (int) $course->id] + $args
        ));
        $DB->set_field('grade_items', 'locked', time(), ['id' => $item->id]);
        $this->assertSame('conflict', $this->code($this->teacher, 'set_manual_grade_item_value', $args));
    }

    /**
     * Enrolment dates: manual enrolment of a student, with a warning when the end is in the past.
     */
    public function test_set_enrolment_dates(): void {
        global $DB;
        $manager = $this->manager();
        $enrolment = fn() => (int) $DB->get_field_sql('SELECT ue.timeend FROM {user_enrolments} ue
            JOIN {enrol} e ON e.id = ue.enrolid WHERE e.courseid = ? AND ue.userid = ?', [$this->course->id, $this->student->id]);
        [$outcome, $summary] = $this->approve($manager, 'set_enrolment_dates', ['course_id' => $this->course->id,
            'user_id' => $this->student->id, 'time_end' => '2020-01-01T00:00:00+00:00'], $enrolment, 'manager');
        $this->assertSame('executed', $outcome);
        $this->assertStringContainsString('as with a suspension', $summary);
        $this->assertSame(1577836800, $enrolment());
        $this->assertSame('validation_error', $this->code($manager, 'set_enrolment_dates', ['course_id' => $this->course->id,
            'user_id' => $this->student->id], 'manager'));
        $this->assertSame('not_found', $this->code($manager, 'set_enrolment_dates', ['course_id' => $this->course->id,
            'user_id' => get_admin()->id, 'time_end' => ''], 'manager'));
        $this->assertNotSame('', $this->code($this->teacher, 'set_enrolment_dates', ['course_id' => $this->course->id,
            'user_id' => $this->student->id, 'time_end' => ''], 'teacher'));

        // A student who also holds another role in the course is not a learner for the connector.
        $both = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $teacherrole = (int) $DB->get_field('role', 'id', ['shortname' => 'teacher']);
        $this->getDataGenerator()->role_assign($teacherrole, $both->id, \context_course::instance($this->course->id)->id);
        $this->assertSame('not_found', $this->code($manager, 'set_enrolment_dates', ['course_id' => $this->course->id,
            'user_id' => $both->id, 'time_end' => ''], 'manager'));

        // When the method removes the enrolment or the roles at the end, no end date is set (no deferred removal).
        foreach ([ENROL_EXT_REMOVED_UNENROL, ENROL_EXT_REMOVED_SUSPENDNOROLES] as $action) {
            set_config('expiredaction', $action, 'enrol_manual');
            $this->assertSame('conflict', $this->code($manager, 'set_enrolment_dates', ['course_id' => $this->course->id,
                'user_id' => $this->student->id, 'time_end' => '2030-01-01T00:00:00+00:00'], 'manager'));
        }
        $this->assertSame(1577836800, $enrolment());
        set_config('expiredaction', ENROL_EXT_REMOVED_SUSPEND, 'enrol_manual');
        [$outcome] = $this->approve($manager, 'set_enrolment_dates', ['course_id' => $this->course->id,
            'user_id' => $this->student->id, 'time_end' => ''], $enrolment, 'manager');
        $this->assertSame('executed', $outcome);
        $this->assertSame(0, $enrolment());
    }
}
