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
use local_pluginiaconnect\local\tool\write\approve_data_export_request;
use local_pluginiaconnect\local\tool\write\deny_data_request;
use local_pluginiaconnect\local\urls;
use local_pluginiaconnect\local\user_session;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/local/pluginiaconnect/tests/fixtures/mcp_fixture.php');
require_once($CFG->dirroot . '/local/pluginiaconnect/tests/fixtures/output_schema_check.php');

#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\write\confirm_user_account::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\write\resend_confirmation_email::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\write\unlock_user_account::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\write\update_user_profile_fields::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\write\deny_data_request::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\write\approve_data_export_request::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\site_user_target::class)]
/**
 * Sixth batch of amendment 3 (encargo 1126-06), in the extended connection (D31): the writes of the administrator on
 * accounts and data requests, always with approval on the site.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 *
 * @covers     \local_pluginiaconnect\local\tool\write\confirm_user_account
 * @covers     \local_pluginiaconnect\local\tool\write\resend_confirmation_email
 * @covers     \local_pluginiaconnect\local\tool\write\unlock_user_account
 * @covers     \local_pluginiaconnect\local\tool\write\update_user_profile_fields
 * @covers     \local_pluginiaconnect\local\tool\write\deny_data_request
 * @covers     \local_pluginiaconnect\local\tool\write\approve_data_export_request
 * @covers     \local_pluginiaconnect\local\tool\site_user_target
 */
final class mcp_amendment3_fs6_test extends \advanced_testcase {
    /** @var array Tool => scope. All of them administrator writes with approval. */
    private const TOOLS = [
        'confirm_user_account' => 'admin.write',
        'resend_confirmation_email' => 'admin.write',
        'unlock_user_account' => 'admin.write',
        'update_user_profile_fields' => 'admin.write',
        'deny_data_request' => 'privacy.write',
        'approve_data_export_request' => 'privacy.write',
    ];

    /** @var \stdClass A second administrator, who runs the calls. */
    private \stdClass $admin;

    /**
     * A second administrator and the new tools switched on.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        // The approval notices go out by e-mail on some databases (4.5 with MariaDB): never a real e-mail.
        $this->redirectEmails();
        $this->admin = $this->getDataGenerator()->create_user(['firstname' => 'Ada']);
        set_config('siteadmins', get_config('core', 'siteadmins') . ',' . $this->admin->id);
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
    private function grant(\stdClass $user, string $profile = 'admin', string $endpoint = urls::ENDPOINT_EXTENDED) {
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
     * @param mixed $grant Grant; a fresh one of the extended connection when null.
     * @return \local_pluginiaconnect\local\mcp\pipeline_result
     */
    private function run_tool(\stdClass $user, string $tool, array $args, string $profile = 'admin', $grant = null) {
        $grant = $grant ?? $this->grant($user, $profile);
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
     * Error code of a call that must fail.
     *
     * @param \stdClass $user User.
     * @param string $tool Tool.
     * @param array $args Arguments.
     * @param string $profile Profile.
     * @param mixed $grant Grant.
     * @return string
     */
    private function code(\stdClass $user, string $tool, array $args, string $profile = 'admin', $grant = null): string {
        $result = $this->run_tool($user, $tool, $args, $profile, $grant);
        $this->assertTrue($result->iserror, "{$tool} should have failed: " . json_encode($result->envelope));
        return (string) $result->error_code();
    }

    /**
     * Requests a change, checks nothing changed while pending, approves it and returns the outcome.
     *
     * @param string $tool Tool.
     * @param array $args Arguments.
     * @param callable $state What the change alters.
     * @return array [outcome, summary]
     */
    private function approve(string $tool, array $args, callable $state): array {
        $before = $state();
        $result = $this->run_tool($this->admin, $tool, $args);
        $this->assertFalse($result->iserror, "{$tool}: " . json_encode($result->envelope['error'] ?? null));
        $this->assertSame('approval_pending', $result->envelope['status'], $tool);
        $this->assertSame($before, $state(), "{$tool} changed something before approval");
        $data = $result->envelope['data'];
        $this->setUser($this->admin);
        $action = approval_service::load((int) $data['action_id'], (int) $this->admin->id);
        $hash = hash('sha256', approval_service::current_summary($action, $this->admin));
        [$outcome] = approval_service::approve((int) $action->id, $this->admin, $hash, \core\uuid::generate(), null);
        $this->setUser(null);
        return [$outcome, $data['summary']];
    }

    /**
     * Every tool is of the extended connection, starts off, needs approval, is unknown on the standard connection and
     * is refused to a manager; the new scopes never reach the standard connection.
     */
    public function test_catalogue_entries(): void {
        $manager = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->role_assign(
            (int) $GLOBALS['DB']->get_field('role', 'id', ['shortname' => 'manager']),
            $manager->id
        );
        foreach (self::TOOLS as $tool => $scopename) {
            $class = tool_registry::base()[$tool] ?? null;
            $this->assertNotNull($class, $tool);
            $this->assertSame(urls::ENDPOINT_EXTENDED, tool_registry::endpoint_of($class), $tool);
            $requirement = $class::requirement();
            $this->assertSame('admin', $requirement->profile, $tool);
            $this->assertSame($scopename, $requirement->scope, $tool);
            $this->assertTrue($requirement->write, $tool);
            $this->assertSame(tool_requirement::APPROVAL_APPROVAL, $requirement->approval, $tool);
            $this->assertArrayNotHasKey('confirm_token', $class::definition()->properties, $tool);
            $this->assertArrayHasKey('idempotency_key', $class::definition()->properties, $tool);
            foreach ([null, 'claude', site_policy::ACTOR_COWORK] as $actor) {
                $this->assertSame(tool_requirement::APPROVAL_APPROVAL, site_policy::approval_mode($tool, $actor), $tool);
            }
            $description = tool_registry::describe($class)['description'];
            $this->assertStringContainsString('get_extended_action_status', $description, $tool);
            unset_config("tool_{$tool}_admin", 'local_pluginiaconnect');
            $this->assertFalse(site_policy::is_tool_enabled($tool, 'admin'), "{$tool} starts off (D23)");
            set_config("tool_{$tool}_admin", 1, 'local_pluginiaconnect');
            $base = $this->grant($this->admin, 'admin', urls::ENDPOINT_BASE);
            $this->assertSame('not_found', $this->code($this->admin, $tool, ['user_id' => 2, 'request_id' => 1], 'admin', $base));
            $this->assertNotSame('', $this->code($manager, $tool, [], 'manager'), $tool);
        }
        foreach (['admin.write', 'privacy.write'] as $name) {
            $this->assertTrue(scope::is_valid($name), $name);
            $this->assertTrue(scope::is_write($name), $name);
            $this->assertNotNull(scope::area_of($name), $name);
            $this->assertNotContains($name, site_policy::advertised_scopes(urls::ENDPOINT_BASE), $name);
            $this->assertNotContains($name, scope::max_for_profile('manager'), $name);
        }
        $this->assertLessThanOrEqual(
            tool_registry::MAX_PER_CONNECTION,
            count(tool_registry::all_for_endpoint(urls::ENDPOINT_EXTENDED))
        );
    }

    /**
     * Confirmation and the confirmation e-mail: only accounts waiting for it, never an administrator nor oneself.
     */
    public function test_confirm_and_resend(): void {
        global $DB;
        $user = $this->getDataGenerator()->create_user(['auth' => 'email', 'confirmed' => 0, 'secret' => 'abcdef123456']);
        $sink = $this->redirectEmails();
        [$outcome, $summary] = $this->approve(
            'resend_confirmation_email',
            ['user_id' => (int) $user->id],
            fn() => 0
        );
        $this->assertSame('executed', $outcome);
        // Only the confirmation e-mail goes to the account. The approval notice to the administrator may reach the sink
        // too, depending on the database (it does on MariaDB).
        $tothem = array_filter($sink->get_messages(), fn($message) => $message->to === $user->email);
        $this->assertCount(1, $tothem);
        $this->assertStringNotContainsString('abcdef123456', $summary);
        $sink->clear();
        $confirmed = fn() => (int) $DB->get_field('user', 'confirmed', ['id' => $user->id]);
        [$outcome, $summary] = $this->approve('confirm_user_account', ['user_id' => (int) $user->id], $confirmed);
        $this->assertSame('executed', $outcome);
        $this->assertStringContainsString('Currently not confirmed', $summary);
        $this->assertStringNotContainsString('abcdef123456', $summary);
        $this->assertSame(1, $confirmed());
        $this->assertSame('conflict', $this->code($this->admin, 'confirm_user_account', ['user_id' => (int) $user->id]));
        $this->assertSame('conflict', $this->code($this->admin, 'resend_confirmation_email', ['user_id' => (int) $user->id]));
        foreach ([(int) get_admin()->id, (int) $this->admin->id, 999999] as $userid) {
            $this->assertSame('not_found', $this->code($this->admin, 'confirm_user_account', ['user_id' => $userid]));
        }
    }

    /**
     * Unlocking: only a locked account; the password stays.
     */
    public function test_unlock_user_account(): void {
        global $CFG, $DB;
        require_once($CFG->libdir . '/authlib.php');
        set_config('lockoutthreshold', 3);
        $user = $this->getDataGenerator()->create_user();
        $this->assertSame('conflict', $this->code($this->admin, 'unlock_user_account', ['user_id' => (int) $user->id]));
        login_lock_account($user);
        $password = $DB->get_field('user', 'password', ['id' => $user->id]);
        [$outcome, $summary] = $this->approve(
            'unlock_user_account',
            ['user_id' => (int) $user->id],
            fn() => login_is_lockedout($DB->get_record('user', ['id' => $user->id]))
        );
        $this->assertSame('executed', $outcome);
        $this->assertStringContainsString('Currently locked', $summary);
        $this->assertFalse(login_is_lockedout($DB->get_record('user', ['id' => $user->id])));
        $this->assertSame($password, $DB->get_field('user', 'password', ['id' => $user->id]));
        $this->assertSame('not_found', $this->code($this->admin, 'unlock_user_account', ['user_id' => (int) get_admin()->id]));
    }

    /**
     * Profile fields: only the closed list, previous and new value in the summary, known countries only.
     */
    public function test_update_user_profile_fields(): void {
        global $DB;
        $user = $this->getDataGenerator()->create_user(['city' => 'Lyon', 'country' => 'FR', 'department' => 'Sales']);
        $state = fn() => (array) $DB->get_record('user', ['id' => $user->id], 'city, country, department, institution, email');
        [$outcome, $summary] = $this->approve('update_user_profile_fields', ['user_id' => (int) $user->id,
            'city' => 'Madrid', 'country' => 'es', 'department' => '<b>HR</b>'], $state);
        $this->assertSame('executed', $outcome);
        $this->assertStringContainsString("city from 'Lyon' to 'Madrid'", $summary);
        $this->assertStringContainsString('activities restricted by user profile', $summary);
        $after = $state();
        $this->assertSame('Madrid', $after['city']);
        $this->assertSame('ES', $after['country']);
        $this->assertStringNotContainsString('<b>', $after['department']);
        $this->assertSame($user->email, $after['email']);
        $this->assertSame('validation_error', $this->code($this->admin, 'update_user_profile_fields', [
            'user_id' => (int) $user->id, 'country' => 'ZZ']));
        $this->assertSame('validation_error', $this->code($this->admin, 'update_user_profile_fields', [
            'user_id' => (int) $user->id, 'city' => 'Madrid']));
        $this->assertSame('validation_error', $this->code($this->admin, 'update_user_profile_fields', [
            'user_id' => (int) $user->id, 'email' => 'x@example.com']));
        $this->assertSame('not_found', $this->code($this->admin, 'update_user_profile_fields', [
            'user_id' => (int) $this->admin->id, 'city' => 'Rome']));
    }

    /**
     * Data requests: only the privacy officer, only requests awaiting approval, exports only for the approval, never
     * one about oneself.
     */
    public function test_data_requests(): void {
        global $DB;
        $person = $this->getDataGenerator()->create_user();
        $request = function (int $type, int $userid) use ($DB): int {
            return (int) $DB->insert_record('tool_dataprivacy_request', (object) [
                'type' => $type, 'comments' => '', 'commentsformat' => FORMAT_PLAIN, 'userid' => $userid,
                'requestedby' => $userid, 'status' => \tool_dataprivacy\api::DATAREQUEST_STATUS_AWAITING_APPROVAL,
                'dpo' => 0, 'dpocomment' => '', 'dpocommentformat' => FORMAT_PLAIN, 'systemapproved' => 0,
                'creationmethod' => 0, 'timecreated' => time(), 'timemodified' => time(), 'usermodified' => $userid,
            ]);
        };
        $export = $request(\tool_dataprivacy\api::DATAREQUEST_TYPE_EXPORT, (int) $person->id);
        $deletion = $request(\tool_dataprivacy\api::DATAREQUEST_TYPE_DELETE, (int) $person->id);
        $own = $request(\tool_dataprivacy\api::DATAREQUEST_TYPE_EXPORT, (int) $this->admin->id);
        $status = fn(int $id) => fn() => (int) $DB->get_field('tool_dataprivacy_request', 'status', ['id' => $id]);

        // In the core every site administrator counts as a privacy officer (tool_dataprivacy\api::is_site_dpo()), so the
        // administrator profile always passes that check; a manager never reaches these tools (test_catalogue_entries).
        $this->assertSame('conflict', $this->code($this->admin, 'approve_data_export_request', ['request_id' => $deletion]));
        $this->assertSame('not_found', $this->code($this->admin, 'approve_data_export_request', ['request_id' => $own]));
        $this->assertSame('not_found', $this->code($this->admin, 'deny_data_request', ['request_id' => $own]));
        [$outcome, $summary] = $this->approve('approve_data_export_request', ['request_id' => $export], $status($export));
        $this->assertSame('executed', $outcome);
        $this->assertStringContainsString('export of data', $summary);
        $this->assertSame(\tool_dataprivacy\api::DATAREQUEST_STATUS_APPROVED, $status($export)());
        [$outcome] = $this->approve('deny_data_request', ['request_id' => $deletion], $status($deletion));
        $this->assertSame('executed', $outcome);
        $this->assertSame(\tool_dataprivacy\api::DATAREQUEST_STATUS_REJECTED, $status($deletion)());
        $this->assertTrue($DB->record_exists('tool_dataprivacy_request', ['id' => $deletion]));
        $this->assertSame('conflict', $this->code($this->admin, 'deny_data_request', ['request_id' => $export]));

        // An export made by someone else for the person: the summary says who will also receive the download.
        $parent = $this->getDataGenerator()->create_user(['firstname' => 'Paloma']);
        $onbehalf = $request(\tool_dataprivacy\api::DATAREQUEST_TYPE_EXPORT, (int) $person->id);
        $DB->set_field('tool_dataprivacy_request', 'requestedby', $parent->id, ['id' => $onbehalf]);
        [$outcome, $summary] = $this->approve('approve_data_export_request', ['request_id' => $onbehalf], $status($onbehalf));
        $this->assertSame('executed', $outcome);
        $this->assertStringContainsString('Paloma', $summary);
        $this->assertStringContainsString('who will also receive the download', $summary);
        $selfmade = $request(\tool_dataprivacy\api::DATAREQUEST_TYPE_EXPORT, (int) $person->id);
        [, $summary] = $this->approve('approve_data_export_request', ['request_id' => $selfmade], fn() => null);
        $this->assertStringNotContainsString('who will also receive', $summary);

        // Both summaries name the person of the request and are charged as one record about another person.
        $this->assertSame(1, deny_data_request::preview_exposure(['request_id' => 1]));
        $this->assertSame(1, approve_data_export_request::preview_exposure(['request_id' => 1]));
    }
}
