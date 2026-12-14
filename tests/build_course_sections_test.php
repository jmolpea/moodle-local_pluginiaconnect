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

use local_pluginiaconnect\local\build\availability;
use local_pluginiaconnect\local\build\course_service;
use local_pluginiaconnect\local\build\dates;
use local_pluginiaconnect\local\build\html;
use local_pluginiaconnect\local\build\limits;
use local_pluginiaconnect\local\build\provenance;
use local_pluginiaconnect\local\build\section_service;
use local_pluginiaconnect\local\mcp\call_pipeline;
use local_pluginiaconnect\local\mcp\tool_registry;
use local_pluginiaconnect\local\policy\profile;
use local_pluginiaconnect\local\policy\scope;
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

#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\build\html::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\build\dates::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\build\availability::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\build\course_service::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\build\section_service::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\build\update_course_settings::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\build\create_section::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\build\update_section::class)]
/**
 * Amendment 4, stage 3 (a): course and sections of the course-building connection (html, dates, availability,
 * course_service, section_service and the tools update_course_settings, create_section and update_section).
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_pluginiaconnect\local\build\html
 * @covers     \local_pluginiaconnect\local\build\dates
 * @covers     \local_pluginiaconnect\local\build\availability
 * @covers     \local_pluginiaconnect\local\build\course_service
 * @covers     \local_pluginiaconnect\local\build\section_service
 * @covers     \local_pluginiaconnect\local\tool\build\update_course_settings
 * @covers     \local_pluginiaconnect\local\tool\build\create_section
 * @covers     \local_pluginiaconnect\local\tool\build\update_section
 */
final class build_course_sections_test extends \advanced_testcase {
    /** @var string[] The tools of this part. */
    private const TOOLS = ['update_course_settings', 'create_section', 'update_section'];

    /** @var \stdClass Course, with completion tracking, hidden. */
    private \stdClass $course;
    /** @var \stdClass Editing teacher of the course. */
    private \stdClass $teacher;

    /**
     * A hidden course with completion tracking, four sections and an editing teacher.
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
     * Fails unless the callable throws a tool_exception with the code and, optionally, the start of the message.
     *
     * @param string $code Expected code.
     * @param callable $call Code to run.
     * @param string|null $prefix Expected start of the message.
     * @return void
     */
    private function assert_tool_error(string $code, callable $call, ?string $prefix = null): void {
        try {
            $call();
            $this->fail("Expected a tool_exception '{$code}'.");
        } catch (tool_exception $e) {
            $this->assertSame($code, $e->error_code(), $e->getMessage());
            if ($prefix !== null) {
                $this->assertStringStartsWith($prefix, $e->getMessage());
            }
        }
    }

    /**
     * Runs a tool of this part through the pipeline of the course-building connection. The first call opens a
     * connection for the user, with the tools switched on; pass the grant it returns to the confirmed call.
     *
     * @param \stdClass $user User.
     * @param string $tool Tool.
     * @param array $args Arguments.
     * @param \local_pluginiaconnect\local\oauth\grant_context|null $grant Connection of an earlier call.
     * @return array [pipeline_result, grant_context]
     */
    private function run_tool(\stdClass $user, string $tool, array $args, $grant = null): array {
        if ($grant === null) {
            // The course of the test is hidden: hidden courses are only in scope when the site includes them.
            $settings = ['gatewayenabled' => 1, 'includehiddencourses' => 1];
            foreach (self::TOOLS as $name) {
                $settings["tool_{$name}_teacher"] = 1;
            }
            \local_pluginiaconnect_mcp_fixture::enable($settings);
            [, $grant] = \local_pluginiaconnect_mcp_fixture::grant(
                (int) $user->id,
                'teacher',
                scope::max_for_profile('teacher'),
                ['resource' => urls::resource_for(urls::ENDPOINT_BUILD)]
            );
        }
        $this->setUser(null);
        $loaded = user_session::load($grant);
        $this->assertNotNull($loaded);
        $result = call_pipeline::run($grant, $loaded, $tool, $args, \core\uuid::generate(), '192.0.2.7');
        \local_pluginiaconnect_output_schema_check::assert_valid($tool, $result->envelope);
        return [$result, $grant];
    }

    /**
     * The three tools belong to the course-building connection, with teacher profile, build.write and confirmation.
     */
    public function test_tools_are_of_the_build_connection(): void {
        foreach (self::TOOLS as $tool) {
            $class = tool_registry::base()[$tool] ?? null;
            $this->assertNotNull($class, $tool);
            $this->assertSame(urls::ENDPOINT_BUILD, tool_registry::endpoint_of($class), $tool);
            $requirement = $class::requirement();
            $this->assertSame(profile::TEACHER, $requirement->profile, $tool);
            $this->assertSame('build.write', $requirement->scope, $tool);
            $this->assertTrue($requirement->write, $tool);
            $this->assertSame(tool_requirement::APPROVAL_CONFIRM, $requirement->approval, $tool);
            $properties = $class::definition()->properties;
            $this->assertArrayHasKey('confirm_token', $properties, $tool);
            // No address format and no top-level name with url, html or file in the input of a build tool.
            $this->assertStringNotContainsString('"uri"', json_encode($properties), $tool);
            foreach (array_keys($properties) as $name) {
                $this->assertDoesNotMatchRegularExpression('/url|html|file/', $name, "{$tool}.{$name}");
            }
        }
    }

    /**
     * HTML is cleaned, limited and may only show https images.
     */
    public function test_html_clean(): void {
        $this->assertSame('', html::clean('', 'summary'));
        $this->assertSame('', html::clean("  \n", 'summary'));
        $clean = html::clean('<p onclick="x()">Hi<script>alert(1)</script></p>', 'summary');
        $this->assertStringContainsString('Hi', $clean);
        $this->assertStringNotContainsString('script', $clean);
        $this->assertStringNotContainsString('onclick', $clean);
        $image = html::clean('<p><img src="https://images.example.org/cell.png" alt="Cell"></p>', 'summary');
        $this->assertStringContainsString('https://images.example.org/cell.png', $image);
        $this->assert_tool_error(
            'validation_error',
            fn() => html::clean('<p><img src="http://images.example.org/cell.png" alt=""></p>', 'sections[0].summary'),
            'sections[0].summary: '
        );
        $this->assert_tool_error(
            'validation_error',
            fn() => html::clean('<img src="/pluginfile.php/1/x.png" alt="">', 'intro')
        );
        $this->assert_tool_error(
            'validation_error',
            fn() => html::clean(str_repeat('a', limits::MAX_HTML_CHARS + 1), 'course.summary'),
            'course.summary: '
        );
        $editor = html::editor('<p>Text</p>', 'intro');
        $this->assertSame(['text' => '<p>Text</p>', 'format' => FORMAT_HTML, 'itemid' => 0], $editor);
    }

    /**
     * Dates are strict ISO 8601 with a time zone; empty means not set.
     */
    public function test_dates_parse(): void {
        $this->assertSame(0, dates::parse(null, 'x'));
        $this->assertSame(0, dates::parse('', 'x'));
        $this->assertSame(1799535600, dates::parse('2027-01-10T00:00:00+01:00', 'x'));
        $this->assertSame(1799539200, dates::parse('2027-01-10T00:00:00Z', 'x'));
        foreach (['2027-01-10', '2027-02-30T00:00:00Z', '2027-01-10T00:00:00', 'tomorrow', '1990-01-01T00:00:00Z'] as $bad) {
            $this->assert_tool_error(
                'validation_error',
                fn() => dates::parse($bad, 'sections[1].availability.from'),
                'sections[1].availability.from: '
            );
        }
        $this->assertSame('2027-01-09T23:00:00Z', dates::iso(1799535600));
        $this->assertNull(dates::iso(0));
    }

    /**
     * The simple form becomes a valid core_availability tree, and comes back from it.
     */
    public function test_availability_round_trip(): void {
        $generator = $this->getDataGenerator();
        $page = $generator->create_module('page', ['course' => $this->course->id, 'completion' => COMPLETION_TRACKING_MANUAL]);
        $assign = $generator->create_module('assign', ['course' => $this->course->id, 'grade' => 100]);
        $groupa = $generator->create_group(['courseid' => $this->course->id]);
        $groupb = $generator->create_group(['courseid' => $this->course->id]);
        $simple = [
            'from' => '2027-01-10T00:00:00+01:00',
            'until' => '2027-06-30T23:59:00+02:00',
            'after_completion_of' => ['p1'],
            'min_grade_in' => ['activity' => (int) $assign->cmid, 'min' => 50],
            'group_ids' => [(int) $groupa->id, (int) $groupb->id],
        ];
        availability::validate($simple, $this->course, ['p1'], 'sections[0].availability');
        $json = availability::to_json($simple, $this->course, ['p1' => (int) $page->cmid], 'sections[0].availability');
        $tree = json_decode($json);
        $this->assertSame('&', $tree->op);
        $this->assertSame([true, true, true, true, true], $tree->showc);
        $this->assertSame(['type' => 'date', 'd' => '>=', 't' => 1799535600], (array) $tree->c[0]);
        $this->assertSame('<', $tree->c[1]->d);
        $this->assertEquals((object) ['type' => 'completion', 'cm' => (int) $page->cmid, 'e' => COMPLETION_COMPLETE], $tree->c[2]);
        $this->assertSame('grade', $tree->c[3]->type);
        $this->assertEquals(50, $tree->c[3]->min);
        $this->assertSame('|', $tree->c[4]->op);
        $this->assertCount(2, $tree->c[4]->c);
        // The core accepts it as stored.
        $this->assertInstanceOf(\core_availability\tree::class, new \core_availability\tree(json_decode($json)));

        $back = availability::from_json($json);
        $this->assertSame(dates::parse($simple['from'], ''), dates::parse($back['from'], ''));
        $this->assertSame(dates::parse($simple['until'], ''), dates::parse($back['until'], ''));
        $this->assertSame([(int) $page->cmid], $back['after_completion_of']);
        $this->assertSame((int) $assign->cmid, $back['min_grade_in']['activity']);
        $this->assertEquals(50, $back['min_grade_in']['min']);
        $this->assertSame([(int) $groupa->id, (int) $groupb->id], $back['group_ids']);
        $this->assertArrayNotHasKey('other', $back);

        // One group is a plain condition; nothing is null.
        $one = json_decode(availability::to_json(['group_ids' => [(int) $groupa->id]], $this->course, [], ''));
        $this->assertSame('group', $one->c[0]->type);
        $this->assertNull(availability::to_json([], $this->course, [], ''));
        $this->assertSame([], availability::from_json(null));
        // What the simple form cannot say is flagged.
        $this->assertSame(['other' => true], availability::from_json('{"op":"|","show":true,"c":[]}'));
        $hidden = availability::from_json('{"op":"&","showc":[false],"c":[{"type":"date","d":">=","t":1799535600}]}');
        $this->assertTrue($hidden['other']);

        $lines = availability::describe($simple);
        $this->assertCount(5, $lines);
        $this->assertStringContainsString("'p1'", $lines[2]);
        $this->assertStringContainsString('50%', $lines[3]);
    }

    /**
     * Each wrong condition fails with the path of the field.
     */
    public function test_availability_errors(): void {
        $generator = $this->getDataGenerator();
        $other = $generator->create_course(['enablecompletion' => 1]);
        $page = $generator->create_module('page', ['course' => $this->course->id]);
        $tracked = $generator->create_module('page', ['course' => $this->course->id, 'completion' => COMPLETION_TRACKING_MANUAL]);
        $foreign = $generator->create_module('page', ['course' => $other->id, 'completion' => COMPLETION_TRACKING_MANUAL]);
        $foreigngroup = $generator->create_group(['courseid' => $other->id]);
        $path = 'sections[2].availability';
        $cases = [
            [['after_completion_of' => ['nope']], "{$path}.after_completion_of[0]: "],
            [['after_completion_of' => [(int) $foreign->cmid]], "{$path}.after_completion_of[0]: "],
            [['after_completion_of' => [(int) $page->cmid]], "{$path}.after_completion_of[0]: "],
            [['min_grade_in' => ['activity' => (int) $page->cmid, 'min' => 50]], "{$path}.min_grade_in.activity: "],
            [['min_grade_in' => ['activity' => (int) $tracked->cmid, 'min' => 150]], "{$path}.min_grade_in.min: "],
            [['group_ids' => [(int) $foreigngroup->id]], "{$path}.group_ids[0]: "],
            [['from' => '2027-02-01T00:00:00Z', 'until' => '2027-01-01T00:00:00Z'], "{$path}.until: "],
            [['other' => true], "{$path}: "],
        ];
        foreach ($cases as [$simple, $prefix]) {
            $this->assert_tool_error(
                'validation_error',
                fn() => availability::validate($simple, $this->course, [], $path),
                $prefix
            );
        }
        // A completion condition needs completion tracking in the course.
        $nocompletion = clone $this->course;
        $nocompletion->enablecompletion = 0;
        $this->assert_tool_error(
            'validation_error',
            fn() => availability::validate(['after_completion_of' => [(int) $tracked->cmid]], $nocompletion, [], $path),
            "{$path}.after_completion_of: "
        );
        // A known ref passes validation, but must exist when translated.
        availability::validate(['after_completion_of' => ['a1']], $this->course, ['a1'], $path);
        $this->assert_tool_error(
            'validation_error',
            fn() => availability::to_json(['after_completion_of' => ['a1']], $this->course, ['a1' => 999999], $path)
        );
        // Restrictions off on the site.
        set_config('enableavailability', 0);
        $this->assert_tool_error(
            'validation_error',
            fn() => availability::validate(['from' => '2027-01-01T00:00:00Z'], $this->course, [], $path),
            "{$path}: "
        );
    }

    /**
     * A new course is created hidden; its short name must be free.
     */
    public function test_course_service_create(): void {
        $this->setAdminUser();
        $category = $this->getDataGenerator()->create_category();
        $new = ['category_id' => (int) $category->id, 'full_name' => 'Cell biology', 'short_name' => 'CB-2027'];
        course_service::validate_new_course($new, 'new_course');
        $course = course_service::create($new);
        $this->assertSame('Cell biology', $course->fullname);
        $this->assertEquals(0, $course->visible);
        $this->assertEquals($category->id, $course->category);
        $this->assert_tool_error('conflict', fn() => course_service::validate_new_course($new, 'new_course'));
        $this->assert_tool_error(
            'validation_error',
            fn() => course_service::validate_new_course(['full_name' => "\u{200B}"] + $new, 'new_course'),
            'new_course.full_name: '
        );
        $this->assert_tool_error(
            'not_found',
            fn() => course_service::validate_new_course(['category_id' => 999999] + $new, 'new_course')
        );
        // A teacher cannot create courses.
        $this->setUser($this->teacher);
        $this->expectException(\required_capability_exception::class);
        course_service::validate_new_course(['short_name' => 'Other'] + $new, 'new_course');
    }

    /**
     * Settings are validated, described with the visibility warning, and applied with update_course().
     */
    public function test_course_service_update_settings(): void {
        global $DB;
        $this->setUser($this->teacher);
        $settings = [
            'summary' => '<p>Welcome<script>x()</script></p>',
            'format' => 'weeks',
            'start_date' => '2027-01-10T00:00:00+01:00',
            'end_date' => '2027-06-30T00:00:00+02:00',
            'enable_completion' => true,
            'show_grades' => false,
            'show_activity_reports' => true,
            'forced_language' => 'en',
            'visible' => true,
        ];
        course_service::validate_settings($settings, $this->course, '');
        $lines = course_service::describe_settings($settings, $this->course);
        $this->assertStringContainsString('WARNING', implode(' ', $lines));
        $this->assertStringContainsString('weekly sections', implode(' ', $lines));
        $course = $this->course;
        course_service::update_settings($course, $settings);
        $stored = $DB->get_record('course', ['id' => $this->course->id]);
        $this->assertStringContainsString('Welcome', $stored->summary);
        $this->assertStringNotContainsString('script', $stored->summary);
        $this->assertSame('weeks', $stored->format);
        $this->assertEquals(1799535600, $stored->startdate);
        $this->assertEquals(dates::parse($settings['end_date'], ''), $stored->enddate);
        $this->assertEquals(1, $stored->enablecompletion);
        $this->assertEquals(0, $stored->showgrades);
        $this->assertEquals(1, $stored->showreports);
        $this->assertSame('en', $stored->lang);
        $this->assertEquals(1, $stored->visible);
        // The object passed is refreshed.
        $this->assertSame('weeks', $course->format);
        // No warning when the course already is visible.
        $lines = course_service::describe_settings(['visible' => true], $stored);
        $this->assertStringNotContainsString('WARNING', implode(' ', $lines));
        // The end date can be removed.
        course_service::update_settings($course, ['end_date' => '']);
        $this->assertEquals(0, $DB->get_field('course', 'enddate', ['id' => $this->course->id]));
    }

    /**
     * Wrong settings fail with the path; capabilities are checked.
     */
    public function test_course_service_validation_and_capabilities(): void {
        global $DB;
        $this->setUser($this->teacher);
        $cases = [
            [['format' => 'singleactivity'], 'course.format: '],
            [['start_date' => '2027-02-01T00:00:00Z', 'end_date' => '2027-01-01T00:00:00Z'], 'course.end_date: '],
            [['forced_language' => 'xx'], 'course.forced_language: '],
            [['summary' => '<img src="http://example.org/a.png" alt="">'], 'course.summary: '],
            [['title' => 'X'], 'course: '],
        ];
        foreach ($cases as [$settings, $prefix]) {
            $this->assert_tool_error(
                'validation_error',
                fn() => course_service::validate_settings($settings, $this->course, 'course'),
                $prefix
            );
        }
        // Without moodle/course:visibility the course cannot be shown, but other settings still change.
        $role = $DB->get_field('role', 'id', ['shortname' => 'editingteacher']);
        $context = \context_course::instance($this->course->id);
        assign_capability('moodle/course:visibility', CAP_PROHIBIT, $role, $context->id, true);
        course_service::validate_settings(['show_grades' => false, 'visible' => false], $this->course, 'course');
        $this->expectException(\required_capability_exception::class);
        course_service::validate_settings(['visible' => true], $this->course, 'course');
    }

    /**
     * Sections are created (recorded as built), filled, changed and moved; the general section has its rules.
     */
    public function test_section_service(): void {
        global $DB;
        $this->setUser($this->teacher);
        $courseid = (int) $this->course->id;
        $count = $DB->count_records_select('course_sections', 'course = ? AND section > 0', [$courseid]);
        $modinfo = get_fast_modinfo($courseid);
        $this->assertTrue(section_service::is_blank($modinfo->get_section_info(1)));

        // Fill a blank section: not recorded as built.
        $fields = ['name' => 'Introduction', 'summary' => '<p>Start here</p>'];
        $filled = section_service::fill($this->course, $modinfo->get_section_info(1), $fields, []);
        $this->assertSame('Introduction', $filled->name);
        $this->assertFalse(section_service::is_blank($filled));
        $this->assertFalse(provenance::is_built(provenance::SECTION, (int) $filled->id));

        // Create at the end, hidden, with a restriction.
        $section = ['name' => 'Module 1', 'summary' => '<p>Devices</p>', 'visible' => false,
            'availability' => ['from' => '2027-01-10T00:00:00+01:00']];
        section_service::validate($section, $this->course, [], 'sections[0]');
        $lines = section_service::describe($section);
        $this->assertContains("Name: 'Module 1'.", $lines);
        $created = section_service::create($this->course, $section, [], (int) $this->teacher->id, 42, 'create_section');
        $this->assertSame($count + 1, (int) $created->section);
        $this->assertSame('Module 1', $created->name);
        $this->assertEquals(0, $created->visible);
        $this->assertNotEmpty($created->availability);
        $record = $DB->get_record(provenance::TABLE, ['objecttype' => provenance::SECTION, 'objectid' => $created->id]);
        $this->assertEquals(42, $record->actionid);
        $this->assertEquals($this->teacher->id, $record->userid);

        // Create at position 1: the others move down.
        $fields = ['name' => 'Welcome', 'position' => 1];
        $first = section_service::create($this->course, $fields, [], (int) $this->teacher->id, null, 'create_section');
        $this->assertSame(1, (int) $first->section);
        $this->assertSame(2, (int) get_fast_modinfo($courseid)->get_section_info_by_id($filled->id)->section);

        // Update: rename to the default, show, remove the restriction and move to position 2.
        $info = get_fast_modinfo($courseid)->get_section_info_by_id($created->id);
        $changes = ['name' => '', 'visible' => true, 'availability' => null, 'position' => 2];
        section_service::validate_update($this->course, $info, $changes, [], '');
        $updated = section_service::update($this->course, $info, $changes, []);
        $this->assertNull($updated->name);
        $this->assertEquals(1, $updated->visible);
        $this->assertEmpty($updated->availability);
        $this->assertSame(2, (int) $updated->section);
        $this->assertSame(3, (int) get_fast_modinfo($courseid)->get_section_info_by_id($filled->id)->section);

        // Out of range positions.
        $last = $count + 2;
        $this->assert_tool_error(
            'validation_error',
            fn() => section_service::validate(['position' => $last + 2], $this->course, [], 'sections[3]'),
            'sections[3].position: '
        );
        $this->assert_tool_error(
            'validation_error',
            fn() => section_service::validate_update($this->course, $updated, ['position' => $last + 1], [], '')
        );

        // The general section: renamed and summarised, never hidden, restricted nor moved.
        $general = get_fast_modinfo($courseid)->get_section_info(0);
        $renamed = section_service::update($this->course, $general, ['name' => 'Course guide', 'summary' => '<p>Hi</p>'], []);
        $this->assertSame('Course guide', $renamed->name);
        foreach (['visible' => false, 'availability' => ['from' => '2027-01-10T00:00:00Z'], 'position' => 1] as $key => $value) {
            $this->assert_tool_error(
                'validation_error',
                fn() => section_service::validate_update($this->course, $renamed, [$key => $value], [], ''),
                "{$key}: "
            );
        }
        $this->assert_tool_error('validation_error', fn() => section_service::validate_update($this->course, $renamed, [], [], ''));

        // Hiding needs moodle/course:sectionvisibility; moving needs moodle/course:movesections.
        $role = $DB->get_field('role', 'id', ['shortname' => 'editingteacher']);
        $context = \context_course::instance($courseid);
        assign_capability('moodle/course:movesections', CAP_PROHIBIT, $role, $context->id, true);
        $info = get_fast_modinfo($courseid)->get_section_info_by_id($created->id);
        $this->expectException(\required_capability_exception::class);
        section_service::validate_update($this->course, $info, ['position' => 1], [], '');
    }


    /**
     * Calls a tool twice on one connection: without and with the confirmation token of the first call.
     *
     * @param string $tool Tool.
     * @param array $args Arguments.
     * @param callable $state Returns what the change would alter.
     * @return array [summary of the first call, data of the confirmed call]
     */
    private function confirm(string $tool, array $args, callable $state): array {
        $before = $state();
        [$first, $grant] = $this->run_tool($this->teacher, $tool, $args);
        $this->assertFalse($first->iserror, json_encode($first->envelope['error'] ?? null));
        $this->assertSame('confirmation_required', $first->envelope['status'], $tool);
        $this->assertSame($before, $state(), "{$tool} changed something before the confirmation");
        $token = $first->envelope['data']['confirm_token'];
        [$second] = $this->run_tool($this->teacher, $tool, $args + ['confirm_token' => $token], $grant);
        $this->assertSame('ok', $second->envelope['status'], json_encode($second->envelope));
        return [$first->envelope['data']['summary'], $second->envelope['data']];
    }

    /**
     * The three tools through the pipeline: nothing changes before the confirmation.
     */
    public function test_tools_through_the_pipeline(): void {
        global $DB;
        $courseid = (int) $this->course->id;

        // Update the settings.
        $args = ['course_id' => $courseid, 'summary' => '<p>About cells</p>', 'visible' => true];
        $state = fn() => $DB->get_field('course', 'visible', ['id' => $courseid]);
        [$summary, $data] = $this->confirm('update_course_settings', $args, $state);
        $this->assertStringContainsString("Change the settings of the course 'Biology'", $summary);
        $this->assertStringContainsString('WARNING', $summary);
        $this->assertTrue($data['visible']);
        $this->assertEquals(1, $state());

        // Create a section.
        $args = ['course_id' => $courseid, 'name' => 'Module 2', 'summary' => '<p>Cells</p>'];
        $state = fn() => $DB->count_records('course_sections', ['course' => $courseid]);
        $before = $state();
        [$summary, $data] = $this->confirm('create_section', $args, $state);
        $this->assertStringContainsString("Name: 'Module 2'.", $summary);
        $this->assertSame($before + 1, $state());
        $this->assertSame('Module 2', $data['section_name']);
        $this->assertStringContainsString('/course/section.php', $data['url']);
        $record = $DB->get_record(provenance::TABLE, ['objecttype' => provenance::SECTION, 'objectid' => $data['section_id']]);
        $this->assertNotFalse($record);
        $this->assertSame('create_section', $record->toolname);

        // Update it.
        $sectionid = (int) $data['section_id'];
        $args = ['course_id' => $courseid, 'section_id' => $sectionid, 'name' => 'Module 2. Cells'];
        $state = fn() => $DB->get_field('course_sections', 'name', ['id' => $sectionid]);
        $this->confirm('update_section', $args, $state);
        $this->assertSame('Module 2. Cells', $state());

        // The general section cannot be hidden.
        $general = (int) $DB->get_field('course_sections', 'id', ['course' => $courseid, 'section' => 0]);
        $args = ['course_id' => $courseid, 'section_id' => $general, 'visible' => false];
        [$hide] = $this->run_tool($this->teacher, 'update_section', $args);
        $this->assertTrue($hide->iserror);
        $this->assertSame('validation_error', $hide->error_code());

        // A section of another course is not found.
        $other = $this->getDataGenerator()->create_course();
        $foreign = (int) $DB->get_field('course_sections', 'id', ['course' => $other->id, 'section' => 0]);
        $args = ['course_id' => $courseid, 'section_id' => $foreign, 'name' => 'X'];
        [$missing] = $this->run_tool($this->teacher, 'update_section', $args);
        $this->assertSame('not_found', $missing->error_code());
    }
}
