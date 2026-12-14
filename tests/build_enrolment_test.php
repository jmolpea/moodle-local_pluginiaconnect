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

use local_pluginiaconnect\local\build\enrolment_service;
use local_pluginiaconnect\local\build\provenance;
use local_pluginiaconnect\local\guardrail\approval_service;
use local_pluginiaconnect\local\mcp\call_pipeline;
use local_pluginiaconnect\local\mcp\tool_registry;
use local_pluginiaconnect\local\policy\profile;
use local_pluginiaconnect\local\policy\scope;
use local_pluginiaconnect\local\tool\build\add_enrolment_method;
use local_pluginiaconnect\local\tool\build\update_enrolment_method;
use local_pluginiaconnect\local\tool\tool_exception;
use local_pluginiaconnect\local\tool\tool_requirement;
use local_pluginiaconnect\local\urls;
use local_pluginiaconnect\local\user_session;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/local/pluginiaconnect/tests/fixtures/mcp_fixture.php');

#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\build\enrolment_service::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\build\add_enrolment_method::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\build\update_enrolment_method::class)]
/**
 * Amendment 4, B12 and B13: enrolment methods of the course-building connection.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 *
 * @covers     \local_pluginiaconnect\local\build\enrolment_service
 * @covers     \local_pluginiaconnect\local\tool\build\add_enrolment_method
 * @covers     \local_pluginiaconnect\local\tool\build\update_enrolment_method
 */
final class build_enrolment_test extends \advanced_testcase {
    /** @var string A key the tests look for in every output. */
    private const KEY = 'Secret-Key-4711';

    /** @var \stdClass Visible course. */
    private \stdClass $course;
    /** @var \stdClass Editing teacher of the course. */
    private \stdClass $teacher;
    /** @var int Id of the student role. */
    private int $studentrole;

    /**
     * A visible course with an editing teacher; self, guest and cohort enabled on the site.
     */
    protected function setUp(): void {
        global $DB;
        parent::setUp();
        $this->resetAfterTest();
        set_config('enrol_plugins_enabled', 'manual,guest,self,cohort');
        $this->course = $this->getDataGenerator()->create_course(['fullname' => 'Physics', 'visible' => 1]);
        $this->teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
        $this->studentrole = (int) $DB->get_field('role', 'id', ['shortname' => 'student']);
    }

    /**
     * Code of the tool_exception a call throws.
     *
     * @param callable $call Call.
     * @return array [code, message]
     */
    private function failure(callable $call): array {
        try {
            $call();
        } catch (tool_exception $e) {
            return [$e->error_code(), $e->getMessage()];
        }
        $this->fail('The call should have failed.');
    }

    /**
     * Both tools belong to the course-building connection, need build.write and the approval on the site, and their
     * input schema has no uri format and no forbidden top-level name.
     */
    public function test_definitions(): void {
        foreach ([add_enrolment_method::class, update_enrolment_method::class] as $class) {
            $this->assertSame(urls::ENDPOINT_BUILD, $class::endpoint());
            $requirement = $class::requirement();
            $this->assertSame(profile::TEACHER, $requirement->profile);
            $this->assertSame('build.write', $requirement->scope);
            $this->assertTrue($requirement->write);
            $this->assertSame(tool_requirement::APPROVAL_APPROVAL, $requirement->approval);
            $definition = $class::definition();
            $this->assertArrayNotHasKey('confirm_token', $definition->properties);
            $this->assertStringNotContainsString('"format":"uri"', json_encode($definition->input_schema()));
            foreach (array_keys($definition->properties) as $name) {
                $this->assertDoesNotMatchRegularExpression('/url|html|file/', $name);
            }
            $this->assertNotContains('key', $class::output_fields(profile::TEACHER));
            $this->assertNotContains('password', $class::output_fields(profile::TEACHER));
        }
    }

    /**
     * Only enabled methods are offered; course invitation only where it is installed and enabled.
     */
    public function test_available_methods(): void {
        $methods = enrolment_service::available_methods();
        $this->assertArrayHasKey('self', $methods);
        $this->assertArrayHasKey('guest', $methods);
        $this->assertArrayHasKey('cohort', $methods);
        $this->assertArrayHasKey('key', $methods['self']['schema']['properties']);
        $this->assertArrayNotHasKey('key', $methods['guest']['schema']['properties']);
        if (!enrol_get_plugin('courseinvitation')) {
            $this->assertArrayNotHasKey('courseinvitation', $methods);
        }
        set_config('enrol_plugins_enabled', 'manual,self');
        $this->assertSame(['self'], array_keys(enrolment_service::available_methods()));
        [$code] = $this->failure(fn() => enrolment_service::validate(['type' => 'guest', 'settings' => []], $this->course, ''));
        $this->assertSame('conflict', $code);
    }

    /**
     * Self enrolment with a key: the key is stored, never described, the role is the student role, the method is on and
     * recorded as built.
     */
    public function test_add_self_with_key(): void {
        global $DB;
        $this->setUser($this->teacher);
        $method = ['type' => 'self', 'settings' => ['name' => 'Spring intake', 'key' => self::KEY, 'max_enrolled' => 30,
            'enrol_start' => '2027-01-10T00:00:00+01:00', 'enrolment_period_days' => 90,
            'welcome_message' => ['send' => true, 'text' => 'Welcome to {$a->coursename}.']]];
        enrolment_service::validate($method, $this->course, 'enrolment_methods[0]');
        $lines = enrolment_service::describe($method, $this->course, false);
        $text = implode("\n", $lines);
        $this->assertStringContainsString('with an enrolment key', $text);
        $this->assertStringNotContainsString(self::KEY, $text);
        $this->assertStringNotContainsString('anyone with an account', $text);
        $id = enrolment_service::add($this->course, $method, (int) $this->teacher->id, null, 'add_enrolment_method');
        $instance = $DB->get_record('enrol', ['id' => $id], '*', MUST_EXIST);
        $this->assertSame('self', $instance->enrol);
        $this->assertSame(self::KEY, $instance->password);
        $this->assertSame($this->studentrole, (int) $instance->roleid);
        $this->assertSame(ENROL_INSTANCE_ENABLED, (int) $instance->status);
        $this->assertSame(30, (int) $instance->customint3);
        $this->assertSame(90 * DAYSECS, (int) $instance->enrolperiod);
        $this->assertSame('Welcome to {$a->coursename}.', $instance->customtext1);
        $this->assertGreaterThan(0, (int) $instance->customint4);
        $this->assertTrue(provenance::is_built(provenance::ENROL, $id));
    }

    /**
     * Self enrolment without a key warns that anyone can enrol when the course is or will become visible.
     */
    public function test_self_without_key_warns(): void {
        $this->setUser($this->teacher);
        $method = ['type' => 'self', 'settings' => []];
        $this->assertStringContainsString(
            'anyone with an account on the site can enrol',
            implode("\n", enrolment_service::describe($method, $this->course, false))
        );
        $this->assertStringContainsString('WITHOUT a key', implode("\n", enrolment_service::describe(
            $method,
            $this->course,
            false
        )));
        $hidden = $this->getDataGenerator()->create_course(['visible' => 0]);
        $this->getDataGenerator()->enrol_user($this->teacher->id, $hidden->id, 'editingteacher');
        $this->assertStringNotContainsString('Warning', implode("\n", enrolment_service::describe($method, $hidden, false)));
        $this->assertStringContainsString(
            'anyone with an account on the site can enrol',
            implode("\n", enrolment_service::describe($method, $hidden, true))
        );
    }

    /**
     * Never a role other than student; never a setting of another method; paths in the messages.
     */
    public function test_refusals(): void {
        global $DB;
        $this->setUser($this->teacher);
        $teacherrole = (int) $DB->get_field('role', 'id', ['shortname' => 'editingteacher']);
        [$code, $message] = $this->failure(fn() => enrolment_service::validate(
            ['type' => 'self', 'settings' => ['role_id' => $teacherrole]],
            $this->course,
            'enrolment_methods[1]'
        ));
        $this->assertSame('validation_error', $code);
        $this->assertStringStartsWith('enrolment_methods[1].settings.role_id:', $message);
        [$code, $message] = $this->failure(fn() => enrolment_service::validate(
            ['type' => 'guest', 'settings' => ['key' => 'x']],
            $this->course,
            ''
        ));
        $this->assertSame('validation_error', $code);
        $this->assertStringStartsWith('settings.key:', $message);
        [$code] = $this->failure(fn() => enrolment_service::validate(['type' => 'manual'], $this->course, ''));
        $this->assertSame('validation_error', $code);
        [$code] = $this->failure(fn() => enrolment_service::validate(
            ['type' => 'self', 'settings' => ['enrol_start' => '2027-02-01T00:00:00Z', 'enrol_end' => '2027-01-01T00:00:00Z']],
            $this->course,
            ''
        ));
        $this->assertSame('validation_error', $code);
        // A student cannot configure enrolment methods.
        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->setUser($student);
        $this->expectException(\required_capability_exception::class);
        enrolment_service::validate(['type' => 'self', 'settings' => []], $this->course, '');
    }

    /**
     * Guest access: a warning without a password, a single instance per course.
     */
    public function test_guest(): void {
        global $DB;
        $this->setUser($this->teacher);
        $DB->delete_records('enrol', ['courseid' => $this->course->id, 'enrol' => 'guest']);
        $method = ['type' => 'guest', 'settings' => []];
        $text = implode("\n", enrolment_service::describe($method, $this->course, false));
        $this->assertStringContainsString('anyone can enter the course as a guest without an account', $text);
        $id = enrolment_service::add(
            $this->course,
            ['type' => 'guest', 'settings' => ['password' => self::KEY]],
            (int) $this->teacher->id,
            null,
            'add_enrolment_method'
        );
        $this->assertSame(self::KEY, $DB->get_field('enrol', 'password', ['id' => $id]));
        [$code] = $this->failure(fn() => enrolment_service::validate($method, $this->course, ''));
        $this->assertSame('conflict', $code);
    }

    /**
     * Cohort sync: only a cohort the teacher may view; the members are enrolled as students in the group chosen.
     */
    public function test_cohort(): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/cohort/lib.php');
        $cohort = $this->getDataGenerator()->create_cohort(['name' => 'Year 2']);
        $member = $this->getDataGenerator()->create_user();
        cohort_add_member($cohort->id, $member->id);
        $group = $this->getDataGenerator()->create_group(['courseid' => $this->course->id]);
        $other = $this->getDataGenerator()->create_course();
        $foreigngroup = $this->getDataGenerator()->create_group(['courseid' => $other->id]);
        $this->setUser($this->teacher);
        $method = ['type' => 'cohort', 'settings' => ['cohort_id' => (int) $cohort->id, 'group_id' => (int) $group->id]];
        [$code] = $this->failure(fn() => enrolment_service::validate($method, $this->course, ''));
        $this->assertContains($code, ['not_found', 'conflict']);
        // Authenticated users may view the cohorts of the site.
        $userrole = (int) $DB->get_field('role', 'id', ['shortname' => 'user']);
        assign_capability('moodle/cohort:view', CAP_ALLOW, $userrole, \context_system::instance()->id, true);
        [$code] = $this->failure(fn() => enrolment_service::validate(
            ['type' => 'cohort', 'settings' => ['cohort_id' => (int) $cohort->id, 'group_id' => (int) $foreigngroup->id]],
            $this->course,
            ''
        ));
        $this->assertSame('not_found', $code);
        [$code] = $this->failure(fn() => enrolment_service::validate(['type' => 'cohort', 'settings' => []], $this->course, ''));
        $this->assertSame('validation_error', $code);
        $text = implode("\n", enrolment_service::describe($method, $this->course, false));
        $this->assertStringContainsString("'Year 2'", $text);
        $this->assertStringContainsString('1 current member', $text);
        $id = enrolment_service::add($this->course, $method, (int) $this->teacher->id, 7, 'add_enrolment_method');
        $this->assertTrue(is_enrolled(\context_course::instance($this->course->id), $member));
        $this->assertTrue(groups_is_member($group->id, $member->id));
        $this->assertSame($this->studentrole, (int) $DB->get_field('enrol', 'roleid', ['id' => $id]));
        // The cohort of a sync never changes.
        $instance = $DB->get_record('enrol', ['id' => $id]);
        $cohort2 = $this->getDataGenerator()->create_cohort();
        [$code] = $this->failure(fn() => enrolment_service::validate(
            ['type' => 'cohort', 'settings' => ['cohort_id' => (int) $cohort2->id]],
            $this->course,
            '',
            $instance
        ));
        $this->assertSame('validation_error', $code);
    }

    /**
     * A change only touches the settings sent, never the status, and refuses a method with another role.
     */
    public function test_update(): void {
        global $DB;
        $this->setUser($this->teacher);
        $id = enrolment_service::add($this->course, ['type' => 'self', 'settings' => ['key' => self::KEY,
            'max_enrolled' => 10]], (int) $this->teacher->id, null, 'add_enrolment_method');
        $plugin = enrol_get_plugin('self');
        $instance = $DB->get_record('enrol', ['id' => $id]);
        $plugin->update_status($instance, ENROL_INSTANCE_DISABLED);
        $instance = $DB->get_record('enrol', ['id' => $id]);
        $this->assertFalse(enrolment_service::is_change($this->course, $instance, ['max_enrolled' => 10]));
        $change = ['key' => ''];
        $this->assertTrue(enrolment_service::is_change($this->course, $instance, $change));
        $text = implode("\n", enrolment_service::describe(
            ['type' => 'self', 'settings' => $change],
            $this->course,
            false,
            $instance
        ));
        $this->assertStringContainsString('WITHOUT a key', $text);
        $this->assertStringContainsString('stays off', $text);
        $this->assertStringNotContainsString(self::KEY, $text);
        enrolment_service::update($this->course, $instance, $change);
        $after = $DB->get_record('enrol', ['id' => $id]);
        $this->assertSame('', (string) $after->password);
        $this->assertSame(10, (int) $after->customint3);
        $this->assertSame(ENROL_INSTANCE_DISABLED, (int) $after->status);
        // A method that enrols as teacher is not changed here.
        $DB->set_field('enrol', 'roleid', (int) $DB->get_field('role', 'id', ['shortname' => 'editingteacher']), ['id' => $id]);
        $instance = $DB->get_record('enrol', ['id' => $id]);
        [$code] = $this->failure(fn() => enrolment_service::validate(
            ['type' => 'self', 'settings' => ['max_enrolled' => 5]],
            $this->course,
            '',
            $instance
        ));
        $this->assertSame('conflict', $code);
    }

    /**
     * Through the pipeline: the request waits for the approval, the key never appears in any answer, the method is
     * added after the approval and recorded with the action.
     */
    public function test_tool_through_the_pipeline(): void {
        global $DB;
        if (tool_registry::get('add_enrolment_method') === null) {
            $this->markTestSkipped('The tool is not in the registry yet.');
        }
        \local_pluginiaconnect_mcp_fixture::enable();
        foreach (['add_enrolment_method', 'update_enrolment_method'] as $tool) {
            set_config("tool_{$tool}_teacher", 1, 'local_pluginiaconnect');
        }
        [, $grant] = \local_pluginiaconnect_mcp_fixture::grant(
            $this->teacher->id,
            'teacher',
            scope::max_for_profile('teacher'),
            ['resource' => urls::resource_for(urls::ENDPOINT_BUILD)]
        );
        $args = ['course_id' => (int) $this->course->id, 'type' => 'self', 'settings' => ['key' => self::KEY]];
        $before = $DB->count_records('enrol', ['courseid' => $this->course->id]);
        $result = call_pipeline::run(
            $grant,
            user_session::load($grant),
            'add_enrolment_method',
            $args,
            \core\uuid::generate(),
            '192.0.2.7'
        );
        $this->assertFalse($result->iserror, json_encode($result->envelope['error'] ?? null));
        $this->assertSame('approval_pending', $result->envelope['status']);
        $this->assertStringNotContainsString(self::KEY, json_encode($result->envelope));
        $this->assertSame($before, $DB->count_records('enrol', ['courseid' => $this->course->id]));
        $this->setUser($this->teacher);
        $action = approval_service::load((int) $result->envelope['data']['action_id'], (int) $this->teacher->id);
        $summary = approval_service::current_summary($action, $this->teacher);
        $this->assertStringNotContainsString(self::KEY, $summary);
        [$outcome] = approval_service::approve(
            (int) $action->id,
            $this->teacher,
            hash('sha256', $summary),
            \core\uuid::generate(),
            null
        );
        $this->assertSame('executed', $outcome);
        $instance = $DB->get_record('enrol', ['courseid' => $this->course->id, 'password' => self::KEY], '*', MUST_EXIST);
        $built = provenance::for_course((int) $this->course->id)[provenance::ENROL];
        $this->assertSame((int) $action->id, (int) $built[(int) $instance->id]->actionid);
        foreach ($DB->get_records('local_pluginiaconnect_audit') as $record) {
            $this->assertStringNotContainsString(self::KEY, json_encode($record));
        }
        $stored = $DB->get_field('local_pluginiaconnect_action', 'result', ['id' => $action->id]);
        $this->assertStringNotContainsString(self::KEY, (string) $stored);
    }
}
