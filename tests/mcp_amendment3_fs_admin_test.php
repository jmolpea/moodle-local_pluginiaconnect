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

/**
 * Reads of the administrator, amendment 3, C.4, fourth batch, built for the extended connection (D31).
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 *
 * @covers     \local_pluginiaconnect\local\tool\read\get_config_change_log
 * @covers     \local_pluginiaconnect\local\tool\read\get_available_updates
 * @covers     \local_pluginiaconnect\local\tool\read\get_cron_status
 * @covers     \local_pluginiaconnect\local\tool\read\get_site_configuration_summary
 * @covers     \local_pluginiaconnect\local\tool\read\list_unconfirmed_users
 * @covers     \local_pluginiaconnect\local\tool\read\list_never_logged_in_users
 * @covers     \local_pluginiaconnect\local\tool\read\list_site_admins
 * @covers     \local_pluginiaconnect\local\tool\read\get_user_security_state
 * @covers     \local_pluginiaconnect\local\tool\read\list_monitor_rules
 * @covers     \local_pluginiaconnect\local\tool\read\list_prediction_models
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\read\get_config_change_log::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\read\get_available_updates::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\read\get_cron_status::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\read\get_site_configuration_summary::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\read\list_unconfirmed_users::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\read\list_never_logged_in_users::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\read\list_site_admins::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\read\get_user_security_state::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\read\list_monitor_rules::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\read\list_prediction_models::class)]
final class mcp_amendment3_fs_admin_test extends \advanced_testcase {
    /** @var array Tool => [minimum profile, scope, arguments that work]. */
    private const TOOLS = [
        'get_config_change_log' => ['admin', 'site.read'],
        'get_available_updates' => ['admin', 'site.read'],
        'get_cron_status' => ['admin', 'site.read'],
        'get_site_configuration_summary' => ['admin', 'site.read'],
        'list_unconfirmed_users' => ['admin', 'users.read'],
        'list_never_logged_in_users' => ['admin', 'users.read'],
        'list_site_admins' => ['admin', 'users.read'],
        'get_user_security_state' => ['admin', 'users.read'],
        'list_monitor_rules' => ['admin', 'site.read'],
        'list_prediction_models' => ['admin', 'site.read'],
    ];

    /** @var \stdClass Site manager (not an administrator). */
    private \stdClass $manager;
    /** @var \stdClass Unconfirmed account. */
    private \stdClass $pending;

    /**
     * A manager, an unconfirmed account and the new tools switched on.
     */
    protected function setUp(): void {
        global $DB;
        parent::setUp();
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $this->manager = $generator->create_user(['firstname' => 'Mona']);
        $generator->role_assign((int) $DB->get_field('role', 'id', ['shortname' => 'manager']), $this->manager->id);
        $this->pending = $generator->create_user(['firstname' => 'Pat', 'confirmed' => 0,
            'secret' => 'ZZSECRETZZ', 'idnumber' => 'SECRET-IDNUMBER']);
        \local_pluginiaconnect_mcp_fixture::enable();
        foreach (array_keys(self::TOOLS) as $tool) {
            foreach (['manager', 'admin'] as $profile) {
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
        string $profile = 'admin',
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
        foreach (['SECRET-', 'ZZSECRETZZ', 'HIDDEN-INSTRUCTION'] as $absent) {
            $this->assertStringNotContainsString($absent, json_encode($result->envelope), $tool);
        }
        return $result;
    }

    /**
     * Data of a call that must succeed, as the administrator.
     *
     * @param string $tool Tool.
     * @param array $args Arguments.
     * @return array
     */
    private function data(string $tool, array $args = []): array {
        $result = $this->run_tool(get_admin(), $tool, $args);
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
        string $profile = 'admin',
        string $endpoint = urls::ENDPOINT_EXTENDED
    ): string {
        $result = $this->run_tool($user, $tool, $args, $profile, $endpoint);
        $this->assertTrue($result->iserror, "{$tool} should have failed: " . json_encode($result->envelope));
        return (string) $result->error_code();
    }

    /**
     * The tools are of the extended connection, for administrators, and start off; a manager and the base endpoint
     * cannot use them.
     */
    public function test_tools_belong_to_the_extended_connection_and_only_serve_administrators(): void {
        foreach (self::TOOLS as $tool => [$profile, $scopename]) {
            $class = tool_registry::base()[$tool] ?? null;
            $this->assertNotNull($class, $tool);
            $this->assertSame(urls::ENDPOINT_EXTENDED, tool_registry::endpoint_of($class), $tool);
            $requirement = $class::requirement();
            $this->assertSame($profile, $requirement->profile, $tool);
            $this->assertSame($scopename, $requirement->scope, $tool);
            $this->assertFalse($requirement->write, $tool);
            $this->assertNotContains($tool, site_policy::ORIGINAL_READS, $tool);
            $args = $tool === 'get_user_security_state' ? ['user_id' => (int) $this->pending->id] : [];
            $this->assertNotSame('', $this->code($this->manager, $tool, $args, 'manager'), $tool);
            $this->assertSame('not_found', $this->code(get_admin(), $tool, $args, 'admin', urls::ENDPOINT_BASE), $tool);
            unset_config("tool_{$tool}_admin", 'local_pluginiaconnect');
            $this->assertFalse(site_policy::is_tool_enabled($tool, 'admin'), "{$tool} starts off (D23)");
        }
    }

    /**
     * The configuration log never gives the values.
     */
    public function test_config_change_log_never_gives_values(): void {
        $this->setAdminUser();
        add_to_config_log('smtppass', 'SECRET-OLD', 'SECRET-NEW', null);
        $this->setUser(null);
        $data = $this->data('get_config_change_log', ['days' => 1]);
        $this->assertContains('smtppass', array_column($data['changes'], 'setting'));
        $this->assertSame((int) get_admin()->id, $data['changes'][0]['user_id']);
    }

    /**
     * Cron, updates, configuration, monitor rules and analytics models give counts and switches only.
     */
    public function test_site_state_tools(): void {
        global $CFG, $DB;
        set_config('lastcronstart', time() - 60, 'tool_task');
        $data = $this->data('get_cron_status');
        $this->assertNotNull($data['last_start']);
        $this->assertIsInt($data['scheduled']['enabled']);

        $data = $this->data('get_available_updates');
        $this->assertIsBool($data['checks_enabled']);

        $CFG->smtppass = 'SECRET-SMTP';
        $data = $this->data('get_site_configuration_summary');
        $this->assertContains('forcelogin', array_column($data['switches'], 'name'));
        $this->assertContains('release', array_column($data['values'], 'name'));

        $DB->insert_record('tool_monitor_rules', (object) ['description' => '', 'descriptionformat' => 1,
            'name' => 'Many logins', 'userid' => 2, 'courseid' => 0, 'plugin' => 'core',
            'eventname' => '\\core\\event\\user_loggedin', 'template' => 'SECRET-TEMPLATE', 'templateformat' => 1,
            'frequency' => 5, 'timewindow' => 60, 'timemodified' => time(), 'timecreated' => time()]);
        $data = $this->data('list_monitor_rules');
        $this->assertSame('Many logins', $data['rules'][0]['name']);
        $this->assertNull($data['rules'][0]['course_id']);

        $data = $this->data('list_prediction_models');
        $this->assertNotEmpty($data['models']);
    }

    /**
     * Account lists, administrators and the security state of an account.
     */
    public function test_accounts(): void {
        $data = $this->data('list_unconfirmed_users');
        $this->assertSame([(int) $this->pending->id], array_column($data['users'], 'user_id'));
        $data = $this->data('list_never_logged_in_users');
        $this->assertContains((int) $this->manager->id, array_column($data['users'], 'user_id'));
        $this->assertNotContains((int) $this->pending->id, array_column($data['users'], 'user_id'));
        $data = $this->data('list_site_admins');
        $this->assertSame([(int) get_admin()->id], array_column($data['admins'], 'user_id'));
        $this->assertTrue($data['admins'][0]['main_admin']);
        $this->assertArrayNotHasKey('email', $data['admins'][0]);

        set_user_preference('login_failed_count', 3, $this->pending);
        $data = $this->data('get_user_security_state', ['user_id' => (int) $this->pending->id]);
        $this->assertSame(3, $data['failed_logins']);
        $this->assertFalse($data['confirmed']);
        $this->assertFalse($data['locked_out']);
        $this->assertSame('not_found', $this->code(get_admin(), 'get_user_security_state', ['user_id' => 999999]));
    }
}
