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

use local_pluginiaconnect\local\build\course_service;
use local_pluginiaconnect\local\build\limits;
use local_pluginiaconnect\local\build\plan_service;
use local_pluginiaconnect\local\build\provenance;
use local_pluginiaconnect\local\guardrail\approval_service;
use local_pluginiaconnect\local\mcp\call_pipeline;
use local_pluginiaconnect\local\mcp\tool_registry;
use local_pluginiaconnect\local\policy\profile;
use local_pluginiaconnect\local\policy\scope;
use local_pluginiaconnect\local\tool\build\apply_course_plan;
use local_pluginiaconnect\local\tool\build\validate_course_plan;
use local_pluginiaconnect\local\tool\tool_exception;
use local_pluginiaconnect\local\tool\tool_requirement;
use local_pluginiaconnect\local\urls;
use local_pluginiaconnect\local\user_session;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/local/pluginiaconnect/tests/fixtures/mcp_fixture.php');
require_once($CFG->dirroot . '/local/pluginiaconnect/tests/fixtures/output_schema_check.php');
require_once($CFG->libdir . '/completionlib.php');
require_once($CFG->dirroot . '/course/lib.php');

#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\build\plan_service::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\build\course_service::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\build\validate_course_plan::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\build\apply_course_plan::class)]
/**
 * Amendment 4, stage 4: course plans (plan_service and the tools validate_course_plan and apply_course_plan), and the
 * defaults of the site applied to a new course.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_pluginiaconnect\local\build\plan_service
 * @covers     \local_pluginiaconnect\local\build\course_service
 * @covers     \local_pluginiaconnect\local\tool\build\validate_course_plan
 * @covers     \local_pluginiaconnect\local\tool\build\apply_course_plan
 */
final class build_plan_test extends \advanced_testcase {
    /** @var string[] The tools of this part. */
    private const TOOLS = ['validate_course_plan', 'apply_course_plan'];

    /** @var \stdClass Course, with completion tracking, hidden, four empty sections. */
    private \stdClass $course;
    /** @var \stdClass Editing teacher of the course. */
    private \stdClass $teacher;

    /**
     * A hidden course with completion tracking, four empty sections and an editing teacher.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        set_config('enableavailability', 1);
        set_config('enablecompletion', 1);
        $generator = $this->getDataGenerator();
        $this->course = $generator->create_course([
            'fullname' => 'Biology', 'enablecompletion' => 1, 'numsections' => 4, 'visible' => 0, 'format' => 'topics',
        ]);
        $this->teacher = $generator->create_and_enrol($this->course, 'editingteacher');
    }

    /**
     * A page of the plan.
     *
     * @param string $ref Ref.
     * @param array $extra Other members.
     * @return array
     */
    private static function page(string $ref, array $extra = []): array {
        return $extra + ['ref' => $ref, 'type' => 'page', 'name' => 'Page ' . $ref,
            'settings' => ['content' => '<p>Content of ' . $ref . '</p>']];
    }

    /**
     * A valid plan for the course of the test: a forward restriction (a section and a page that wait for a page of a
     * later section), a quiz with two questions and a self enrolment method with a key.
     *
     * @return array
     */
    private function plan(): array {
        return [
            'course_id' => (int) $this->course->id,
            'course' => ['show_grades' => false],
            'general_section' => ['summary' => '<p>Welcome</p>', 'activities' => [self::page('intro')]],
            'sections' => [
                [
                    'ref' => 's1', 'name' => 'Unit 1',
                    'availability' => ['after_completion_of' => ['p2']],
                    'activities' => [
                        self::page('p1', ['completion' => ['mode' => 'manual'],
                            'availability' => ['after_completion_of' => ['p2']]]),
                    ],
                ],
                [
                    'ref' => 's2', 'name' => 'Unit 2',
                    'activities' => [
                        self::page('p2', ['completion' => ['mode' => 'manual']]),
                        [
                            'ref' => 'q1', 'type' => 'quiz', 'name' => 'Check',
                            'availability' => ['after_completion_of' => ['p1']],
                            'questions' => [
                                ['type' => 'truefalse', 'text' => '<p>Cells have a nucleus.</p>', 'correct' => false],
                                ['type' => 'truefalse', 'text' => '<p>Water is H2O.</p>', 'correct' => true],
                            ],
                        ],
                    ],
                ],
            ],
            'enrolment_methods' => [['type' => 'self', 'settings' => ['key' => 'Secret-123']]],
        ];
    }

    /**
     * Paths of the errors of a report.
     *
     * @param array $report Report of plan_service::validate().
     * @return string[]
     */
    private static function paths(array $report): array {
        return array_column($report['errors'], 'path');
    }

    /**
     * The schema of the plan is built from the services, and the two tools belong to the course-building connection.
     */
    public function test_schema_and_tools(): void {
        $schema = plan_service::schema();
        $this->assertSame(plan_service::MEMBERS, array_keys($schema['properties']));
        $this->assertSame(limits::MAX_SECTIONS, $schema['properties']['sections']['maxItems']);
        $section = $schema['properties']['sections']['items'];
        $this->assertSame(plan_service::SECTION_MEMBERS, array_keys($section['properties']));
        $this->assertArrayNotHasKey('position', $section['properties']);
        $this->assertSame(['summary', 'activities'], array_keys($schema['properties']['general_section']['properties']));
        $this->assertStringNotContainsString('"uri"', json_encode($schema));

        $this->assertSame('build', validate_course_plan::endpoint());
        $this->assertSame('build', apply_course_plan::endpoint());
        $read = validate_course_plan::requirement();
        $this->assertFalse($read->write);
        $this->assertSame('build.read', $read->scope);
        $this->assertSame(profile::TEACHER, $read->profile);
        $write = apply_course_plan::requirement();
        $this->assertTrue($write->write);
        $this->assertSame('build.write', $write->scope);
        $this->assertSame(tool_requirement::APPROVAL_APPROVAL, $write->approval);
        $this->assertArrayNotHasKey('confirm_token', apply_course_plan::definition()->properties);
        $this->assertStringContainsString('get_build_action_status', apply_course_plan::definition()->description);
        $classes = ['validate_course_plan' => validate_course_plan::class, 'apply_course_plan' => apply_course_plan::class];
        foreach ($classes as $name => $class) {
            $this->assertSame($name, $class::name());
            $registered = tool_registry::base()[$name] ?? null;
            if ($registered !== null) {
                $this->assertSame($class, $registered);
            }
        }
    }

    /**
     * A valid plan passes, with its counts; validating changes nothing.
     */
    public function test_validate_valid_plan(): void {
        global $DB;
        $this->setUser($this->teacher);
        $before = $DB->count_records('course_modules', ['course' => $this->course->id]);
        $report = plan_service::validate($this->plan(), profile::TEACHER);
        $this->assertTrue($report['valid'], json_encode($report['errors']));
        $this->assertTrue($report['complete']);
        $this->assertSame(['sections' => 2, 'activities' => 4, 'questions' => 2, 'enrolment_methods' => 1], $report['counts']);
        $this->assertSame($before, $DB->count_records('course_modules', ['course' => $this->course->id]));
        plan_service::check($this->plan(), profile::TEACHER);
    }

    /**
     * Every problem is collected with its path: refs used twice, a missing setting, a restriction on an activity that
     * does not track completion or has no grade, a ref that does not exist, an activity waiting for itself, the same
     * ID number twice and guest access twice.
     */
    public function test_validate_collects_every_problem(): void {
        $this->setUser($this->teacher);
        $plan = [
            'course_id' => (int) $this->course->id,
            'sections' => [
                [
                    'ref' => 'dup',
                    'activities' => [
                        self::page('dup'),
                        self::page('plain', ['id_number' => 'X1']),
                    ],
                ],
                [
                    'activities' => [
                        ['ref' => 'nosettings', 'type' => 'page', 'name' => 'No content'],
                        self::page('waits', [
                            'id_number' => 'X1',
                            'availability' => ['after_completion_of' => ['plain'], 'min_grade_in' => ['activity' => 'plain',
                                'min' => 50]],
                        ]),
                        self::page('ghostly', ['availability' => ['after_completion_of' => ['ghost']]]),
                        self::page('self', ['completion' => ['mode' => 'manual'],
                            'availability' => ['after_completion_of' => ['self']]]),
                    ],
                ],
            ],
            'enrolment_methods' => [['type' => 'guest'], ['type' => 'guest']],
        ];
        $report = plan_service::validate($plan, profile::TEACHER);
        $this->assertFalse($report['valid']);
        $paths = self::paths($report);
        $expectedpaths = [
            'sections[0].activities[0].ref',
            'sections[1].activities[0].settings',
            'sections[1].activities[1].id_number',
            'sections[1].activities[1].availability.after_completion_of[0]',
            'sections[1].activities[1].availability.min_grade_in.activity',
            'sections[1].activities[2].availability.after_completion_of[0]',
            'sections[1].activities[3].availability.after_completion_of[0]',
            'enrolment_methods[1].type',
        ];
        foreach ($expectedpaths as $expected) {
            $this->assertContains($expected, $paths, json_encode($report['errors']));
        }
        foreach ($report['errors'] as $error) {
            $this->assertContains($error['code'], tool_exception::CODES);
            $this->assertNotSame('', $error['message']);
        }
        // The tool apply_course_plan refuses it with the first problems.
        try {
            plan_service::check($plan, profile::TEACHER);
            $this->fail('The plan should be refused.');
        } catch (tool_exception $e) {
            $this->assertStringStartsWith($report['errors'][0]['path'] . ': ', $e->getMessage());
            $this->assertStringContainsString('validate_course_plan', $e->getMessage());
        }
    }

    /**
     * Exactly one course; limits; a new course needs the manager profile; access to the course is thrown, not listed.
     */
    public function test_validate_course_and_limits(): void {
        $this->setUser($this->teacher);
        $both = ['course_id' => (int) $this->course->id, 'new_course' => ['category_id' => 1, 'full_name' => 'A',
            'short_name' => 'A']];
        $report = plan_service::validate($both, profile::TEACHER);
        $this->assertSame([''], self::paths($report));
        $this->assertSame([''], self::paths(plan_service::validate([], profile::TEACHER)));

        $sections = array_fill(0, limits::MAX_SECTIONS + 1, ['name' => 'S']);
        $report = plan_service::validate(['course_id' => (int) $this->course->id, 'sections' => $sections], profile::TEACHER);
        $this->assertSame(['sections'], self::paths($report));

        $category = $this->getDataGenerator()->create_category();
        $new = ['new_course' => ['category_id' => (int) $category->id, 'full_name' => 'New', 'short_name' => 'NEW-1']];
        try {
            plan_service::validate($new, profile::TEACHER);
            $this->fail('A teacher connection cannot plan a new course.');
        } catch (tool_exception $e) {
            $this->assertSame('permission_denied', $e->error_code());
        }

        try {
            plan_service::validate(['course_id' => 999999], profile::TEACHER);
            $this->fail('A missing course is not found.');
        } catch (tool_exception $e) {
            $this->assertSame('not_found', $e->error_code());
        }
        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->setUser($student);
        $this->expectException(\required_capability_exception::class);
        plan_service::validate(['course_id' => (int) $this->course->id], profile::TEACHER);
    }

    /**
     * A plan on a course whose sections are all empty: they are filled in order (not recorded as built), activities
     * are created and recorded with the action, restrictions that point forward are set in the second pass, the quiz
     * gets its questions, the enrolment method is added and the settings applied.
     */
    public function test_apply_on_existing_course(): void {
        global $DB;
        $this->setUser($this->teacher);
        $result = plan_service::apply($this->plan(), (int) $this->teacher->id, 77, profile::TEACHER);
        $courseid = (int) $this->course->id;
        $this->assertSame($courseid, $result['course_id']);
        $this->assertFalse($result['course_created']);
        $this->assertFalse($result['course_visible']);
        $this->assertSame(['sections' => 2, 'activities' => 4, 'questions' => 2, 'enrolment_methods' => 1], $result['counts']);

        // The first two empty sections were filled.
        $this->assertSame([1, 2], array_column($result['sections'], 'section_number'));
        $this->assertSame([true, true], array_column($result['sections'], 'reused'));
        $modinfo = get_fast_modinfo($courseid);
        $this->assertSame('Unit 1', $modinfo->get_section_info(1)->name);
        $this->assertSame('Unit 2', $modinfo->get_section_info(2)->name);
        $this->assertStringContainsString('Welcome', $modinfo->get_section_info(0)->summary);

        $cmids = array_column($result['activities'], 'course_module_id', 'ref');
        $this->assertSame(['intro', 'p1', 'p2', 'q1'], array_keys($cmids));
        $this->assertSame([0, 1, 2, 2], array_column($result['activities'], 'section_number'));

        // Restrictions: forward ones in the second pass, backward ones at once.
        $p1 = json_decode((string) $DB->get_field('course_modules', 'availability', ['id' => $cmids['p1']]));
        $this->assertSame($cmids['p2'], (int) $p1->c[0]->cm);
        $q1 = json_decode((string) $DB->get_field('course_modules', 'availability', ['id' => $cmids['q1']]));
        $this->assertSame($cmids['p1'], (int) $q1->c[0]->cm);
        $where = ['course' => $courseid, 'section' => 1];
        $section1 = json_decode((string) $DB->get_field('course_sections', 'availability', $where));
        $this->assertSame($cmids['p2'], (int) $section1->c[0]->cm);

        // The quiz has its questions; the settings and the enrolment method were applied.
        $quiz = $modinfo->get_cm($cmids['q1']);
        $this->assertSame(2, $DB->count_records('quiz_slots', ['quizid' => $quiz->instance]));
        $this->assertEquals(0, $DB->get_field('course', 'showgrades', ['id' => $courseid]));
        $this->assertCount(1, $result['enrolment_methods']);
        $instance = $DB->get_record('enrol', ['id' => $result['enrolment_methods'][0]['method_id']], '*', MUST_EXIST);
        $this->assertSame('self', $instance->enrol);

        // Provenance: every activity and the method, with the action; reused sections existed before.
        $built = provenance::for_course($courseid);
        $this->assertSame([], $built[provenance::SECTION]);
        $this->assertEqualsCanonicalizing(array_values($cmids), array_keys($built[provenance::ACTIVITY]));
        foreach ($built[provenance::ACTIVITY] + $built[provenance::ENROL] as $record) {
            $this->assertSame(77, (int) $record->actionid);
            $this->assertSame(plan_service::TOOL, $record->toolname);
        }
        $this->assertArrayHasKey((int) $instance->id, $built[provenance::ENROL]);

        // A second plan adds its section at the end, recorded as built.
        $second = plan_service::apply([
            'course_id' => $courseid,
            'sections' => [['name' => 'Unit 3', 'activities' => [self::page('p3')]]],
        ], (int) $this->teacher->id, 78, profile::TEACHER);
        $this->assertSame(5, $second['sections'][0]['section_number']);
        $this->assertFalse($second['sections'][0]['reused']);
        $built = provenance::for_course($courseid);
        $this->assertArrayHasKey($second['sections'][0]['section_id'], $built[provenance::SECTION]);
        $this->assertSame(78, (int) $built[provenance::SECTION][$second['sections'][0]['section_id']]->actionid);
    }

    /**
     * A plan that is not valid changes nothing.
     */
    public function test_apply_refuses_an_invalid_plan(): void {
        global $DB;
        $this->setUser($this->teacher);
        $plan = $this->plan();
        $plan['sections'][1]['activities'][0]['settings'] = [];
        $before = $DB->count_records('course_modules', ['course' => $this->course->id]);
        try {
            plan_service::apply($plan, (int) $this->teacher->id, null, profile::TEACHER);
            $this->fail('The plan should be refused.');
        } catch (tool_exception $e) {
            $this->assertSame('validation_error', $e->error_code());
        }
        $this->assertSame($before, $DB->count_records('course_modules', ['course' => $this->course->id]));
        $this->assertSame('', (string) get_fast_modinfo($this->course->id)->get_section_info(1)->name);
    }

    /**
     * A new course: created hidden with the defaults of the site and without empty sections, its sections recorded as
     * built, made visible last. Guest access on a new course that gets it by default sets up that instance.
     */
    public function test_apply_new_course(): void {
        global $DB;
        \local_pluginiaconnect_mcp_fixture::enable();
        $this->setAdminUser();
        set_config('newsitems', 2, 'moodlecourse');
        set_config('showgrades', 0, 'moodlecourse');
        $category = $this->getDataGenerator()->create_category();
        $plan = [
            'new_course' => ['category_id' => (int) $category->id, 'full_name' => 'Ecology', 'short_name' => 'ECO-27'],
            'course' => ['format' => 'topics', 'enable_completion' => true, 'visible' => true],
            'sections' => [['ref' => 'w1', 'name' => 'Week 1', 'activities' => [self::page('a1')]]],
            'enrolment_methods' => [['type' => 'self']],
        ];
        $report = plan_service::validate($plan, profile::MANAGER);
        $this->assertTrue($report['valid'], json_encode($report['errors']));
        $summary = plan_service::describe($plan);
        $this->assertStringContainsString("Create a new course 'Ecology'", $summary);
        $this->assertStringContainsString('WARNING: the course will become visible', $summary);

        $result = plan_service::apply($plan, (int) get_admin()->id, 5, profile::MANAGER);
        $this->assertTrue($result['course_created']);
        $this->assertTrue($result['course_visible']);
        $course = $DB->get_record('course', ['id' => $result['course_id']], '*', MUST_EXIST);
        $this->assertSame('Ecology', $course->fullname);
        $this->assertEquals($category->id, $course->category);
        $this->assertEquals(1, $course->visible);
        $this->assertEquals(2, $course->newsitems);
        $this->assertEquals(0, $course->showgrades);
        $this->assertEquals(1, $course->enablecompletion);
        // Only the general section and the section of the plan.
        $this->assertSame(1, $DB->count_records_select('course_sections', 'course = ? AND section > 0', [$course->id]));
        $built = provenance::for_course((int) $course->id);
        $this->assertArrayHasKey($result['sections'][0]['section_id'], $built[provenance::SECTION]);
        $this->assertCount(1, $built[provenance::ACTIVITY]);

        // Guest access on a new course that gets it from the defaults of the site: that instance is set up, switched
        // on and recorded as built, instead of a second one.
        set_config('enrol_plugins_enabled', 'manual,guest,self,cohort');
        set_config('defaultenrol', 1, 'enrol_guest');
        $guest = ['new_course' => ['category_id' => (int) $category->id, 'full_name' => 'Botany', 'short_name' => 'BOT'],
            'enrolment_methods' => [['type' => 'guest', 'settings' => ['password' => 'Fern-27']]]];
        $report = plan_service::validate($guest, profile::MANAGER);
        $this->assertTrue($report['valid'], json_encode($report['errors']));
        $this->assertStringContainsString('from the defaults of the site', plan_service::describe($guest));
        $result = plan_service::apply($guest, (int) get_admin()->id, 6, profile::MANAGER);
        $instances = $DB->get_records('enrol', ['courseid' => $result['course_id'], 'enrol' => 'guest']);
        $this->assertCount(1, $instances);
        $instance = reset($instances);
        $this->assertSame((int) $instance->id, $result['enrolment_methods'][0]['method_id']);
        $this->assertEquals(ENROL_INSTANCE_ENABLED, $instance->status);
        $this->assertSame('Fern-27', $instance->password);
        $this->assertTrue(provenance::is_built(provenance::ENROL, (int) $instance->id));
    }

    /**
     * course_service::create() starts a course with the defaults of the site, always hidden.
     */
    public function test_new_course_takes_the_site_defaults(): void {
        global $DB;
        $this->setAdminUser();
        set_config('format', 'weeks', 'moodlecourse');
        set_config('numsections', 3, 'moodlecourse');
        set_config('newsitems', 1, 'moodlecourse');
        set_config('showreports', 1, 'moodlecourse');
        set_config('visible', 1, 'moodlecourse');
        $category = $this->getDataGenerator()->create_category();
        $course = course_service::create(['category_id' => (int) $category->id, 'full_name' => 'A', 'short_name' => 'A1']);
        $this->assertSame('weeks', $course->format);
        $this->assertEquals(0, $course->visible);
        $this->assertEquals(1, $course->newsitems);
        $this->assertEquals(1, $course->showreports);
        $this->assertGreaterThan(time(), (int) $course->startdate);
        $this->assertSame(3, $DB->count_records_select('course_sections', 'course = ? AND section > 0', [$course->id]));
        $empty = course_service::create(['category_id' => (int) $category->id, 'full_name' => 'B', 'short_name' => 'B1'], 0);
        $this->assertSame(0, $DB->count_records_select('course_sections', 'course = ? AND section > 0', [$empty->id]));
        // A format that cannot hold a plan is not taken.
        set_config('format', 'singleactivity', 'moodlecourse');
        $other = course_service::create(['category_id' => (int) $category->id, 'full_name' => 'C', 'short_name' => 'C1']);
        $this->assertContains($other->format, course_service::FORMATS);
    }

    /**
     * The summary: one entry per activity, the warnings of the server, never a key; above the threshold, one line per
     * activity.
     */
    public function test_describe(): void {
        global $DB;
        $DB->set_field('course', 'visible', 1, ['id' => $this->course->id]);
        $this->setUser($this->teacher);
        $plan = $this->plan();
        $plan['enrolment_methods'] = [['type' => 'self']];
        $summary = plan_service::describe($plan);
        $this->assertStringContainsString("Build in the course 'Biology'", $summary);
        $this->assertStringContainsString('fills the empty section 1', $summary);
        $this->assertStringContainsString('[q1]', $summary);
        $this->assertStringContainsString('The course is visible', $summary);
        $this->assertStringContainsString('anyone with an account on the site can enrol', $summary);
        $this->assertStringContainsString(
            'In one go, the plan creates 2 sections, 4 activities and 2 questions, and adds 1 enrolment method',
            $summary
        );
        $this->assertStringNotContainsString('<p>', $summary);
        $this->assertStringNotContainsString('Secret-123', plan_service::describe($this->plan()));

        $many = [];
        for ($i = 0; $i < plan_service::DETAILED_ACTIVITIES + 1; $i++) {
            $many[] = self::page("m{$i}");
        }
        $lines = plan_service::describe_lines(['course_id' => (int) $this->course->id,
            'sections' => [['name' => 'Big', 'activities' => $many]]]);
        $activitylines = array_filter($lines, static fn(string $line): bool => str_starts_with($line, '  - [m'));
        $this->assertCount(plan_service::DETAILED_ACTIVITIES + 1, $activitylines);
        $this->assertCount(0, array_filter($lines, static fn(string $line): bool => str_starts_with($line, '    ')));
    }

    /**
     * Through the pipeline: validate_course_plan lists the problems; apply_course_plan waits for the approval, then
     * builds the plan and records it with the action.
     */
    public function test_tools_through_the_pipeline(): void {
        global $DB;
        if (tool_registry::get('apply_course_plan') === null || tool_registry::get('validate_course_plan') === null) {
            $this->markTestSkipped('The tools are not in the registry yet.');
        }
        // The course of the test is hidden: hidden courses are only in scope when the site includes them.
        \local_pluginiaconnect_mcp_fixture::enable(['includehiddencourses' => 1]);
        foreach (self::TOOLS as $name) {
            set_config("tool_{$name}_teacher", 1, 'local_pluginiaconnect');
        }
        [, $grant] = \local_pluginiaconnect_mcp_fixture::grant(
            (int) $this->teacher->id,
            'teacher',
            scope::max_for_profile('teacher'),
            ['resource' => urls::resource_for(urls::ENDPOINT_BUILD)]
        );
        // Activities without settings: forum and quiz take defaults.
        $plan = [
            'course_id' => (int) $this->course->id,
            'sections' => [[
                'ref' => 'u1', 'name' => 'Unit 1',
                'activities' => [
                    ['ref' => 'f1', 'type' => 'forum', 'name' => 'Questions', 'completion' => ['mode' => 'manual']],
                    ['ref' => 'q1', 'type' => 'quiz', 'name' => 'Check', 'availability' => ['after_completion_of' => ['f1']]],
                ],
            ]],
        ];

        $wrong = ['course_id' => (int) $this->course->id, 'sections' => [['activities' => [['type' => 'quiz', 'name' => 'Q',
            'availability' => ['after_completion_of' => ['nowhere']]]]]]];
        $session = user_session::load($grant);
        $result = call_pipeline::run($grant, $session, 'validate_course_plan', $wrong, \core\uuid::generate(), '192.0.2.7');
        \local_pluginiaconnect_output_schema_check::assert_valid('validate_course_plan', $result->envelope);
        $this->assertFalse($result->iserror, json_encode($result->envelope['error'] ?? null));
        $this->assertFalse($result->envelope['data']['valid']);
        $first = $result->envelope['data']['errors'][0]['path'];
        $this->assertSame('sections[0].activities[0].availability.after_completion_of[0]', $first);

        // Problems of shape inside the parts of the plan do not stop the pipeline: every one comes back with its path.
        $result = call_pipeline::run($grant, user_session::load($grant), 'validate_course_plan', [
            'course_id' => (int) $this->course->id,
            'course' => ['visible' => 'yes'],
            'sections' => [
                ['name' => 5, 'activities' => [['type' => 'page', 'name' => 'P', 'settings' => ['content' => '<p>x</p>'],
                    'colour' => 'red']]],
                ['name' => 'Two', 'visible' => 'no'],
            ],
            'enrolment_methods' => [['type' => 'self', 'extra' => 1]],
        ], \core\uuid::generate(), '192.0.2.7');
        \local_pluginiaconnect_output_schema_check::assert_valid('validate_course_plan', $result->envelope);
        $this->assertFalse($result->iserror, json_encode($result->envelope['error'] ?? null));
        $this->assertFalse($result->envelope['data']['valid']);
        $errors = $result->envelope['data']['errors'];
        $paths = array_column($errors, 'path');
        $expectedpaths = ['course.visible', 'sections[0].name', 'sections[0].activities[0]', 'sections[1].visible',
            'enrolment_methods[0]'];
        foreach ($expectedpaths as $expected) {
            $this->assertContains($expected, $paths, json_encode($errors));
        }
        $pairs = array_map(null, $paths, array_column($errors, 'message'));
        $this->assertSame(count($pairs), count(array_unique($pairs, SORT_REGULAR)), json_encode($errors));

        $session = user_session::load($grant);
        $result = call_pipeline::run($grant, $session, 'validate_course_plan', $plan, \core\uuid::generate(), '192.0.2.7');
        $this->assertFalse($result->iserror, json_encode($result->envelope['error'] ?? null));
        $this->assertTrue($result->envelope['data']['valid'], json_encode($result->envelope['data']['errors']));
        $this->assertNotEmpty($result->envelope['data']['summary']);

        $before = $DB->count_records('course_modules', ['course' => $this->course->id]);
        $session = user_session::load($grant);
        $result = call_pipeline::run($grant, $session, 'apply_course_plan', $plan, \core\uuid::generate(), '192.0.2.7');
        \local_pluginiaconnect_output_schema_check::assert_valid('apply_course_plan', $result->envelope);
        $this->assertFalse($result->iserror, json_encode($result->envelope['error'] ?? null));
        $this->assertSame('approval_pending', $result->envelope['status']);
        $this->assertStringContainsString("Section 1 of the plan [u1]: 'Unit 1'", $result->envelope['data']['summary']);
        $this->assertSame($before, $DB->count_records('course_modules', ['course' => $this->course->id]));

        $this->setUser($this->teacher);
        $action = approval_service::load((int) $result->envelope['data']['action_id'], (int) $this->teacher->id);
        $summary = approval_service::current_summary($action, $this->teacher);
        $hash = hash('sha256', $summary);
        [$outcome] = approval_service::approve((int) $action->id, $this->teacher, $hash, \core\uuid::generate(), null);
        $this->assertSame('executed', $outcome);
        $this->assertSame($before + 2, $DB->count_records('course_modules', ['course' => $this->course->id]));
        $built = provenance::for_course((int) $this->course->id);
        $this->assertCount(2, $built[provenance::ACTIVITY]);
        foreach ($built[provenance::ACTIVITY] as $record) {
            $this->assertSame((int) $action->id, (int) $record->actionid);
        }
    }
}
