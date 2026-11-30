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
use local_pluginiaconnect\local\guardrail\exposure_budget;
use local_pluginiaconnect\local\mcp\call_pipeline;
use local_pluginiaconnect\local\mcp\tool_registry;
use local_pluginiaconnect\local\policy\scope;
use local_pluginiaconnect\local\policy\site_policy;
use local_pluginiaconnect\local\tool\custom_report_helper;
use local_pluginiaconnect\local\user_session;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/local/pluginiaconnect/tests/fixtures/mcp_fixture.php');
require_once($CFG->dirroot . '/local/pluginiaconnect/tests/fixtures/output_schema_check.php');

#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\custom_report_helper::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\read\list_custom_reports::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\read\get_custom_report_rows::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\read\describe_report_sources::class)]
/**
 * Custom report tools of amendment 3, block C.1, through the whole pipeline.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_pluginiaconnect\local\tool\custom_report_helper
 * @covers     \local_pluginiaconnect\local\tool\read\list_custom_reports
 * @covers     \local_pluginiaconnect\local\tool\read\get_custom_report_rows
 * @covers     \local_pluginiaconnect\local\tool\read\describe_report_sources
 */
final class mcp_custom_reports_test extends \advanced_testcase {
    /** @var string[] Tools of this block. */
    private const TOOLS = ['list_custom_reports', 'get_custom_report_rows', 'describe_report_sources'];

    /** @var string Hidden text that must never leave the site. */
    private const HIDDEN = '<span style="display:none">HIDDEN-INSTRUCTION</span>';

    /** @var \stdClass Manager at site level, in the audience of the users report only. */
    private \stdClass $manager;
    /** @var \stdClass Editing teacher of a course, in the audience of the users report too. */
    private \stdClass $teacher;
    /** @var \core_reportbuilder\local\models\report Users report, shared with the manager and the teacher. */
    private $users;
    /** @var \core_reportbuilder\local\models\report Courses report, shared with nobody. */
    private $courses;
    /** @var \core_reportbuilder\local\models\report Report on a source outside the closed list. */
    private $notes;

    /**
     * Two reports on allowed sources, one on a source left out, six people and the tools switched on.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('enablecustomreports', 1);
        $generator = $this->getDataGenerator();
        $course = $generator->create_course(['fullname' => 'Physics 1']);
        $this->teacher = $generator->create_and_enrol($course, 'editingteacher', ['firstname' => 'Tina']);
        $this->manager = $generator->create_user(['firstname' => 'Mona']);
        $generator->role_assign($this->manager_role(), $this->manager->id);
        $generator->create_user(['firstname' => 'Zed', 'lastname' => 'Hidden']);
        $generator->create_user(['firstname' => 'Yara']);

        $rb = $generator->get_plugin_generator('core_reportbuilder');
        $this->users = $rb->create_report(['name' => 'People of the site', 'source' => custom_report_helper::SOURCES[0],
            'default' => false]);
        $rb->create_column(['reportid' => $this->users->get('id'), 'uniqueidentifier' => 'user:fullname']);
        $rb->create_column(['reportid' => $this->users->get('id'), 'uniqueidentifier' => 'user:username']);
        $rb->create_audience(['reportid' => $this->users->get('id'), 'classname' => manual::class,
            'configdata' => ['users' => [$this->manager->id, $this->teacher->id]]]);
        $this->courses = $rb->create_report(['name' => 'Courses', 'source' => 'core_course\\reportbuilder\\datasource\\courses',
            'default' => false]);
        $rb->create_column(['reportid' => $this->courses->get('id'), 'uniqueidentifier' => 'course:fullname']);
        $this->notes = $rb->create_report(['name' => 'Notes', 'source' => 'core_notes\\reportbuilder\\datasource\\notes',
            'default' => true]);
        $rb->create_audience(['reportid' => $this->notes->get('id'), 'classname' => manual::class,
            'configdata' => ['users' => [$this->manager->id]]]);

        \local_pluginiaconnect_mcp_fixture::enable();
        foreach (self::TOOLS as $tool) {
            foreach (['teacher', 'manager', 'admin'] as $profile) {
                set_config("tool_{$tool}_{$profile}", 1, 'local_pluginiaconnect');
            }
        }
        $this->setUser(null);
    }

    /**
     * Id of the manager role.
     *
     * @return int
     */
    private function manager_role(): int {
        global $DB;
        return (int) $DB->get_field('role', 'id', ['shortname' => 'manager']);
    }

    /**
     * Runs a tool through the pipeline on a fresh connection with every scope of the profile.
     *
     * @param \stdClass $user User.
     * @param string $tool Tool.
     * @param array $args Arguments.
     * @param string $profile Profile.
     * @return array [pipeline result, grant]
     */
    private function run_tool(\stdClass $user, string $tool, array $args, string $profile): array {
        [, $grant] = \local_pluginiaconnect_mcp_fixture::grant($user->id, $profile, scope::max_for_profile($profile));
        $loaded = user_session::load($grant);
        $result = call_pipeline::run($grant, $loaded, $tool, $args, \core\uuid::generate(), '192.0.2.7');
        \local_pluginiaconnect_output_schema_check::assert_valid($tool, $result->envelope);
        $this->assertStringNotContainsString('HIDDEN-INSTRUCTION', json_encode($result->envelope));
        $this->assertStringNotContainsString('<a ', json_encode($result->envelope), 'Cells are plain text');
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
    private function data(\stdClass $user, string $tool, array $args, string $profile = 'manager'): array {
        [$result] = $this->run_tool($user, $tool, $args, $profile);
        $this->assertFalse($result->iserror, "{$tool}: " . json_encode($result->envelope['error'] ?? null));
        return $result->envelope['data'];
    }

    public function test_tools_are_in_the_catalogue_start_off_and_need_a_manager(): void {
        foreach (self::TOOLS as $tool) {
            $class = tool_registry::get($tool);
            $this->assertNotNull($class, $tool);
            $this->assertTrue(tool_registry::is_base($tool));
            $this->assertSame('manager', $class::requirement()->profile, $tool);
            $this->assertSame('reports.read', $class::requirement()->scope, $tool);
            $this->assertFalse($class::requirement()->write, $tool);
            $this->assertNotContains($tool, site_policy::ORIGINAL_READS);
            unset_config("tool_{$tool}_manager", 'local_pluginiaconnect');
            $this->assertFalse(site_policy::is_tool_enabled($tool, 'manager'), $tool);
            // No argument filters the rows, downloads or names somebody to act for.
            foreach (array_keys($class::definition()->properties) as $property) {
                $this->assertContains($property, ['report_id', 'limit', 'cursor', 'source'], "{$tool}.{$property}");
            }
        }
        [$result] = $this->run_tool($this->manager, 'list_custom_reports', [], 'manager');
        $this->assertSame('tool_disabled', $result->error_code());
    }

    public function test_the_closed_list_of_sources_leaves_out_messages_and_free_text(): void {
        $this->assertCount(9, custom_report_helper::SOURCES);
        foreach (
            ['core_message\\reportbuilder\\datasource\\messages', 'mod_forum\\reportbuilder\\datasource\\forums',
                'core_notes\\reportbuilder\\datasource\\notes', 'core_blog\\reportbuilder\\datasource\\blogs',
                'core_comment\\reportbuilder\\datasource\\comments', 'core_files\\reportbuilder\\datasource\\files',
                'core_tag\\reportbuilder\\datasource\\tags', 'core_role\\reportbuilder\\datasource\\roles',
                'core_admin\\reportbuilder\\datasource\\task_logs',
                'local_other\\reportbuilder\\datasource\\anything'] as $source
        ) {
            $this->assertFalse(custom_report_helper::is_allowed($source), $source);
            $this->assertFalse(custom_report_helper::is_allowed('\\' . $source), $source);
        }
        foreach (custom_report_helper::SOURCES as $source) {
            $this->assertTrue(class_exists('\\' . $source), "{$source} exists in this version of Moodle");
            $this->assertTrue(custom_report_helper::is_allowed('\\' . $source));
        }
    }

    public function test_list_shows_only_visible_reports_on_allowed_sources(): void {
        $data = $this->data($this->manager, 'list_custom_reports', []);
        $this->assertSame(
            [(int) $this->users->get('id')],
            array_column($data['reports'], 'report_id'),
            'The courses report is not shared with the manager and the notes report is on a source left out'
        );
        $this->assertSame('People of the site', $data['reports'][0]['name']);
        $this->assertNotSame('', $data['reports'][0]['source']);
        $this->assertSame(
            ['report_id', 'name', 'source', 'time_modified', 'url', 'available', 'unavailable_reason'],
            array_keys($data['reports'][0])
        );

        // The administrator sees every report, except the one on a source left out.
        $admin = get_admin();
        $data = $this->data($admin, 'list_custom_reports', ['limit' => 1], 'admin');
        $this->assertCount(1, $data['reports']);
        $this->assertSame('Courses', $data['reports'][0]['name']);
        [$result] = $this->run_tool($admin, 'list_custom_reports', ['limit' => 1], 'admin');
        $cursor = $result->envelope['meta']['next_cursor'];
        $this->assertNotNull($cursor);
        $data = $this->data($admin, 'list_custom_reports', ['limit' => 1, 'cursor' => $cursor], 'admin');
        $this->assertSame('People of the site', $data['reports'][0]['name']);
        [$result] = $this->run_tool($admin, 'list_custom_reports', ['limit' => 1, 'cursor' => $cursor], 'admin');
        $this->assertNull($result->envelope['meta']['next_cursor']);
    }

    public function test_teacher_profile_gets_nothing_even_in_the_audience(): void {
        foreach (self::TOOLS as $tool) {
            $args = $tool === 'get_custom_report_rows' ? ['report_id' => (int) $this->users->get('id')] : [];
            [$result] = $this->run_tool($this->teacher, $tool, $args, 'teacher');
            $this->assertTrue($result->iserror, "{$tool} refused below the manager profile");
            $this->assertArrayNotHasKey('data', array_filter($result->envelope));
        }
    }

    public function test_rows_are_plain_text_and_count_against_the_budget(): void {
        $sink = $this->redirectEvents();
        $id = (int) $this->users->get('id');
        [$result, $grant] = $this->run_tool(
            $this->manager,
            'get_custom_report_rows',
            ['report_id' => $id, 'limit' => 2],
            'manager'
        );
        $this->assertFalse($result->iserror, json_encode($result->envelope['error'] ?? null));
        $data = $result->envelope['data'];
        $this->assertCount(2, $data['columns']);
        $this->assertCount(2, $data['rows']);
        $this->assertGreaterThanOrEqual(5, $data['total_rows'], 'Admin, guest excluded or not, and the four users');
        $this->assertSame(2, exposure_budget::used($grant->grantid), 'Every row counts');
        $this->assertNotNull($result->envelope['meta']['next_cursor']);
        $events = array_filter($sink->get_events(), static fn($e) => $e instanceof \core_reportbuilder\event\report_viewed);
        $this->assertCount(1, $events);
        $sink->close();

        // Every page of the whole report together: each row once, as text.
        $all = [];
        $cursor = null;
        do {
            [$result] = $this->run_tool($this->manager, 'get_custom_report_rows', ['report_id' => $id, 'limit' => 2]
                + ($cursor ? ['cursor' => $cursor] : []), 'manager');
            foreach ($result->envelope['data']['rows'] as $row) {
                $all[] = implode('|', $row['cells_user_content']);
            }
            $cursor = $result->envelope['meta']['next_cursor'];
        } while ($cursor);
        $this->assertCount($data['total_rows'], $all);
        $this->assertNotEmpty(preg_grep('/^Yara /', $all));
        $this->assertNotEmpty(preg_grep('/Zed Hidden/', $all));

        // The page size of a cursor cannot change.
        [$first] = $this->run_tool($this->manager, 'get_custom_report_rows', ['report_id' => $id, 'limit' => 2], 'manager');
        [$result] = $this->run_tool($this->manager, 'get_custom_report_rows', ['report_id' => $id, 'limit' => 3,
            'cursor' => $first->envelope['meta']['next_cursor']], 'manager');
        $this->assertSame('validation_error', $result->error_code());
    }

    public function test_reports_out_of_reach_cannot_be_read(): void {
        global $DB;
        // Not shared with the manager; on a source left out; a system report; a missing one: the same answer.
        $this->setAdminUser();
        $rb = $this->getDataGenerator()->get_plugin_generator('core_reportbuilder');
        $other = $rb->create_report(['name' => 'System', 'source' => custom_report_helper::SOURCES[0], 'default' => false]);
        $rb->create_audience(['reportid' => $other->get('id'), 'classname' => manual::class,
            'configdata' => ['users' => [$this->manager->id]]]);
        $this->setUser(null);
        $DB->set_field('reportbuilder_report', 'type', 1, ['id' => $other->get('id')]);
        $system = (int) $other->get('id');
        foreach ([(int) $this->courses->get('id'), (int) $this->notes->get('id'), (int) $system, 999999] as $id) {
            [$result, $grant] = $this->run_tool($this->manager, 'get_custom_report_rows', ['report_id' => $id], 'manager');
            $this->assertSame('not_found', $result->error_code(), "report {$id}");
            $this->assertSame(custom_report_helper::NOT_FOUND, $result->envelope['error']['message']);
            $this->assertSame(0, exposure_budget::used($grant->grantid));
        }
        // Even the administrator cannot read the report on a source left out.
        [$result] = $this->run_tool(
            get_admin(),
            'get_custom_report_rows',
            ['report_id' => (int) $this->notes->get('id')],
            'admin'
        );
        $this->assertSame('not_found', $result->error_code());
        // The Messages source of Moodle 5.x, when it exists, is refused the same way.
        if (class_exists('\\core_message\\reportbuilder\\datasource\\messages')) {
            $rb = $this->getDataGenerator()->get_plugin_generator('core_reportbuilder');
            $this->setAdminUser();
            $messages = $rb->create_report(['name' => 'Messages', 'source' => 'core_message\\reportbuilder\\datasource\\messages',
                'default' => true]);
            $this->setUser(null);
            $data = $this->data(get_admin(), 'list_custom_reports', [], 'admin');
            $this->assertNotContains((int) $messages->get('id'), array_column($data['reports'], 'report_id'));
            [$result] = $this->run_tool(
                get_admin(),
                'get_custom_report_rows',
                ['report_id' => (int) $messages->get('id')],
                'admin'
            );
            $this->assertSame('not_found', $result->error_code());
        }
    }

    public function test_saved_filters_of_the_user_are_not_applied_nor_written(): void {
        global $DB;
        $id = (int) $this->users->get('id');
        $total = $this->data($this->manager, 'get_custom_report_rows', ['report_id' => $id, 'limit' => 50])['total_rows'];
        // The manager saved a filter for himself in Moodle: the connector reads the report as saved, without it.
        $this->setAdminUser();
        $this->getDataGenerator()->get_plugin_generator('core_reportbuilder')->create_filter(['reportid' => $id,
            'uniqueidentifier' => 'user:username']);
        $this->setUser(null);
        \core_reportbuilder\local\helpers\user_filter_manager::set($id, [
            'user:username_operator' => \core_reportbuilder\local\filters\text::IS_EQUAL_TO,
            'user:username_value' => 'admin',
        ], (int) $this->manager->id);
        $saved = \core_reportbuilder\local\helpers\user_filter_manager::get($id, (int) $this->manager->id);
        $before = $DB->count_records('user_preferences', ['userid' => $this->manager->id]);
        $all = $this->data($this->manager, 'get_custom_report_rows', ['report_id' => $id, 'limit' => 50]);
        $this->assertSame($total, $all['total_rows'], 'The personal filter is not applied');
        $this->assertCount($all['total_rows'], $all['rows']);
        $this->assertSame($before, $DB->count_records('user_preferences', ['userid' => $this->manager->id]));
        $this->assertSame($saved, \core_reportbuilder\local\helpers\user_filter_manager::get($id, (int) $this->manager->id));
    }

    public function test_switched_off_custom_reports_are_refused(): void {
        set_config('enablecustomreports', 0);
        foreach (['list_custom_reports', 'describe_report_sources'] as $tool) {
            [$result] = $this->run_tool($this->manager, $tool, [], 'manager');
            $this->assertSame('conflict', $result->error_code(), $tool);
        }
    }

    public function test_sources_are_only_the_closed_list_and_carry_no_data(): void {
        global $DB;
        $before = $DB->count_records('reportbuilder_report');
        $data = $this->data($this->manager, 'describe_report_sources', []);
        $this->assertSame(array_keys(custom_report_helper::KEYS), array_column($data['sources'], 'source'));
        $this->assertSame(array_values(custom_report_helper::KEYS), custom_report_helper::SOURCES);
        foreach ($data['sources'] as $source) {
            $this->assertNotSame('', $source['name']);
            $this->assertGreaterThan(0, $source['column_count'], $source['source']);
            $this->assertArrayNotHasKey('columns', $source);
        }
        $users = $this->data($this->manager, 'describe_report_sources', ['source' => 'users'])['sources'];
        $this->assertCount(1, $users);
        $ids = array_column($users[0]['columns'], 'id');
        $this->assertContains('user:fullname', $ids);
        $this->assertContains('user:username', array_column($users[0]['conditions'], 'id'));
        $this->assertContains('user:username', array_column($users[0]['filters'], 'id'));
        $this->assertSame(['id', 'title', 'group'], array_keys($users[0]['columns'][0]));
        $this->assertStringNotContainsString('Mona', json_encode($users), 'No data of the site');
        // Nothing was saved while building the sources.
        $this->assertSame($before, $DB->count_records('reportbuilder_report'));
        // A source outside the list is not even a valid argument.
        [$result] = $this->run_tool($this->manager, 'describe_report_sources', ['source' => 'messages'], 'manager');
        $this->assertSame('validation_error', $result->error_code());
    }

    public function test_a_manager_of_one_category_gets_nothing(): void {
        $generator = $this->getDataGenerator();
        $category = $generator->create_category();
        $catmanager = $generator->create_user(['firstname' => 'Cata']);
        $generator->role_assign($this->manager_role(), $catmanager->id, \context_coursecat::instance($category->id)->id);
        $this->setAdminUser();
        $generator->get_plugin_generator('core_reportbuilder')->create_audience(['reportid' => $this->users->get('id'),
            'classname' => manual::class, 'configdata' => ['users' => [$catmanager->id]]]);
        $this->setUser(null);
        foreach (self::TOOLS as $tool) {
            $args = $tool === 'get_custom_report_rows' ? ['report_id' => (int) $this->users->get('id')] : [];
            [$result] = $this->run_tool($catmanager, $tool, $args, 'manager');
            $this->assertSame('permission_denied', $result->error_code(), $tool);
        }
    }

    public function test_reports_tied_to_courses_are_refused_when_the_site_limits_categories(): void {
        $category = $this->getDataGenerator()->create_category();
        set_config('allowedcategories', (string) $category->id, 'local_pluginiaconnect');
        $admin = get_admin();
        [$result] = $this->run_tool($admin, 'get_custom_report_rows', ['report_id' => (int) $this->courses->get('id')], 'admin');
        $this->assertSame('conflict', $result->error_code());
        // Reports on users are not tied to courses and are still read.
        $this->data($admin, 'get_custom_report_rows', ['report_id' => (int) $this->users->get('id')], 'admin');
        unset_config('allowedcategories', 'local_pluginiaconnect');
        set_config('excludedcourses', '99999', 'local_pluginiaconnect');
        [$result] = $this->run_tool($admin, 'get_custom_report_rows', ['report_id' => (int) $this->courses->get('id')], 'admin');
        $this->assertSame('conflict', $result->error_code());
    }

    public function test_sources_need_the_right_to_build_reports(): void {
        assign_capability('moodle/reportbuilder:edit', CAP_PROHIBIT, $this->manager_role(), \context_system::instance()->id, true);
        [$result] = $this->run_tool($this->manager, 'describe_report_sources', [], 'manager');
        $this->assertSame('permission_denied', $result->error_code());
    }
}
