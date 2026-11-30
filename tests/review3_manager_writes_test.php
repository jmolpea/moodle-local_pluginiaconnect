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
use local_pluginiaconnect\local\guardrail\rate_limiter;
use local_pluginiaconnect\local\mcp\call_pipeline;
use local_pluginiaconnect\local\policy\scope;
use local_pluginiaconnect\local\tool\write\send_message_to_cohort;
use local_pluginiaconnect\local\tool\write\send_message_to_participants;
use local_pluginiaconnect\local\urls;
use local_pluginiaconnect\local\user_session;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/local/pluginiaconnect/tests/fixtures/mcp_fixture.php');
require_once($CFG->dirroot . '/local/pluginiaconnect/tests/fixtures/output_schema_check.php');

#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\write\add_cohort_member::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\write\set_enrolment_method_status::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\write\set_enrolment_dates::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\write\move_course_to_category::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\write\update_user_profile_fields::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\write\confirm_user_account::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\write\post_site_announcement::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\write\create_cohort::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\write\send_message_to_cohort::class)]
/**
 * Review 3 of the manager and administrator writes of the extended connection: meta links, category enrolment, cohort
 * uses, locked profile fields, confirmation by the authentication plugin, summaries that stay stable, budgets of
 * messages per user, and no pending action for a change that changes nothing.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 *
 * @covers     \local_pluginiaconnect\local\tool\write\add_cohort_member
 * @covers     \local_pluginiaconnect\local\tool\write\set_enrolment_method_status
 * @covers     \local_pluginiaconnect\local\tool\write\set_enrolment_dates
 * @covers     \local_pluginiaconnect\local\tool\write\move_course_to_category
 * @covers     \local_pluginiaconnect\local\tool\write\update_user_profile_fields
 * @covers     \local_pluginiaconnect\local\tool\write\confirm_user_account
 * @covers     \local_pluginiaconnect\local\tool\write\post_site_announcement
 * @covers     \local_pluginiaconnect\local\tool\write\create_cohort
 * @covers     \local_pluginiaconnect\local\tool\write\send_message_to_cohort
 */
final class review3_manager_writes_test extends \advanced_testcase {
    /** @var string[] Tools of this review. */
    private const TOOLS = [
        'add_cohort_member', 'set_enrolment_method_status', 'set_enrolment_dates', 'move_course_to_category',
        'update_user_profile_fields', 'confirm_user_account', 'post_site_announcement', 'create_cohort',
        'send_message_to_cohort',
    ];

    /** @var \stdClass A second administrator, who runs the calls. */
    private \stdClass $admin;
    /** @var \stdClass Course. */
    private \stdClass $course;
    /** @var \stdClass Student of the course. */
    private \stdClass $student;

    /**
     * A second administrator, a course with a student and the tools switched on.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $this->admin = $generator->create_user(['firstname' => 'Ada']);
        set_config('siteadmins', get_config('core', 'siteadmins') . ',' . $this->admin->id);
        $this->course = $generator->create_course(['fullname' => 'Physics']);
        $this->student = $generator->create_and_enrol($this->course, 'student', ['firstname' => 'Sam']);
        \local_pluginiaconnect_mcp_fixture::enable();
        foreach (self::TOOLS as $tool) {
            foreach (['manager', 'admin'] as $profile) {
                set_config("tool_{$tool}_{$profile}", 1, 'local_pluginiaconnect');
            }
        }
    }

    /**
     * A grant of the extended connection with every scope of the administrator profile.
     *
     * @return \local_pluginiaconnect\local\oauth\grant_context
     */
    private function grant() {
        [, $grant] = \local_pluginiaconnect_mcp_fixture::grant(
            $this->admin->id,
            'admin',
            scope::max_for_profile('admin'),
            ['resource' => urls::resource_for(urls::ENDPOINT_EXTENDED)]
        );
        return $grant;
    }

    /**
     * Runs a tool through the pipeline as the second administrator.
     *
     * @param string $tool Tool.
     * @param array $args Arguments.
     * @param mixed $grant Grant; a fresh one when null.
     * @return \local_pluginiaconnect\local\mcp\pipeline_result
     */
    private function run_tool(string $tool, array $args, $grant = null) {
        $grant = $grant ?? $this->grant();
        $result = call_pipeline::run($grant, user_session::load($grant), $tool, $args, \core\uuid::generate(), '192.0.2.7');
        \local_pluginiaconnect_output_schema_check::assert_valid($tool, $result->envelope);
        return $result;
    }

    /**
     * Error code of a call that must fail.
     *
     * @param string $tool Tool.
     * @param array $args Arguments.
     * @return string
     */
    private function code(string $tool, array $args): string {
        $result = $this->run_tool($tool, $args);
        $this->assertTrue($result->iserror, "{$tool} should have failed: " . json_encode($result->envelope));
        return (string) $result->error_code();
    }

    /**
     * Requests a change and returns the pending answer.
     *
     * @param string $tool Tool.
     * @param array $args Arguments.
     * @param mixed $grant Grant.
     * @return array Data of the pending answer.
     */
    private function request(string $tool, array $args, $grant = null): array {
        $result = $this->run_tool($tool, $args, $grant);
        $this->assertFalse($result->iserror, "{$tool}: " . json_encode($result->envelope['error'] ?? null));
        $this->assertSame('approval_pending', $result->envelope['status'], $tool);
        return $result->envelope['data'];
    }

    /**
     * Approves a pending action with the summary the user saw when it was requested.
     *
     * @param array $data Data of the pending answer.
     * @return string Outcome.
     */
    private function approve(array $data): string {
        $this->setUser($this->admin);
        [$outcome] = approval_service::approve(
            (int) $data['action_id'],
            $this->admin,
            hash('sha256', (string) $data['summary']),
            \core\uuid::generate(),
            null
        );
        $this->setUser(null);
        return $outcome;
    }

    /**
     * Adds a course meta link that makes a course the parent of another one, without syncing anything.
     *
     * @param int $parentid Parent course.
     * @return void
     */
    private function meta_link(int $parentid): void {
        global $DB;
        $child = $this->getDataGenerator()->create_course();
        $DB->insert_record('enrol', (object) ['enrol' => 'meta', 'courseid' => $child->id, 'customint1' => $parentid,
            'status' => ENROL_INSTANCE_DISABLED, 'sortorder' => 9, 'timecreated' => time(), 'timemodified' => time()]);
    }

    /**
     * Adding a cohort member: courses out of scope, meta links and self enrolment restricted to the cohort are
     * refused; a member already in it is not proposed; the target is a local account; the summary says when cohort
     * sync is off.
     */
    public function test_add_cohort_member(): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/cohort/lib.php');
        $generator = $this->getDataGenerator();
        $without = implode(',', array_diff(explode(',', $CFG->enrol_plugins_enabled), ['cohort']));
        set_config('enrol_plugins_enabled', $without . ',cohort');
        $studentrole = (int) $DB->get_field('role', 'id', ['shortname' => 'student']);
        $cohort = $generator->create_cohort(['name' => 'Year 1']);
        enrol_get_plugin('cohort')->add_instance($this->course, ['customint1' => $cohort->id, 'roleid' => $studentrole]);
        $user = $generator->create_user();
        $args = ['cohort_id' => (int) $cohort->id, 'user_id' => (int) $user->id];

        // Cohort sync switched off: nothing is enrolled now, and the summary says so.
        set_config('enrol_plugins_enabled', $without);
        $data = $this->request('add_cohort_member', $args);
        $this->assertStringContainsString('no enrolment happens now', $data['summary']);
        $this->assertStringNotContainsString('This enrols them', $data['summary']);
        set_config('enrol_plugins_enabled', $without . ',cohort');
        $this->assertStringContainsString('This enrols them in 1 course(s)', $this->request('add_cohort_member', $args)['summary']);

        // A synchronised course out of the scope of the connector.
        set_config('excludedcourses', $this->course->id, 'local_pluginiaconnect');
        $this->assertSame('conflict', $this->code('add_cohort_member', $args));
        unset_config('excludedcourses', 'local_pluginiaconnect');

        // A synchronised course that is the parent of a meta link, even a disabled one.
        $this->meta_link((int) $this->course->id);
        $this->assertSame('conflict', $this->code('add_cohort_member', $args));
        $DB->delete_records('enrol', ['enrol' => 'meta', 'customint1' => $this->course->id]);

        // A self enrolment restricted to the cohort is another use of it.
        $selfcohort = $generator->create_cohort(['name' => 'Self only']);
        enrol_get_plugin('self')->add_instance($generator->create_course(), ['customint5' => $selfcohort->id,
            'status' => ENROL_INSTANCE_DISABLED]);
        $this->assertSame('conflict', $this->code('add_cohort_member', ['cohort_id' => (int) $selfcohort->id,
            'user_id' => (int) $user->id]));

        // Accounts that cannot be changed through the connector: one answer for all of them.
        $remote = $generator->create_user();
        $DB->set_field('user', 'mnethostid', (int) $CFG->mnet_localhost_id + 100, ['id' => $remote->id]);
        foreach ([(int) $remote->id, (int) get_admin()->id, (int) $this->admin->id, 999999] as $userid) {
            $this->assertSame('not_found', $this->code('add_cohort_member', ['cohort_id' => (int) $cohort->id,
                'user_id' => $userid]), (string) $userid);
        }

        // Applied once; a second request changes nothing and is refused, while a replay of the first is not.
        $grant = $this->grant();
        $keyed = $args + ['idempotency_key' => 'review3-cohort'];
        $data = $this->request('add_cohort_member', $keyed, $grant);
        $this->assertSame('executed', $this->approve($data));
        $this->assertTrue($DB->record_exists('cohort_members', ['cohortid' => $cohort->id, 'userid' => $user->id]));
        $this->assertTrue(is_enrolled(\context_course::instance($this->course->id), $user));
        $replay = $this->run_tool('add_cohort_member', $keyed, $grant);
        $this->assertFalse($replay->iserror, json_encode($replay->envelope));
        $this->assertSame((int) $data['action_id'], (int) $replay->envelope['data']['action_id']);
        $pending = $DB->count_records(action_store::TABLE, ['status' => 'pending']);
        $this->assertSame('conflict', $this->code('add_cohort_member', $args));
        $this->assertSame($pending, $DB->count_records(action_store::TABLE, ['status' => 'pending']));
    }

    /**
     * Enrolment methods: no request for the state they already have, and none in a course that is the parent of a
     * meta link.
     */
    public function test_set_enrolment_method_status(): void {
        global $DB;
        $manual = (int) $DB->get_field('enrol', 'id', ['courseid' => $this->course->id, 'enrol' => 'manual']);
        $args = ['course_id' => (int) $this->course->id, 'method_id' => $manual];
        $this->assertSame('conflict', $this->code('set_enrolment_method_status', $args + ['enabled' => true]));
        $this->assertStringContainsString('1 person(s)', $this->request('set_enrolment_method_status', $args
            + ['enabled' => false])['summary']);
        $this->meta_link((int) $this->course->id);
        $this->assertSame('conflict', $this->code('set_enrolment_method_status', $args + ['enabled' => false]));
        $this->assertSame(ENROL_INSTANCE_ENABLED, (int) $DB->get_field('enrol', 'status', ['id' => $manual]));
    }

    /**
     * Enrolment dates: no request for the dates the enrolment already has, and none in a course that is the parent of
     * a meta link.
     */
    public function test_set_enrolment_dates(): void {
        $args = ['course_id' => (int) $this->course->id, 'user_id' => (int) $this->student->id];
        $this->assertSame('conflict', $this->code('set_enrolment_dates', $args + ['time_end' => '']));
        $this->request('set_enrolment_dates', $args + ['time_end' => '2030-01-01T00:00:00+00:00']);
        $this->meta_link((int) $this->course->id);
        $this->assertSame('conflict', $this->code('set_enrolment_dates', $args + ['time_end' => '2030-01-01T00:00:00+00:00']));
    }

    /**
     * Moving a course with a category enrolment method is refused while that plugin is on.
     */
    public function test_move_course_with_category_enrolment(): void {
        global $CFG, $DB;
        $destination = $this->getDataGenerator()->create_category();
        $DB->insert_record('enrol', (object) ['enrol' => 'category', 'courseid' => $this->course->id,
            'status' => ENROL_INSTANCE_ENABLED, 'sortorder' => 9, 'timecreated' => time(), 'timemodified' => time()]);
        $args = ['course_id' => (int) $this->course->id, 'category_id' => (int) $destination->id];
        $plugins = $CFG->enrol_plugins_enabled;
        set_config('enrol_plugins_enabled', $plugins . ',category');
        $this->assertSame('conflict', $this->code('move_course_to_category', $args));
        set_config('enrol_plugins_enabled', $plugins);
        $this->request('move_course_to_category', $args);
    }

    /**
     * Profile fields: locked once they have a value, the countries of the site, and the warning of a field the
     * authentication plugin copies at each sign-in.
     */
    public function test_update_user_profile_fields(): void {
        $generator = $this->getDataGenerator();
        set_config('field_lock_city', 'unlockedifempty', 'auth_manual');
        $withcity = $generator->create_user(['city' => 'Lyon']);
        $nocity = $generator->create_user(['city' => '']);
        $this->assertSame('conflict', $this->code('update_user_profile_fields', ['user_id' => (int) $withcity->id,
            'city' => 'Madrid']));
        $this->request('update_user_profile_fields', ['user_id' => (int) $nocity->id, 'city' => 'Madrid']);
        unset_config('field_lock_city', 'auth_manual');

        set_config('allcountrycodes', 'ES,FR');
        $this->assertSame('validation_error', $this->code('update_user_profile_fields', ['user_id' => (int) $nocity->id,
            'country' => 'DE']));
        $this->request('update_user_profile_fields', ['user_id' => (int) $nocity->id, 'country' => 'ES']);
        unset_config('allcountrycodes');

        set_config('passtype', 'plaintext', 'auth_db');
        set_config('field_updatelocal_city', 'onlogin', 'auth_db');
        set_config('field_lock_city', 'unlocked', 'auth_db');
        $external = $generator->create_user(['auth' => 'db', 'city' => 'Lyon']);
        $data = $this->request('update_user_profile_fields', ['user_id' => (int) $external->id, 'city' => 'Rome']);
        $this->assertStringContainsString('replaces city with its own value at the next sign-in', $data['summary']);
        $data = $this->request('update_user_profile_fields', ['user_id' => (int) $external->id, 'department' => 'HR']);
        $this->assertStringNotContainsString('next sign-in', $data['summary']);
    }

    /**
     * Confirming an account: refused for an authentication plugin without confirmation; the summary does not promise
     * a sign-in to a suspended account.
     */
    public function test_confirm_user_account(): void {
        $generator = $this->getDataGenerator();
        $nologin = $generator->create_user(['auth' => 'nologin', 'confirmed' => 0]);
        $this->assertSame('conflict', $this->code('confirm_user_account', ['user_id' => (int) $nologin->id]));
        $suspended = $generator->create_user(['auth' => 'email', 'confirmed' => 0, 'suspended' => 1]);
        $summary = $this->request('confirm_user_account', ['user_id' => (int) $suspended->id])['summary'];
        $this->assertStringContainsString('stays suspended', $summary);
        $this->assertStringNotContainsString('will be able to sign in', $summary);
        set_config('auth', 'email');
        $active = $generator->create_user(['auth' => 'email', 'confirmed' => 0]);
        $data = $this->request('confirm_user_account', ['user_id' => (int) $active->id]);
        $this->assertStringContainsString('will be able to sign in', $data['summary']);
        $this->assertSame('executed', $this->approve($data));
    }

    /**
     * A site announcement: no live count of accounts in the summary, so a new account does not void the approval.
     */
    public function test_post_site_announcement_summary_is_stable(): void {
        global $DB;
        if (!$DB->record_exists('forum', ['course' => SITEID, 'type' => 'news'])) {
            $this->getDataGenerator()->create_module('forum', ['course' => SITEID, 'type' => 'news']);
        }
        $data = $this->request('post_site_announcement', ['subject' => 'Maintenance', 'message' => 'Sunday.']);
        $this->assertStringNotContainsString('active accounts', $data['summary']);
        $this->getDataGenerator()->create_user();
        $this->assertSame('executed', $this->approve($data));
    }

    /**
     * A new cohort: the whole stored description is in the summary.
     */
    public function test_create_cohort_shows_the_whole_description(): void {
        $description = str_repeat('Long description. ', 100) . 'END';
        $data = $this->request('create_cohort', ['name' => 'Year 3', 'description' => $description]);
        $this->assertStringContainsString(trim($description) . "'", $data['summary']);
    }

    /**
     * Messages to a cohort: the members are capped before anything else, the recipients are charged after the send
     * to the connection and to the user, and the budget of the user follows them to a new connection.
     */
    public function test_send_message_to_cohort_budgets(): void {
        global $CFG;
        require_once($CFG->dirroot . '/cohort/lib.php');
        set_config('messaging', 1);
        set_config('messagingallusers', 1);
        $generator = $this->getDataGenerator();
        $cohort = $generator->create_cohort(['name' => 'Small']);
        for ($i = 0; $i < 2; $i++) {
            $member = $generator->create_user();
            set_user_preference('message_blocknoncontacts', \core_message\api::MESSAGE_PRIVACY_SITE, $member);
            cohort_add_member($cohort->id, $member->id);
        }
        $args = ['cohort_id' => (int) $cohort->id, 'message' => 'Hello'];
        $user = (string) $this->admin->id;
        $grant = $this->grant();
        $data = $this->request('send_message_to_cohort', $args, $grant);
        $this->assertSame(0, rate_limiter::current(send_message_to_cohort::USER_BUCKET, $user, DAYSECS));
        $sink = $this->redirectMessages();
        $this->assertSame('executed', $this->approve($data));
        $sink->close();
        $this->assertSame(2, rate_limiter::current(send_message_to_cohort::USER_BUCKET, $user, DAYSECS));
        $this->assertSame(2, rate_limiter::current('message_recipients', (string) $grant->grantid, DAYSECS));

        // The budget of the user is spent on another connection: a fresh connection does not reset it.
        for ($i = 2; $i < send_message_to_participants::DAILY_RECIPIENTS; $i++) {
            rate_limiter::hit(send_message_to_cohort::USER_BUCKET, $user, PHP_INT_MAX, DAYSECS);
        }
        $this->assertSame('limit_exceeded', $this->code('send_message_to_cohort', $args));

        // A cohort above the cap is refused even when none of its members would accept the message.
        $big = $generator->create_cohort(['name' => 'Everyone']);
        for ($i = 0; $i <= send_message_to_cohort::MAX_RECIPIENTS; $i++) {
            cohort_add_member($big->id, $generator->create_user()->id);
        }
        set_config('messagingallusers', 0);
        $this->assertSame('limit_exceeded', $this->code('send_message_to_cohort', ['cohort_id' => (int) $big->id,
            'message' => 'Hello']));
    }
}
