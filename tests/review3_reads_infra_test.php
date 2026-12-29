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

use local_pluginiaconnect\fixtures\integration_records;
use local_pluginiaconnect\local\guardrail\exposure_budget;
use local_pluginiaconnect\local\mcp\call_pipeline;
use local_pluginiaconnect\local\mcp\tool_registry;
use local_pluginiaconnect\local\oauth\authorization_request;
use local_pluginiaconnect\local\oauth\client_repository;
use local_pluginiaconnect\local\oauth\token_service;
use local_pluginiaconnect\local\policy\scope;
use local_pluginiaconnect\local\urls;
use local_pluginiaconnect\local\user_session;
use local_pluginiaconnect\output\consent_page;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/local/pluginiaconnect/tests/fixtures/integration_records.php');
require_once($CFG->dirroot . '/local/pluginiaconnect/tests/fixtures/mcp_fixture.php');
require_once($CFG->dirroot . '/local/pluginiaconnect/tests/fixtures/output_schema_check.php');
require_once(__DIR__ . '/fixtures/oauth_helper.php');
require_once($CFG->dirroot . '/cohort/lib.php');

#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\read\list_my_notifications::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\read\list_course_requests::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\read\list_course_enrolment_methods::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\read\get_my_activity_results::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\read\list_course_role_assignments::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\read\list_course_forums::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\output\consent_page::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\write_tool::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\connections::class)]
/**
 * Third review: scope and third-party data of the reads of students and managers, and the consent and
 * connection pages.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 *
 * @covers     \local_pluginiaconnect\local\tool\read\list_my_notifications
 * @covers     \local_pluginiaconnect\local\tool\read\list_course_requests
 * @covers     \local_pluginiaconnect\local\tool\read\list_course_enrolment_methods
 * @covers     \local_pluginiaconnect\local\tool\read\get_my_activity_results
 * @covers     \local_pluginiaconnect\local\tool\read\list_course_role_assignments
 * @covers     \local_pluginiaconnect\local\tool\read\list_course_forums
 * @covers     \local_pluginiaconnect\output\consent_page
 * @covers     \local_pluginiaconnect\local\tool\write_tool
 * @covers     \local_pluginiaconnect\local\connections
 */
final class review3_reads_infra_test extends \advanced_testcase {
    use oauth_helper;

    /** @var string[] Tools switched on for every profile. */
    private const TOOLS = [
        'list_my_notifications', 'list_course_requests', 'list_course_enrolment_methods', 'get_my_activity_results',
        'list_course_role_assignments', 'list_course_forums',
    ];

    /** @var \stdClass Site manager. */
    private \stdClass $manager;
    /** @var \stdClass Teacher of the course in scope. */
    private \stdClass $teacher;
    /** @var \stdClass Student of both courses. */
    private \stdClass $student;
    /** @var \stdClass Course in category A, in scope. */
    private \stdClass $course;
    /** @var \stdClass Course in category B, out of scope. */
    private \stdClass $outside;
    /** @var \core_course_category Category A. */
    private $cata;
    /** @var \core_course_category Category B, excluded from the connector. */
    private $catb;

    /**
     * Two categories, B excluded from the connector, with a course each.
     */
    protected function setUp(): void {
        global $DB;
        parent::setUp();
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $this->cata = $generator->create_category(['name' => 'Category A']);
        $this->catb = $generator->create_category(['name' => 'Category B']);
        $this->course = $generator->create_course(['fullname' => 'Biology', 'category' => $this->cata->id]);
        $this->outside = $generator->create_course(['fullname' => 'Secret course', 'category' => $this->catb->id]);
        $this->manager = $generator->create_user(['firstname' => 'Mona']);
        $generator->role_assign((int) $DB->get_field('role', 'id', ['shortname' => 'manager']), $this->manager->id);
        $this->teacher = $generator->create_and_enrol($this->course, 'editingteacher', ['firstname' => 'Tess']);
        $this->student = $generator->create_and_enrol($this->course, 'student', ['firstname' => 'Sam']);
        $generator->enrol_user($this->student->id, $this->outside->id, 'student');
        \local_pluginiaconnect_mcp_fixture::enable(['excludedcategories' => (string) $this->catb->id]);
        foreach (self::TOOLS as $tool) {
            foreach (['student', 'teacher', 'manager', 'admin'] as $profile) {
                set_config("tool_{$tool}_{$profile}", 1, 'local_pluginiaconnect');
            }
        }
    }

    /**
     * Runs a tool through the pipeline on a fresh connection of its own endpoint with every scope of the profile.
     *
     * @param \stdClass $user User.
     * @param string $tool Tool.
     * @param array $args Arguments.
     * @param string $profile Profile.
     * @return array [pipeline result, grant]
     */
    private function run_tool(\stdClass $user, string $tool, array $args, string $profile): array {
        $endpoint = tool_registry::endpoint_of(tool_registry::get($tool));
        [, $grant] = \local_pluginiaconnect_mcp_fixture::grant(
            $user->id,
            $profile,
            scope::max_for_profile($profile),
            ['resource' => urls::resource_for($endpoint)]
        );
        $result = call_pipeline::run($grant, user_session::load($grant), $tool, $args, \core\uuid::generate(), '192.0.2.7');
        \local_pluginiaconnect_output_schema_check::assert_valid($tool, $result->envelope);
        $this->assertFalse($result->iserror, "{$tool}: " . json_encode($result->envelope['error'] ?? null));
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
        return $this->run_tool($user, $tool, $args, $profile)[0]->envelope['data'];
    }

    /**
     * Notifications about a course out of scope are left out before paging; those sent by another person count
     * toward the exposure budget, those of the site do not.
     */
    public function test_notifications_follow_the_scope_and_count_senders(): void {
        global $DB;
        // The welcome messages of the enrolments are left aside.
        $DB->delete_records('notifications');
        $base = ['useridto' => $this->student->id, 'fullmessage' => 'Text', 'fullmessageformat' => FORMAT_PLAIN,
            'fullmessagehtml' => '', 'smallmessage' => 'Text', 'component' => 'mod_forum', 'eventtype' => 'posts'];
        $DB->insert_record('notifications', (object) ($base + ['useridfrom' => $this->teacher->id, 'subject' => 'In scope',
            'customdata' => json_encode(['courseid' => (int) $this->course->id, 'cmid' => 1]), 'timecreated' => 300]));
        $DB->insert_record('notifications', (object) ($base + ['useridfrom' => $this->teacher->id, 'subject' => 'Outside',
            'customdata' => json_encode(['courseid' => (int) $this->outside->id]), 'timecreated' => 400]));
        $DB->insert_record('notifications', (object) ($base + ['useridfrom' => \core_user::NOREPLY_USER,
            'subject' => 'From the site', 'customdata' => null, 'timecreated' => 200]));

        [$result, $grant] = $this->run_tool($this->student, 'list_my_notifications', [], 'student');
        $data = $result->envelope['data'];
        $this->assertSame(['In scope', 'From the site'], array_column($data['notifications'], 'subject'));
        $this->assertSame(2, $data['total']);
        $this->assertSame(1, exposure_budget::used($grant->grantid), 'Only the notification sent by a person counts');

        // Paged after filtering: the first page holds the newest notification in scope and points to the second one.
        [$result, $grant] = $this->run_tool($this->student, 'list_my_notifications', ['limit' => 1], 'student');
        $this->assertSame(['In scope'], array_column($result->envelope['data']['notifications'], 'subject'));
        $this->assertSame(2, $result->envelope['data']['total']);
        $cursor = $result->envelope['meta']['next_cursor'];
        $this->assertNotNull($cursor);
        [$result] = $this->run_tool($this->student, 'list_my_notifications', ['limit' => 1, 'cursor' => $cursor], 'student');
        $this->assertSame(['From the site'], array_column($result->envelope['data']['notifications'], 'subject'));
        $this->assertNull($result->envelope['meta']['next_cursor']);
    }

    /**
     * Course requests of a category out of scope are not listed, as approve_course_request does not find them.
     */
    public function test_course_requests_follow_the_scope(): void {
        global $DB;
        foreach ([[$this->cata, 'Astronomy', 'AST'], [$this->catb, 'Geology', 'GEO']] as [$category, $name, $short]) {
            $DB->insert_record('course_request', (object) ['fullname' => $name, 'shortname' => $short, 'summary' => '',
                'summaryformat' => FORMAT_HTML, 'category' => $category->id, 'reason' => 'Need it',
                'requester' => $this->teacher->id, 'password' => '']);
        }
        $data = $this->data($this->manager, 'list_course_requests', [], 'manager');
        $this->assertSame(1, $data['total']);
        $this->assertSame(['Astronomy'], array_column($data['requests'], 'full_name'));
        $this->assertSame('Category A', $data['requests'][0]['category']);
    }

    /**
     * A course link or a cohort sync without a name of its own does not reveal a course out of scope or a cohort
     * the caller may not view.
     */
    public function test_enrolment_method_names_do_not_leak(): void {
        $generator = $this->getDataGenerator();
        $linked = $generator->create_course(['fullname' => 'Linked course', 'category' => $this->cata->id]);
        $meta = enrol_get_plugin('meta');
        $meta->add_instance($this->course, ['customint1' => $this->outside->id]);
        $meta->add_instance($this->course, ['customint1' => $linked->id]);
        $hidden = $generator->create_cohort(['contextid' => \context_coursecat::instance($this->catb->id)->id,
            'name' => 'Secret cohort']);
        $open = $generator->create_cohort(['contextid' => \context_system::instance()->id, 'name' => 'Open cohort']);
        $cohort = enrol_get_plugin('cohort');
        $studentrole = (int) array_key_first(get_archetype_roles('student'));
        $cohort->add_instance($this->course, ['customint1' => $hidden->id, 'roleid' => $studentrole]);
        $cohort->add_instance($this->course, ['customint1' => $open->id, 'roleid' => $studentrole]);

        $data = $this->data($this->manager, 'list_course_enrolment_methods', ['course_id' => (int) $this->course->id], 'manager');
        $names = array_column($data['methods'], 'name');
        $text = json_encode($names);
        $this->assertStringNotContainsString('Secret course', $text);
        $this->assertStringNotContainsString('Secret cohort', $text);
        $this->assertStringContainsString('Linked course', $text);
        $this->assertStringContainsString('Open cohort', $text);
        $this->assertContains(get_string('pluginname', 'enrol_meta'), $names);
        $this->assertContains(get_string('pluginname', 'enrol_cohort'), $names);
    }

    /**
     * The number of attempts is withheld wherever their scores are.
     */
    public function test_attempt_count_is_withheld_with_the_scores(): void {
        // The lesson generator saves files as the current user; the pipeline installs the caller each time.
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $lesson = $generator->create_module('lesson', ['course' => (int) $this->course->id]);
        $data = $this->data($this->student, 'get_my_activity_results', ['activity_id' => (int) $lesson->cmid], 'student');
        $this->assertSame(0, $data['attempt_count']);

        $this->setAdminUser();
        // Lesson grades off in the course.
        $nogrades = $generator->create_course(['category' => $this->cata->id, 'showgrades' => 0]);
        $generator->enrol_user($this->student->id, $nogrades->id, 'student');
        $lesson = $generator->create_module('lesson', ['course' => (int) $nogrades->id]);
        $data = $this->data($this->student, 'get_my_activity_results', ['activity_id' => (int) $lesson->cmid], 'student');
        $this->assertArrayNotHasKey('attempt_count', $data);

        $this->setAdminUser();
        // H5P activity whose attempts the learner may not review.
        $h5p = $generator->create_module('h5pactivity', ['course' => (int) $this->course->id,
            'reviewmode' => \mod_h5pactivity\local\manager::REVIEWNONE]);
        $data = $this->data($this->student, 'get_my_activity_results', ['activity_id' => (int) $h5p->cmid], 'student');
        $this->assertArrayNotHasKey('attempt_count', $data);
        $this->assertSame([], $data['attempts']);
        $this->setAdminUser();
        $h5p = $generator->create_module('h5pactivity', ['course' => (int) $this->course->id,
            'reviewmode' => \mod_h5pactivity\local\manager::REVIEWCOMPLETION]);
        $data = $this->data($this->student, 'get_my_activity_results', ['activity_id' => (int) $h5p->cmid], 'student');
        $this->assertSame(0, $data['attempt_count']);
    }

    /**
     * Deleted users are left out before counting and paging.
     */
    public function test_role_assignments_leave_deleted_users_out(): void {
        global $DB;
        $generator = $this->getDataGenerator();
        $gone = $generator->create_user(['firstname' => 'Gone']);
        $studentrole = (int) array_key_first(get_archetype_roles('student'));
        $generator->role_assign($studentrole, $gone->id, \context_course::instance($this->course->id)->id);
        $DB->set_field('user', 'deleted', 1, ['id' => $gone->id]);

        $data = $this->data($this->manager, 'list_course_role_assignments', ['course_id' => (int) $this->course->id], 'manager');
        $this->assertSame(2, $data['total']);
        $this->assertSame(2, array_sum(array_column($data['roles'], 'holders')));
        $this->assertNotContains((int) $gone->id, array_column($data['assignments'], 'user_id'));
        // A page of one is never emptied by a deleted user.
        $data = $this->data(
            $this->manager,
            'list_course_role_assignments',
            ['course_id' => (int) $this->course->id, 'limit' => 1],
            'manager'
        );
        $this->assertCount(1, $data['assignments']);
    }

    /**
     * Whether a discussion can be started in a forum with separate groups is decided from the user's groups, never
     * from the group chosen in a browser session.
     */
    public function test_can_start_discussion_without_the_session(): void {
        global $SESSION;
        $generator = $this->getDataGenerator();
        $forum = $generator->create_module('forum', ['course' => (int) $this->course->id, 'name' => 'Group forum',
            'groupmode' => SEPARATEGROUPS]);
        $group = $generator->create_group(['courseid' => (int) $this->course->id]);
        $generator->create_group_member(['groupid' => $group->id, 'userid' => $this->student->id]);
        $loner = $generator->create_and_enrol($this->course, 'student', ['firstname' => 'Lone']);
        unset($SESSION->activegroup);

        $args = ['course_id' => (int) $this->course->id];
        $forums = array_column($this->data($this->student, 'list_course_forums', $args, 'student')['forums'], null, 'forum_id');
        $this->assertTrue($forums[(int) $forum->cmid]['can_start_discussion']);
        $forums = array_column($this->data($loner, 'list_course_forums', $args, 'student')['forums'], null, 'forum_id');
        $this->assertFalse($forums[(int) $forum->cmid]['can_start_discussion']);
        $this->assertFalse(isset($SESSION->activegroup), 'The session was read or written');
    }

    /**
     * The consent page ticks only the areas granted before on the same endpoint and, through the gateway, to the
     * same assistant.
     */
    public function test_previous_areas_are_those_of_the_same_endpoint_and_assistant(): void {
        global $DB;
        $this->enable_direct_mode();
        [$client] = $this->make_client();
        $user = $this->getDataGenerator()->create_user();
        $grant = static fn(int $clientid, string $resource, string $scopes, ?string $actorid = null) =>
            $DB->insert_record('local_pluginiaconnect_grant', (object) ['userid' => $user->id, 'clientid' => $clientid,
                'profile' => 'student', 'scopes' => $scopes, 'resource' => $resource, 'actorid' => $actorid, 'status' => 1,
                'timecreated' => time(), 'timelastused' => 0, 'timeabsoluteexpiry' => time() + DAYSECS]);
        $grant($client->id, urls::resource(), 'profile courses.read forums.read');
        $grant($client->id, urls::resource_extended(), 'profile notifications.read reports.read');

        $verifier = $this->make_verifier();
        $base = authorization_request::from_params($this->request_params($client, $verifier));
        $this->assertSame(['forums'], consent_page::previous_areas($base, (int) $user->id));
        $extended = authorization_request::from_params(
            $this->request_params($client, $verifier, ['resource' => urls::resource_extended()])
        );
        $areas = consent_page::previous_areas($extended, (int) $user->id);
        sort($areas);
        $this->assertSame(['notifications', 'reports'], $areas);

        // Through the gateway every assistant shares one client: only the grants of the same assistant count.
        $gateway = client_repository::save_gateway_client('gateway-secret-0123456789abcdef0123');
        set_config('gatewayenabled', 1, 'local_pluginiaconnect');
        $grant($gateway->id, urls::resource_extended(), 'profile reports.read', 'claude');
        $grant($gateway->id, urls::resource_extended(), 'profile notifications.read', 'chatgpt');
        $request = authorization_request::from_params($this->request_params($gateway, $verifier, [
            'resource' => urls::resource_extended(), 'pc_actor_id' => 'chatgpt',
        ]));
        $this->assertSame(['notifications'], consent_page::previous_areas($request, (int) $user->id));
    }

    /**
     * Somebody who connects again after the site closed the connection by itself (it ran out) finds the boxes as
     * they left them. After disconnecting, or after an administrator or the application closed the connection, every
     * box starts empty.
     */
    public function test_previous_areas_after_the_site_closed_the_connection(): void {
        global $DB;
        $this->enable_direct_mode();
        [$client] = $this->make_client();
        $user = $this->getDataGenerator()->create_user();
        $userid = (int) $user->id;
        $table = 'local_pluginiaconnect_grant';
        $now = time();
        $closed = static fn(string $scopes, string $by, int $when, ?string $resource = null, ?int $owner = null): int =>
            (int) $DB->insert_record($table, (object) ['userid' => $owner ?? $userid, 'clientid' => $client->id,
                'profile' => 'student', 'scopes' => $scopes, 'resource' => $resource ?? urls::resource(), 'status' => 0,
                'revokedby' => $by, 'timerevoked' => $when, 'timecreated' => $now - 90 * DAYSECS, 'timelastused' => 0,
                'timeabsoluteexpiry' => $now + 90 * DAYSECS]);
        $request = authorization_request::from_params($this->request_params($client, $this->make_verifier()));
        $areas = static function () use ($request, $userid): array {
            $areas = consent_page::previous_areas($request, $userid);
            sort($areas);
            return $areas;
        };

        // The clean-up closed it: the same boxes as before. The scheduled task does it this way.
        $idle = integration_records::grant($userid, (int) $client->id);
        $DB->set_field($table, 'scopes', 'profile courses.read forums.read offline_access', ['id' => $idle]);
        $DB->set_field($table, 'resource', urls::resource(), ['id' => $idle]);
        $this->assertSame(['forums'], $areas());
        $DB->set_field('local_pluginiaconnect_token', 'timeexpires', $now - HOURSECS, ['grantid' => $idle]);
        token_service::cleanup_expired();
        $this->assertEquals(0, $DB->get_field($table, 'status', ['id' => $idle]));
        $this->assertSame(['forums'], $areas());
        // Only the last one that the site closed, not every one it ever closed.
        $DB->set_field($table, 'timerevoked', $now - DAYSECS, ['id' => $idle]);
        $closed('profile reports.read', 'system', $now - 2 * DAYSECS);
        $this->assertSame(['forums'], $areas());
        // Connections to another address or of another person say nothing here.
        $closed('profile notifications.read', 'system', $now, urls::resource_extended());
        $closed('profile reports.read', 'system', $now, null, (int) $this->getDataGenerator()->create_user()->id);
        $this->assertSame(['forums'], $areas());

        // Ended later by the person, by an administrator, by the application or for a key used twice: empty boxes,
        // even though an older connection was closed by the site.
        foreach (['user', 'admin', 'client', 'reuse'] as $by) {
            $last = $closed('profile reports.read notes.write', $by, $now - HOURSECS);
            $this->assertSame([], $areas(), $by);
            $DB->delete_records($table, ['id' => $last]);
            $this->assertSame(['forums'], $areas());
        }

        // A connection that is open decides alone.
        $closed('profile reports.read', 'system', $now + 5);
        $open = integration_records::grant($userid, (int) $client->id);
        $DB->set_field($table, 'scopes', 'profile calendar.write', ['id' => $open]);
        $DB->set_field($table, 'resource', urls::resource(), ['id' => $open]);
        $this->assertSame(['calendar'], $areas());
    }

    /**
     * Extended write tools do not promise a status tool that may be off; standard ones keep their text.
     */
    public function test_extended_write_tools_do_not_promise_a_tool_that_may_be_off(): void {
        $extended = 0;
        $standard = 0;
        foreach (tool_registry::base() as $name => $class) {
            $description = (string) tool_registry::describe($class)['description'];
            if (str_contains($description, "'get_extended_action_status'")) {
                $extended++;
                $this->assertStringContainsString(
                    "The outcome is shown on that page of the site; if the tool 'get_extended_action_status' is available, "
                        . 'it returns it.',
                    $description,
                    $name
                );
            }
            if (str_contains($description, "The tool 'get_pending_action_status' returns the outcome.")) {
                $standard++;
            }
        }
        $this->assertGreaterThan(0, $extended);
        $this->assertGreaterThan(0, $standard);
    }

    /**
     * A connection whose resource names neither endpoint is not shown as the standard one.
     */
    public function test_connection_of_an_unknown_resource_is_not_standard(): void {
        global $DB;
        [, $grant] = \local_pluginiaconnect_mcp_fixture::grant($this->student->id, 'student', ['profile', 'courses.read']);
        $DB->set_field('local_pluginiaconnect_grant', 'resource', 'https://elsewhere.example/mcp.php', ['id' => $grant->grantid]);
        $rows = array_column(local\connections::for_user((int) $this->student->id), null, 'id');
        $row = $rows[$grant->grantid];
        $this->assertSame('unknown', $row['endpoint']);
        $this->assertNotSame(get_string('connection_endpoint_base', 'local_pluginiaconnect'), $row['endpointname']);
        $expected = get_string_manager()->string_exists('connection_endpoint_unknown', 'local_pluginiaconnect')
            ? get_string('connection_endpoint_unknown', 'local_pluginiaconnect')
            : get_string('profile_unknown', 'local_pluginiaconnect');
        $this->assertSame($expected, $row['endpointname']);
    }
}
