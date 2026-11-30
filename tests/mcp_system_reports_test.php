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

use local_pluginiaconnect\local\guardrail\exposure_budget;
use local_pluginiaconnect\local\mcp\call_pipeline;
use local_pluginiaconnect\local\mcp\tool_registry;
use local_pluginiaconnect\local\policy\scope;
use local_pluginiaconnect\local\policy\site_policy;
use local_pluginiaconnect\local\tool\read\get_system_report_rows;
use local_pluginiaconnect\local\user_session;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/local/pluginiaconnect/tests/fixtures/mcp_fixture.php');
require_once($CFG->dirroot . '/local/pluginiaconnect/tests/fixtures/output_schema_check.php');

#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\read\get_system_report_rows::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\system_report_rows_table::class)]
/**
 * System report tool of amendment 3, block C.1, through the whole pipeline.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_pluginiaconnect\local\tool\read\get_system_report_rows
 * @covers     \local_pluginiaconnect\local\tool\system_report_rows_table
 */
final class mcp_system_reports_test extends \advanced_testcase {
    /**
     * Four users, a cohort and a failed task run; the tool switched on.
     */
    protected function setUp(): void {
        global $DB;
        parent::setUp();
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        foreach (['Ana', 'Bea', 'Ciro', 'Dora'] as $name) {
            $generator->create_user(['firstname' => $name, 'lastname' => 'Test']);
        }
        $generator->create_cohort(['name' => 'Year 1', 'idnumber' => 'Y1']);
        $DB->insert_record('task_log', (object) ['type' => 0, 'component' => 'core', 'classname' => '\\core\\task\\sample',
            'userid' => 0, 'timestart' => time() - 60, 'timeend' => time(), 'dbreads' => 1, 'dbwrites' => 1, 'result' => 1,
            'output' => 'password=SECRET-OUTPUT-42', 'hostname' => 'host', 'pid' => 1]);
        \local_pluginiaconnect_mcp_fixture::enable();
        set_config('tool_get_system_report_rows_admin', 1, 'local_pluginiaconnect');
        set_config('tool_get_system_report_rows_manager', 1, 'local_pluginiaconnect');
    }

    /**
     * Runs the tool through the pipeline on a fresh connection with every scope of the profile.
     *
     * @param \stdClass $user User.
     * @param array $args Arguments.
     * @param string $profile Profile.
     * @return array [pipeline result, grant]
     */
    private function run_tool(\stdClass $user, array $args, string $profile = 'admin'): array {
        [, $grant] = \local_pluginiaconnect_mcp_fixture::grant($user->id, $profile, scope::max_for_profile($profile));
        $loaded = user_session::load($grant);
        $result = call_pipeline::run($grant, $loaded, 'get_system_report_rows', $args, \core\uuid::generate(), '192.0.2.7');
        \local_pluginiaconnect_output_schema_check::assert_valid('get_system_report_rows', $result->envelope);
        $json = json_encode($result->envelope);
        $this->assertStringNotContainsString('SECRET-OUTPUT-42', $json);
        $this->assertStringNotContainsString('href=', $json);
        $this->assertStringNotContainsString('type=\"checkbox\"', $json);
        return [$result, $grant];
    }

    public function test_the_tool_is_closed_off_and_for_the_administrator_only(): void {
        $this->assertTrue(tool_registry::is_base('get_system_report_rows'));
        $requirement = get_system_report_rows::requirement();
        $this->assertSame(['admin', 'site.read', false], [$requirement->profile, $requirement->scope, $requirement->write]);
        $this->assertNotContains('get_system_report_rows', site_policy::ORIGINAL_READS);
        $this->assertSame(['browse_users', 'task_logs', 'cohorts'], array_keys(get_system_report_rows::REPORTS));
        foreach (get_system_report_rows::REPORTS as $class) {
            $this->assertTrue(class_exists('\\' . $class), $class);
            $this->assertDoesNotMatchRegularExpression('/token|secret|oauth|config|key/i', $class);
        }
        unset_config('tool_get_system_report_rows_admin', 'local_pluginiaconnect');
        $this->assertFalse(site_policy::is_tool_enabled('get_system_report_rows', 'admin'));
        // A manager connection never gets it.
        global $DB;
        $manager = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->role_assign((int) $DB->get_field('role', 'id', ['shortname' => 'manager']), $manager->id);
        [$result] = $this->run_tool($manager, ['report' => 'cohorts'], 'manager');
        $this->assertTrue($result->iserror);
    }

    public function test_credentials_and_configuration_reports_are_not_valid_arguments(): void {
        foreach (
            ['tokens', 'api_tokens', 'oauth2_server_client_secrets', 'config_changes',
                'core_webservice\\reportbuilder\\local\\systemreports\\tokens'] as $report
        ) {
            [$result] = $this->run_tool(get_admin(), ['report' => $report]);
            $this->assertSame('validation_error', $result->error_code(), $report);
        }
    }

    public function test_reads_users_cohorts_and_task_runs_as_text_and_counts_them(): void {
        [$result, $grant] = $this->run_tool(get_admin(), ['report' => 'browse_users', 'limit' => 3]);
        $this->assertFalse($result->iserror, json_encode($result->envelope['error'] ?? null));
        $data = $result->envelope['data'];
        $this->assertSame('browse_users', $data['report']);
        $this->assertCount(3, $data['rows']);
        $this->assertGreaterThanOrEqual(5, $data['total_rows']);
        $this->assertCount(count($data['columns']), $data['rows'][0]['cells_user_content']);
        $this->assertSame(3, exposure_budget::used($grant->grantid));
        $this->assertNotNull($result->envelope['meta']['next_cursor']);

        $all = [];
        $cursor = null;
        do {
            [$result] = $this->run_tool(get_admin(), ['report' => 'browse_users', 'limit' => 3]
                + ($cursor ? ['cursor' => $cursor] : []));
            foreach ($result->envelope['data']['rows'] as $row) {
                $all[] = implode('|', $row['cells_user_content']);
            }
            $cursor = $result->envelope['meta']['next_cursor'];
        } while ($cursor);
        $this->assertCount($data['total_rows'], $all);
        $this->assertNotEmpty(preg_grep('/Dora Test/', $all));

        [$result] = $this->run_tool(get_admin(), ['report' => 'cohorts']);
        $this->assertStringContainsString('Year 1', json_encode($result->envelope['data']));
        [$result] = $this->run_tool(get_admin(), ['report' => 'task_logs']);
        $this->assertFalse($result->iserror);
        $this->assertSame(1, $result->envelope['data']['total_rows']);
        $this->assertNotContains('Host name', $result->envelope['data']['columns']);
        $this->assertCount(count($result->envelope['data']['columns']), $result->envelope['data']['rows'][0]['cells_user_content']);
        $this->assertStringNotContainsString('"host"', json_encode($result->envelope['data']['rows']));
    }

    public function test_saved_filters_of_the_administrator_are_not_applied(): void {
        global $DB;
        [$result] = $this->run_tool(get_admin(), ['report' => 'browse_users', 'limit' => 50]);
        $total = $result->envelope['data']['total_rows'];
        $id = (int) $DB->get_field('reportbuilder_report', 'id', ['source' => get_system_report_rows::REPORTS['browse_users'],
            'type' => 1]);
        $this->assertGreaterThan(0, $id, 'The first read made Moodle create the record of the report');
        $this->setAdminUser();
        \core_reportbuilder\local\helpers\user_filter_manager::set($id, [
            'user:fullname_operator' => \core_reportbuilder\local\filters\text::IS_EQUAL_TO,
            'user:fullname_value' => 'Ana Test',
        ]);
        $this->setUser(null);
        [$result] = $this->run_tool(get_admin(), ['report' => 'browse_users', 'limit' => 50]);
        $this->assertSame($total, $result->envelope['data']['total_rows']);
    }

    public function test_backup_status_lists_states_failures_first_and_no_files(): void {
        global $DB;
        set_config('tool_get_backup_status_admin', 1, 'local_pluginiaconnect');
        set_config('backup_auto_active', 1, 'backup');
        set_config('backup_auto_destination', '/srv/SECRET-BACKUP-PATH', 'backup');
        $generator = $this->getDataGenerator();
        $ok = $generator->create_course(['fullname' => 'Fine course']);
        $bad = $generator->create_course(['fullname' => 'Broken course']);
        $DB->insert_record('backup_courses', (object) ['courseid' => $ok->id, 'laststarttime' => time() - 100,
            'lastendtime' => time() - 50, 'laststatus' => 1, 'nextstarttime' => time() + DAYSECS]);
        $DB->insert_record('backup_courses', (object) ['courseid' => $bad->id, 'laststarttime' => time() - 10,
            'lastendtime' => 0, 'laststatus' => 0, 'nextstarttime' => time() + DAYSECS]);
        [, $grant] = \local_pluginiaconnect_mcp_fixture::grant(get_admin()->id, 'admin', scope::max_for_profile('admin'));
        $result = call_pipeline::run(
            $grant,
            user_session::load($grant),
            'get_backup_status',
            ['limit' => 1],
            \core\uuid::generate(),
            '192.0.2.7'
        );
        \local_pluginiaconnect_output_schema_check::assert_valid('get_backup_status', $result->envelope);
        $this->assertFalse($result->iserror, json_encode($result->envelope['error'] ?? null));
        $data = $result->envelope['data'];
        $this->assertSame('enabled', $data['automated_backups']);
        $this->assertSame(2, $data['total']);
        $this->assertSame(1, $data['states']['ok']);
        $this->assertSame(1, $data['states']['error']);
        $this->assertSame('Broken course', $data['courses'][0]['name'], 'Failures first');
        $this->assertSame('error', $data['courses'][0]['state']);
        $this->assertNotNull($result->envelope['meta']['next_cursor']);
        $this->assertStringNotContainsString('SECRET-BACKUP-PATH', json_encode($result->envelope));
        // Courses outside the scope of the connector are left out of the list and of the counts.
        $other = $generator->create_category();
        set_config('excludedcategories', (string) $other->id, 'local_pluginiaconnect');
        $DB->set_field('course', 'category', $other->id, ['id' => $bad->id]);
        $result = call_pipeline::run(
            $grant,
            user_session::load($grant),
            'get_backup_status',
            [],
            \core\uuid::generate(),
            '192.0.2.7'
        );
        $data = $result->envelope['data'];
        $this->assertSame(1, $data['total']);
        $this->assertSame(0, $data['states']['error']);
        $this->assertSame(['Fine course'], array_column($data['courses'], 'name'));
        unset_config('excludedcategories', 'local_pluginiaconnect');
        set_config('allowedcategories', (string) $other->id, 'local_pluginiaconnect');
        $result = call_pipeline::run(
            $grant,
            user_session::load($grant),
            'get_backup_status',
            [],
            \core\uuid::generate(),
            '192.0.2.7'
        );
        $this->assertSame(['Broken course'], array_column($result->envelope['data']['courses'], 'name'));
        unset_config('allowedcategories', 'local_pluginiaconnect');
        set_config('excludedcourses', (string) $ok->id, 'local_pluginiaconnect');
        $result = call_pipeline::run(
            $grant,
            user_session::load($grant),
            'get_backup_status',
            [],
            \core\uuid::generate(),
            '192.0.2.7'
        );
        $this->assertSame(['Broken course'], array_column($result->envelope['data']['courses'], 'name'));
        unset_config('excludedcourses', 'local_pluginiaconnect');
        // Not for a manager connection.
        [, $grant] = \local_pluginiaconnect_mcp_fixture::grant(get_admin()->id, 'manager', scope::max_for_profile('manager'));
        $result = call_pipeline::run(
            $grant,
            user_session::load($grant),
            'get_backup_status',
            [],
            \core\uuid::generate(),
            '192.0.2.7'
        );
        $this->assertTrue($result->iserror);
    }
}
