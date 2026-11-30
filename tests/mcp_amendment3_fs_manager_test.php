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
require_once($CFG->dirroot . '/cohort/lib.php');

#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\read\list_category_courses::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\read\list_course_requests::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\read\get_course_custom_fields::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\read\list_course_enrolment_methods::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\read\list_course_role_assignments::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\read\list_cohorts::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\read\list_cohort_members::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\read\get_user_overview::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\read\list_site_badges::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\read\list_competency_frameworks::class)]
/**
 * Reads of the manager, amendment 3, C.4, fourth batch, built for the extended connection (D31).
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 *
 * @covers     \local_pluginiaconnect\local\tool\read\list_category_courses
 * @covers     \local_pluginiaconnect\local\tool\read\list_course_requests
 * @covers     \local_pluginiaconnect\local\tool\read\get_course_custom_fields
 * @covers     \local_pluginiaconnect\local\tool\read\list_course_enrolment_methods
 * @covers     \local_pluginiaconnect\local\tool\read\list_course_role_assignments
 * @covers     \local_pluginiaconnect\local\tool\read\list_cohorts
 * @covers     \local_pluginiaconnect\local\tool\read\list_cohort_members
 * @covers     \local_pluginiaconnect\local\tool\read\get_user_overview
 * @covers     \local_pluginiaconnect\local\tool\read\list_site_badges
 * @covers     \local_pluginiaconnect\local\tool\read\list_competency_frameworks
 */
final class mcp_amendment3_fs_manager_test extends \advanced_testcase {
    /** @var array Tool => [minimum profile, scope] as amendment 3, C.4, says. */
    private const TOOLS = [
        'list_category_courses' => ['manager', 'manage.read'],
        'list_course_requests' => ['manager', 'manage.read'],
        'get_course_custom_fields' => ['manager', 'manage.read'],
        'list_course_enrolment_methods' => ['manager', 'manage.read'],
        'list_course_role_assignments' => ['manager', 'manage.read'],
        'list_cohorts' => ['manager', 'manage.read'],
        'list_cohort_members' => ['manager', 'users.read'],
        'get_user_overview' => ['manager', 'users.read'],
        'list_site_badges' => ['manager', 'reports.read'],
        'list_competency_frameworks' => ['manager', 'manage.read'],
    ];

    /** @var \stdClass Site manager. */
    private \stdClass $manager;
    /** @var \stdClass Manager of category A only. */
    private \stdClass $catmanager;
    /** @var \stdClass Teacher. */
    private \stdClass $teacher;
    /** @var \stdClass Student. */
    private \stdClass $student;
    /** @var \stdClass Course in category A. */
    private \stdClass $course;
    /** @var \core_course_category Category A. */
    private $cata;
    /** @var \core_course_category Category B. */
    private $catb;

    /**
     * Two categories with a course each, a site manager, a manager of category A, a teacher and a student.
     */
    protected function setUp(): void {
        global $DB;
        parent::setUp();
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $this->cata = $generator->create_category(['name' => 'Category A']);
        $this->catb = $generator->create_category(['name' => 'Category B']);
        $this->course = $generator->create_course(['fullname' => 'Biology', 'category' => $this->cata->id]);
        $generator->create_course(['fullname' => 'Hidden one', 'category' => $this->cata->id, 'visible' => 0]);
        $generator->create_course(['fullname' => 'Chemistry', 'category' => $this->catb->id]);
        $managerrole = (int) $DB->get_field('role', 'id', ['shortname' => 'manager']);
        $this->manager = $generator->create_user(['firstname' => 'Mona']);
        $generator->role_assign($managerrole, $this->manager->id);
        $this->catmanager = $generator->create_user(['firstname' => 'Carl']);
        $generator->role_assign($managerrole, $this->catmanager->id, \context_coursecat::instance($this->cata->id)->id);
        $this->teacher = $generator->create_and_enrol($this->course, 'editingteacher', ['firstname' => 'Tess']);
        $this->student = $generator->create_and_enrol($this->course, 'student', ['firstname' => 'Sam',
            'idnumber' => 'SECRET-IDNUMBER', 'lastip' => '203.0.113.9']);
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
        string $profile = 'manager',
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
        foreach (['SECRET-', '203.0.113.9', 'HIDDEN-INSTRUCTION'] as $absent) {
            $this->assertStringNotContainsString($absent, json_encode($result->envelope), $tool);
        }
        return $result;
    }

    /**
     * Data of a call that must succeed.
     *
     * @param \stdClass $user User.
     * @param string $tool Tool.
     * @param array $args Arguments.
     * @return array
     */
    private function data(\stdClass $user, string $tool, array $args): array {
        $result = $this->run_tool($user, $tool, $args);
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
        string $profile = 'manager',
        string $endpoint = urls::ENDPOINT_EXTENDED
    ): string {
        $result = $this->run_tool($user, $tool, $args, $profile, $endpoint);
        $this->assertTrue($result->iserror, "{$tool} should have failed: " . json_encode($result->envelope));
        return (string) $result->error_code();
    }

    /**
     * Denied to a teacher connection and unknown on the base endpoint.
     *
     * @param string $tool Tool.
     * @param array $args Arguments that work for the manager.
     */
    private function assert_denials(string $tool, array $args): void {
        $this->assertNotSame('', $this->code($this->teacher, $tool, $args, 'teacher'), $tool);
        $this->assertSame('not_found', $this->code($this->manager, $tool, $args, 'manager', urls::ENDPOINT_BASE), $tool);
    }

    /**
     * The tools are of the extended connection, with the profile and scope of C.4, and start off.
     */
    public function test_tools_belong_to_the_extended_connection_and_start_off(): void {
        foreach (self::TOOLS as $tool => [$profile, $scopename]) {
            $class = tool_registry::base()[$tool] ?? null;
            $this->assertNotNull($class, $tool);
            $this->assertSame(urls::ENDPOINT_EXTENDED, tool_registry::endpoint_of($class), $tool);
            $requirement = $class::requirement();
            $this->assertSame($profile, $requirement->profile, $tool);
            $this->assertSame($scopename, $requirement->scope, $tool);
            $this->assertFalse($requirement->write, $tool);
            $this->assertNotContains($tool, site_policy::ORIGINAL_READS, $tool);
            unset_config("tool_{$tool}_admin", 'local_pluginiaconnect');
            $this->assertFalse(site_policy::is_tool_enabled($tool, 'admin'), "{$tool} starts off (D23)");
            $this->assertArrayNotHasKey($tool, tool_registry::all_for_endpoint(urls::ENDPOINT_BASE));
        }
    }

    /**
     * Courses of a category, hidden ones only with the capability; a category manager only in theirs.
     */
    public function test_category_courses(): void {
        global $DB;
        // Hidden courses are out of the scope of the connector unless the site lets them in.
        $data = $this->data($this->manager, 'list_category_courses', ['category_id' => (int) $this->cata->id]);
        $this->assertSame(['Biology'], array_column($data['courses'], 'full_name'));
        set_config('includehiddencourses', 1, 'local_pluginiaconnect');
        $data = $this->data($this->manager, 'list_category_courses', ['category_id' => (int) $this->cata->id]);
        $this->assertSame(['Biology', 'Hidden one'], array_column($data['courses'], 'full_name'));
        $data = $this->data($this->catmanager, 'list_category_courses', ['category_id' => (int) $this->cata->id]);
        $this->assertSame(2, $data['total']);
        $this->assertSame('permission_denied', $this->code(
            $this->catmanager,
            'list_category_courses',
            ['category_id' => (int) $this->catb->id]
        ));
        $role = (int) $DB->get_field('role', 'id', ['shortname' => 'manager']);
        assign_capability(
            'moodle/course:viewhiddencourses',
            CAP_PROHIBIT,
            $role,
            \context_coursecat::instance($this->cata->id)->id,
            true
        );
        $data = $this->data($this->catmanager, 'list_category_courses', ['category_id' => (int) $this->cata->id]);
        $this->assertSame(['Biology'], array_column($data['courses'], 'full_name'));
        $this->assertSame('not_found', $this->code($this->manager, 'list_category_courses', ['category_id' => 999999]));
        $this->assert_denials('list_category_courses', ['category_id' => (int) $this->cata->id]);
    }

    /**
     * Course requests: the reason leaves as plain text, and only for who may approve.
     */
    public function test_course_requests(): void {
        global $DB;
        $DB->insert_record('course_request', (object) ['fullname' => 'Astronomy', 'shortname' => 'AST',
            'summary' => 'Stars<span style="display:none">HIDDEN-INSTRUCTION</span>', 'summaryformat' => FORMAT_HTML,
            'category' => $this->cata->id, 'reason' => '<b>Need it</b>', 'requester' => $this->teacher->id,
            'password' => '']);
        $data = $this->data($this->manager, 'list_course_requests', []);
        $this->assertSame(1, $data['total']);
        $this->assertSame('need it', strtolower($data['requests'][0]['reason']));
        $this->assertSame('Category A', $data['requests'][0]['category']);
        // A category manager does not hold moodle/site:approvecourse in the system context.
        $this->assertSame('permission_denied', $this->code($this->catmanager, 'list_course_requests', []));
        $this->assert_denials('list_course_requests', []);
    }

    /**
     * Enrolment methods never give the key; role assignments name people only by name.
     */
    public function test_enrolment_methods_and_role_assignments(): void {
        global $DB;
        $self = enrol_get_plugin('self');
        $self->add_instance($this->course, ['password' => 'SECRET-KEY', 'status' => ENROL_INSTANCE_ENABLED]);
        $args = ['course_id' => (int) $this->course->id];
        $data = $this->data($this->manager, 'list_course_enrolment_methods', $args);
        $bykind = array_column($data['methods'], null, 'kind');
        $this->assertTrue($bykind['self']['has_key']);
        $this->assertSame(2, $bykind['manual']['enrolments']);
        $this->assert_denials('list_course_enrolment_methods', $args);

        $data = $this->data($this->manager, 'list_course_role_assignments', $args);
        $this->assertSame(2, $data['total']);
        $this->assertContains((int) $this->student->id, array_column($data['assignments'], 'user_id'));
        $this->assertArrayNotHasKey('email', $data['assignments'][0]);
        $role = (int) $DB->get_field('role', 'id', ['shortname' => 'manager']);
        assign_capability('moodle/role:review', CAP_PROHIBIT, $role, \context_coursecat::instance($this->cata->id)->id, true);
        $this->assertSame('permission_denied', $this->code($this->catmanager, 'list_course_role_assignments', $args));
        $this->assert_denials('list_course_role_assignments', $args);
    }

    /**
     * Custom fields follow their visibility.
     */
    public function test_course_custom_fields(): void {
        $generator = $this->getDataGenerator()->get_plugin_generator('core_customfield');
        $category = $generator->create_category(['name' => 'Extra']);
        $generator->create_field(['categoryid' => $category->get('id'), 'shortname' => 'level', 'name' => 'Level',
            'type' => 'text', 'configdata' => ['visibility' => 2]]);
        $generator->create_field(['categoryid' => $category->get('id'), 'shortname' => 'secret', 'name' => 'Internal',
            'type' => 'text', 'configdata' => ['visibility' => 0]]);
        $generator->add_instance_data(\core_customfield\field_controller::create(
            (int) \core_customfield\field::get_record(['shortname' => 'level'])->get('id')
        ), (int) $this->course->id, 'Advanced');
        $generator->add_instance_data(
            \core_customfield\field_controller::create(
                (int) \core_customfield\field::get_record(['shortname' => 'secret'])->get('id')
            ),
            (int) $this->course->id,
            'SECRET-VALUE'
        );
        $args = ['course_id' => (int) $this->course->id];
        $data = $this->data($this->manager, 'get_course_custom_fields', $args);
        $this->assertSame(['level'], array_column($data['fields'], 'short_name'));
        $this->assertSame('Advanced', $data['fields'][0]['value']);
        $this->assert_denials('get_course_custom_fields', $args);
    }

    /**
     * Cohorts by context, and their members.
     */
    public function test_cohorts(): void {
        $site = $this->getDataGenerator()->create_cohort(['name' => 'Everyone']);
        $catb = $this->getDataGenerator()->create_cohort(['name' => 'Chemists',
            'contextid' => \context_coursecat::instance($this->catb->id)->id]);
        cohort_add_member($site->id, $this->student->id);
        cohort_add_member($catb->id, $this->teacher->id);
        $data = $this->data($this->manager, 'list_cohorts', []);
        $this->assertSame(['Chemists', 'Everyone'], array_column($data['cohorts'], 'name'));
        // The manager of category A sees neither the site cohort nor the one of category B.
        $data = $this->data($this->catmanager, 'list_cohorts', []);
        $this->assertSame([], $data['cohorts']);
        $data = $this->data($this->manager, 'list_cohort_members', ['cohort_id' => (int) $site->id]);
        $this->assertSame([(int) $this->student->id], array_column($data['members'], 'user_id'));
        $this->assertSame('permission_denied', $this->code(
            $this->catmanager,
            'list_cohort_members',
            ['cohort_id' => (int) $catb->id]
        ));
        $this->assertSame('not_found', $this->code($this->manager, 'list_cohort_members', ['cohort_id' => 999999]));
        $this->assert_denials('list_cohorts', []);
        $this->assert_denials('list_cohort_members', ['cohort_id' => (int) $site->id]);
    }

    /**
     * The user overview never gives the ID number, the IP address nor the authentication method.
     */
    public function test_user_overview(): void {
        $data = $this->data($this->manager, 'get_user_overview', ['user_id' => (int) $this->student->id]);
        $this->assertSame((int) $this->student->id, $data['user_id']);
        $this->assertSame(['Biology'], array_column($data['courses'], 'full_name'));
        $this->assertArrayNotHasKey('auth', $data);
        $this->assertSame('not_found', $this->code($this->manager, 'get_user_overview', ['user_id' => 999999]));
        $this->assertSame('permission_denied', $this->code(
            $this->catmanager,
            'get_user_overview',
            ['user_id' => (int) $this->student->id]
        ));
        $this->assert_denials('get_user_overview', ['user_id' => (int) $this->student->id]);
    }

    /**
     * Site badges and competency frameworks.
     */
    public function test_site_badges_and_frameworks(): void {
        global $CFG, $DB;
        $CFG->enablebadges = 1;
        $badgeid = $DB->insert_record('badge', (object) ['name' => 'Pioneer', 'description' => 'First',
            'timecreated' => time(), 'timemodified' => time(), 'usercreated' => 2, 'usermodified' => 2,
            'issuername' => 'School', 'type' => 1, 'courseid' => null, 'messagesubject' => 's', 'message' => 'm',
            'attachment' => 1, 'notification' => 0, 'status' => 1, 'version' => '', 'language' => 'en']);
        $DB->insert_record('badge_issued', (object) ['badgeid' => $badgeid, 'userid' => $this->student->id,
            'uniquehash' => sha1('p'), 'dateissued' => time(), 'visible' => 1]);
        $data = $this->data($this->manager, 'list_site_badges', []);
        $this->assertSame(1, $data['badges'][0]['holders']);
        $data = $this->data($this->manager, 'list_site_badges', ['badge_id' => $badgeid]);
        $this->assertSame([(int) $this->student->id], array_column($data['holders'], 'user_id'));
        $this->assertSame('not_found', $this->code($this->manager, 'list_site_badges', ['badge_id' => 999999]));
        $this->assert_denials('list_site_badges', []);

        set_config('enabled', 1, 'core_competency');
        $this->setAdminUser();
        $lpg = $this->getDataGenerator()->get_plugin_generator('core_competency');
        $framework = $lpg->create_framework(['shortname' => 'Science']);
        $lpg->create_competency(['competencyframeworkid' => $framework->get('id')]);
        $this->setUser(null);
        $data = $this->data($this->manager, 'list_competency_frameworks', []);
        $this->assertSame('Science', $data['frameworks'][0]['short_name']);
        $this->assertSame(1, $data['frameworks'][0]['competencies']);
        // Core grants moodle/competency:competencyview to every authenticated user: the manager profile is the limit.
        $this->assertNotSame('', $this->code($this->teacher, 'list_competency_frameworks', [], 'teacher'));
        $this->assert_denials('list_competency_frameworks', []);
    }
}
