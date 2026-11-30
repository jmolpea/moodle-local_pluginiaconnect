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

use core_reportbuilder\reportbuilder\audience\manual;
use local_pluginiaconnect\local\mcp\call_pipeline;
use local_pluginiaconnect\local\policy\scope;
use local_pluginiaconnect\local\tool\custom_report_helper;
use local_pluginiaconnect\local\tool\read\get_accessibility_summary;
use local_pluginiaconnect\local\tool\read\get_policy_acceptance_summary;
use local_pluginiaconnect\local\urls;
use local_pluginiaconnect\local\user_session;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/local/pluginiaconnect/tests/fixtures/mcp_fixture.php');
require_once($CFG->dirroot . '/local/pluginiaconnect/tests/fixtures/output_schema_check.php');
require_once($CFG->dirroot . '/cohort/lib.php');

#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\custom_report_helper::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\read\get_custom_report_rows::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\read\get_system_report_rows::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\read\list_custom_reports::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\read\describe_report_sources::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\write\create_custom_report::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\read\get_user_security_state::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\read\get_accessibility_summary::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\read\get_policy_acceptance_summary::class)]
/**
 * Third review: report tools and reads of the administrator.
 *
 * E-mail and custom profile field columns follow the settings of the connector, hidden courses limit the scope of
 * custom reports, cohorts of the users source are refused when categories are limited, and the security state of an
 * account is read without unlocking it.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_pluginiaconnect\local\tool\custom_report_helper
 * @covers     \local_pluginiaconnect\local\tool\read\get_custom_report_rows
 * @covers     \local_pluginiaconnect\local\tool\read\get_system_report_rows
 * @covers     \local_pluginiaconnect\local\tool\read\list_custom_reports
 * @covers     \local_pluginiaconnect\local\tool\read\describe_report_sources
 * @covers     \local_pluginiaconnect\local\tool\write\create_custom_report
 * @covers     \local_pluginiaconnect\local\tool\read\get_user_security_state
 * @covers     \local_pluginiaconnect\local\tool\read\get_accessibility_summary
 * @covers     \local_pluginiaconnect\local\tool\read\get_policy_acceptance_summary
 */
final class review3_reports_test extends \advanced_testcase {
    /** @var string[] Tools switched on for manager and admin. */
    private const TOOLS = ['list_custom_reports', 'get_custom_report_rows', 'describe_report_sources', 'create_custom_report',
        'get_system_report_rows', 'get_user_security_state'];

    /** @var \stdClass Manager at site level. */
    private \stdClass $manager;
    /** @var \stdClass User with an e-mail address and a custom profile field value. */
    private \stdClass $person;
    /** @var \core_reportbuilder\local\models\report Users report with name, e-mail and the custom profile field. */
    private $users;

    /**
     * A custom profile field, a person with data in it, a manager and a users report shared with the manager.
     */
    protected function setUp(): void {
        global $DB;
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('enablecustomreports', 1);
        $generator = $this->getDataGenerator();
        $generator->create_custom_profile_field(['shortname' => 'dni', 'name' => 'National id', 'datatype' => 'text']);
        $this->person = $generator->create_user(['firstname' => 'Vera', 'lastname' => 'Person',
            'email' => 'vera.secret@example.com', 'profile_field_dni' => 'DNI-12345678']);
        $this->manager = $generator->create_user(['firstname' => 'Mona']);
        $generator->role_assign((int) $DB->get_field('role', 'id', ['shortname' => 'manager']), $this->manager->id);
        $rb = $generator->get_plugin_generator('core_reportbuilder');
        $this->users = $rb->create_report(['name' => 'People', 'source' => custom_report_helper::KEYS['users'],
            'default' => false]);
        foreach (['user:fullname', 'user:email', 'user:profilefield_dni'] as $column) {
            $rb->create_column(['reportid' => $this->users->get('id'), 'uniqueidentifier' => $column]);
        }
        $rb->create_audience(['reportid' => $this->users->get('id'), 'classname' => manual::class,
            'configdata' => ['users' => [$this->manager->id]]]);
        \local_pluginiaconnect_mcp_fixture::enable();
        foreach (self::TOOLS as $tool) {
            foreach (['manager', 'admin'] as $profile) {
                set_config("tool_{$tool}_{$profile}", 1, 'local_pluginiaconnect');
            }
        }
        $this->setUser(null);
    }

    /**
     * Runs a tool through the pipeline on a fresh connection with every scope of the profile.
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
        string $profile = 'manager',
        string $endpoint = urls::ENDPOINT_BASE
    ) {
        [, $grant] = \local_pluginiaconnect_mcp_fixture::grant(
            $user->id,
            $profile,
            scope::max_for_profile($profile),
            ['resource' => urls::resource_for($endpoint)]
        );
        $result = call_pipeline::run($grant, user_session::load($grant), $tool, $args, \core\uuid::generate(), '192.0.2.7');
        \local_pluginiaconnect_output_schema_check::assert_valid($tool, $result->envelope);
        return $result;
    }

    /**
     * Data of a call that must succeed.
     *
     * @param \stdClass $user User.
     * @param string $tool Tool.
     * @param array $args Arguments.
     * @param string $profile Profile.
     * @param string $endpoint Endpoint.
     * @return array
     */
    private function data(
        \stdClass $user,
        string $tool,
        array $args,
        string $profile = 'manager',
        string $endpoint = urls::ENDPOINT_BASE
    ): array {
        $result = $this->run_tool($user, $tool, $args, $profile, $endpoint);
        $this->assertFalse($result->iserror, "{$tool}: " . json_encode($result->envelope['error'] ?? null));
        return $result->envelope['data'];
    }

    /**
     * Rows of the users report, as one text.
     *
     * @return array [data, json of the rows]
     */
    private function users_rows(): array {
        $data = $this->data($this->manager, 'get_custom_report_rows', ['report_id' => (int) $this->users->get('id'),
            'limit' => 50]);
        return [$data, json_encode($data['rows'])];
    }

    public function test_custom_report_rows_follow_showemails_and_profilefields(): void {
        // Defaults: e-mail addresses from the teacher profile on, no custom profile field allowed.
        [$data, $rows] = $this->users_rows();
        $this->assertCount(2, $data['columns']);
        $this->assertCount(1, $data['withheld_columns']);
        $this->assertStringContainsString('vera.secret@example.com', $rows);
        $this->assertStringNotContainsString('DNI-12345678', $rows);
        $this->assertCount(2, $data['rows'][0]['cells_user_content']);

        // No e-mail addresses through the connector: the column is left out too.
        set_config('showemails', 'none', 'local_pluginiaconnect');
        [$data, $rows] = $this->users_rows();
        $this->assertCount(1, $data['columns']);
        $this->assertCount(2, $data['withheld_columns']);
        $this->assertStringNotContainsString('vera.secret', $rows);
        $this->assertStringNotContainsString('DNI-12345678', $rows);
        $this->assertStringContainsString('Vera Person', $rows);

        // Only above the profile of the connection: still left out for a manager when the setting says admin.
        set_config('showemails', 'admin', 'local_pluginiaconnect');
        [, $rows] = $this->users_rows();
        $this->assertStringNotContainsString('vera.secret', $rows);

        // Allowed on the site (shortname compared without case): every column comes back.
        set_config('showemails', 'manager', 'local_pluginiaconnect');
        set_config('profilefields', "DNI\nother", 'local_pluginiaconnect');
        [$data, $rows] = $this->users_rows();
        $this->assertCount(3, $data['columns']);
        $this->assertSame([], $data['withheld_columns']);
        $this->assertStringContainsString('vera.secret@example.com', $rows);
        $this->assertStringContainsString('DNI-12345678', $rows);
    }

    public function test_create_and_describe_refuse_withheld_columns(): void {
        global $DB;
        set_config('showemails', 'none', 'local_pluginiaconnect');
        $before = $DB->count_records('reportbuilder_report');
        foreach (['user:email', 'user:profilefield_dni'] as $column) {
            $result = $this->run_tool($this->manager, 'create_custom_report', ['name' => 'X', 'source' => 'users',
                'columns' => ['user:fullname', $column]]);
            $this->assertSame('permission_denied', $result->error_code(), $column);
        }
        $this->assertSame($before, $DB->count_records('reportbuilder_report'));
        $source = $this->data($this->manager, 'describe_report_sources', ['source' => 'users'])['sources'][0];
        $usable = array_column($source['columns'], 'id');
        $unavailable = array_column($source['unavailable_columns'], 'id');
        $this->assertContains('user:fullname', $usable);
        foreach (['user:email', 'user:profilefield_dni'] as $column) {
            $this->assertNotContains($column, $usable);
            $this->assertContains($column, $unavailable);
        }
        $this->assertSame(count($usable), $source['column_count']);
        $this->assertNotContains('cohort:name', $unavailable, 'Cohorts are only left out when categories are limited');

        // Allowed again: the same request reaches the confirmation step.
        set_config('showemails', 'manager', 'local_pluginiaconnect');
        set_config('profilefields', 'dni', 'local_pluginiaconnect');
        $result = $this->run_tool($this->manager, 'create_custom_report', ['name' => 'X', 'source' => 'users',
            'columns' => ['user:fullname', 'user:email', 'user:profilefield_dni']]);
        $this->assertSame('confirmation_required', $result->envelope['status'], json_encode($result->envelope['error'] ?? null));
    }

    public function test_browse_users_identity_columns_follow_the_settings(): void {
        set_config('showuseridentity', 'email,profile_field_dni');
        set_config('showemails', 'none', 'local_pluginiaconnect');
        $args = ['report' => 'browse_users', 'limit' => 50];
        $data = $this->data(get_admin(), 'get_system_report_rows', $args, 'admin');
        $json = json_encode($data['rows']);
        $this->assertStringNotContainsString('vera.secret', $json);
        $this->assertStringNotContainsString('DNI-12345678', $json);
        $this->assertStringContainsString('Vera Person', $json);
        $this->assertCount(2, $data['withheld_columns']);
        $this->assertCount(count($data['columns']), $data['rows'][0]['cells_user_content']);

        set_config('showemails', 'admin', 'local_pluginiaconnect');
        set_config('profilefields', 'dni', 'local_pluginiaconnect');
        $data = $this->data(get_admin(), 'get_system_report_rows', $args, 'admin');
        $json = json_encode($data['rows']);
        $this->assertSame([], $data['withheld_columns']);
        $this->assertStringContainsString('vera.secret@example.com', $json);
        $this->assertStringContainsString('DNI-12345678', $json);
    }

    public function test_hidden_courses_limit_the_scope_of_custom_reports(): void {
        $this->setAdminUser();
        $this->getDataGenerator()->create_course(['fullname' => 'Hidden chemistry', 'visible' => 0]);
        $rb = $this->getDataGenerator()->get_plugin_generator('core_reportbuilder');
        $courses = $rb->create_report(['name' => 'Courses', 'source' => custom_report_helper::KEYS['courses'],
            'default' => false]);
        $rb->create_column(['reportid' => $courses->get('id'), 'uniqueidentifier' => 'course:fullname']);
        $this->setUser(null);
        $admin = get_admin();
        $args = ['report_id' => (int) $courses->get('id'), 'limit' => 50];

        // Default: hidden courses are out of the scope of the connector, and the Report Builder cannot leave them out.
        $this->assertTrue(custom_report_helper::site_scope_is_limited());
        $result = $this->run_tool($admin, 'get_custom_report_rows', $args, 'admin');
        $this->assertSame('conflict', $result->error_code());
        $this->assertStringNotContainsString('Hidden chemistry', json_encode($result->envelope));
        $list = $this->data($admin, 'list_custom_reports', [], 'admin')['reports'];
        $byid = array_column($list, null, 'report_id');
        $this->assertFalse($byid[(int) $courses->get('id')]['available']);
        $this->assertNotEmpty($byid[(int) $courses->get('id')]['unavailable_reason']);
        $this->assertTrue($byid[(int) $this->users->get('id')]['available']);
        $this->assertNull($byid[(int) $this->users->get('id')]['unavailable_reason']);
        $result = $this->run_tool($admin, 'create_custom_report', ['name' => 'C', 'source' => 'courses',
            'columns' => ['course:fullname']], 'admin');
        $this->assertSame('conflict', $result->error_code());
        // Reports on users do not hold courses and are still read.
        $this->data($admin, 'get_custom_report_rows', ['report_id' => (int) $this->users->get('id')], 'admin');

        // Hidden courses inside the scope: the report is read.
        set_config('includehiddencourses', 1, 'local_pluginiaconnect');
        $this->assertFalse(custom_report_helper::site_scope_is_limited());
        $data = $this->data($admin, 'get_custom_report_rows', $args, 'admin');
        $this->assertStringContainsString('Hidden chemistry', json_encode($data['rows']));
        $byid = array_column($this->data($admin, 'list_custom_reports', [], 'admin')['reports'], null, 'report_id');
        $this->assertTrue($byid[(int) $courses->get('id')]['available']);
    }

    public function test_cohorts_of_the_users_source_are_refused_when_categories_are_limited(): void {
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $excluded = $generator->create_category();
        $cohort = $generator->create_cohort(['name' => 'Cohort of the excluded category',
            'contextid' => \context_coursecat::instance($excluded->id)->id]);
        cohort_add_member($cohort->id, $this->person->id);
        $rb = $generator->get_plugin_generator('core_reportbuilder');
        $withcohort = $rb->create_report(['name' => 'People and cohorts', 'source' => custom_report_helper::KEYS['users'],
            'default' => false]);
        $rb->create_column(['reportid' => $withcohort->get('id'), 'uniqueidentifier' => 'user:fullname']);
        $rb->create_column(['reportid' => $withcohort->get('id'), 'uniqueidentifier' => 'cohort:name']);
        $bycondition = $rb->create_report(['name' => 'People by cohort', 'source' => custom_report_helper::KEYS['users'],
            'default' => false]);
        $rb->create_column(['reportid' => $bycondition->get('id'), 'uniqueidentifier' => 'user:fullname']);
        $rb->create_condition(['reportid' => $bycondition->get('id'), 'uniqueidentifier' => 'cohort:name']);
        $this->setUser(null);
        $admin = get_admin();

        // Without a category limit the cohorts are in scope (hidden courses do not concern cohorts).
        $args = ['report_id' => (int) $withcohort->get('id'), 'limit' => 50];
        $data = $this->data($admin, 'get_custom_report_rows', $args, 'admin');
        $this->assertStringContainsString('Cohort of the excluded category', json_encode($data['rows']));

        set_config('excludedcategories', (string) $excluded->id, 'local_pluginiaconnect');
        foreach ([$withcohort, $bycondition] as $report) {
            $result = $this->run_tool($admin, 'get_custom_report_rows', ['report_id' => (int) $report->get('id')], 'admin');
            $this->assertSame('conflict', $result->error_code(), $report->get('name'));
            $this->assertStringNotContainsString('Cohort of the excluded category', json_encode($result->envelope));
        }
        // The list marks them, and the plain users report is still read.
        $byid = array_column($this->data($admin, 'list_custom_reports', [], 'admin')['reports'], null, 'report_id');
        $this->assertFalse($byid[(int) $withcohort->get('id')]['available']);
        $this->assertFalse($byid[(int) $bycondition->get('id')]['available']);
        $this->assertTrue($byid[(int) $this->users->get('id')]['available']);
        $this->data($admin, 'get_custom_report_rows', ['report_id' => (int) $this->users->get('id')], 'admin');
        // Creating or describing them agrees.
        $result = $this->run_tool($admin, 'create_custom_report', ['name' => 'C', 'source' => 'users',
            'columns' => ['user:fullname', 'cohort:name']], 'admin');
        $this->assertSame('conflict', $result->error_code());
        $source = $this->data($admin, 'describe_report_sources', ['source' => 'users'], 'admin')['sources'][0];
        $this->assertContains('cohort:name', array_column($source['unavailable_columns'], 'id'));
        $this->assertNotContains('cohort:name', array_column($source['columns'], 'id'));
    }

    public function test_security_state_reads_an_expired_lockout_without_unlocking(): void {
        global $DB;
        set_config('lockoutthreshold', 3);
        set_config('lockoutduration', 60);
        set_user_preference('login_lockout', time() - 120, $this->person);
        set_user_preference('login_failed_count', 5, $this->person);
        set_user_preference('login_failed_last', time() - 120, $this->person);
        $args = ['user_id' => (int) $this->person->id];
        $data = $this->data(get_admin(), 'get_user_security_state', $args, 'admin', urls::ENDPOINT_EXTENDED);
        $this->assertFalse($data['locked_out'], 'The lockout expired');
        $this->assertSame(5, $data['failed_logins'], 'Read before anything is cleared');
        foreach (['login_lockout', 'login_failed_count', 'login_failed_last'] as $name) {
            $this->assertTrue(
                $DB->record_exists('user_preferences', ['userid' => $this->person->id, 'name' => $name]),
                "{$name} is still there: a read writes nothing"
            );
        }
        $locked = fn(): bool => $this->data(
            get_admin(),
            'get_user_security_state',
            $args,
            'admin',
            urls::ENDPOINT_EXTENDED
        )['locked_out'];
        set_user_preference('login_lockout', time() - 10, $this->person);
        $this->assertTrue($locked());
        // Locked out forever when the site sets no duration; never when the account ignores lockouts.
        set_config('lockoutduration', 0);
        set_user_preference('login_lockout', time() - 10 * DAYSECS, $this->person);
        $this->assertTrue($locked());
        set_user_preference('login_lockout_ignored', 1, $this->person);
        $this->assertFalse($locked());
    }

    public function test_security_state_counts_sessions_through_the_session_handler(): void {
        $args = ['user_id' => (int) $this->person->id];
        $before = $this->data(get_admin(), 'get_user_security_state', $args, 'admin', urls::ENDPOINT_EXTENDED);
        \core\session\manager::add_session((int) $this->person->id);
        $after = $this->data(get_admin(), 'get_user_security_state', $args, 'admin', urls::ENDPOINT_EXTENDED);
        $this->assertSame($before['open_sessions'] + 1, $after['open_sessions']);
        $this->assertSame(
            count(\core\session\manager::get_sessions_by_userid((int) $this->person->id)),
            $after['open_sessions']
        );
    }

    public function test_admin_summaries_return_nothing_below_the_admin_profile(): void {
        foreach ([get_accessibility_summary::class, get_policy_acceptance_summary::class] as $class) {
            foreach (['student', 'teacher', 'manager'] as $profile) {
                $this->assertSame([], $class::output_fields($profile), "{$class} {$profile}");
            }
            $this->assertNotEmpty($class::output_fields('admin'), $class);
        }
    }

    /**
     * The ID number and the contact details of a person are never returned by a report; other ID numbers are.
     */
    public function test_identity_and_contact_columns_are_withheld(): void {
        $this->resetAfterTest();
        foreach (['user:idnumber', 'user:phone1', 'user:phone2', 'user:address'] as $column) {
            $this->assertNotNull(custom_report_helper::column_withheld($column, true), $column);
        }
        foreach (['course:idnumber', 'cohort:idnumber', 'user:fullname', 'user:city'] as $column) {
            $this->assertNull(custom_report_helper::column_withheld($column, true), $column);
        }
    }
}
