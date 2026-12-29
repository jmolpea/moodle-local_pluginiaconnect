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
use local_pluginiaconnect\local\policy\profile;
use local_pluginiaconnect\local\policy\scope;
use local_pluginiaconnect\local\policy\site_policy;
use local_pluginiaconnect\local\tool\build\check_course_dates;
use local_pluginiaconnect\local\urls;
use local_pluginiaconnect\local\user_session;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/local/pluginiaconnect/tests/fixtures/mcp_fixture.php');
require_once($CFG->dirroot . '/local/pluginiaconnect/tests/fixtures/output_schema_check.php');
require_once($CFG->libdir . '/completionlib.php');
require_once($CFG->dirroot . '/course/lib.php');

#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\build\check_course_dates::class)]
/**
 * 0.6.0, pilot: check_course_dates, the dates a copied course still carries from its previous run.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_pluginiaconnect\local\tool\build\check_course_dates
 */
final class build_check_dates_test extends \advanced_testcase {
    /** @var \stdClass Course copied from an earlier run: it starts in a month. */
    private \stdClass $course;
    /** @var \stdClass Editing teacher of the course. */
    private \stdClass $teacher;
    /** @var int Time the test started at. */
    private int $now;

    /** @var string[] The tools the answer may name to change a date. */
    private const FIX_TOOLS = ['update_course_settings', 'update_section', 'update_activity', 'update_enrolment_method'];

    /**
     * A hidden course that starts in thirty days, with an editing teacher.
     */
    protected function setUp(): void {
        global $DB;
        parent::setUp();
        $this->resetAfterTest();
        set_config('enableavailability', 1);
        set_config('enablecompletion', 1);
        $this->now = time();
        // The activities are created by an administrator (some write their dates to the calendar); every call of the
        // tool then runs as the user of its connection.
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $this->course = $generator->create_course([
            'fullname' => 'Chemistry, second run', 'enablecompletion' => 1, 'numsections' => 3, 'visible' => 0,
            'format' => 'topics', 'startdate' => $this->now + 30 * DAYSECS,
        ]);
        // The end date of the earlier run. The course form refuses an end before the start, so it is written
        // straight to the table: the tool reads whatever is stored.
        $DB->set_field('course', 'enddate', $this->now - 100 * DAYSECS, ['id' => $this->course->id]);
        $this->course->enddate = $this->now - 100 * DAYSECS;
        $this->teacher = $generator->create_and_enrol($this->course, 'editingteacher');
    }

    /**
     * Runs the tool through the pipeline of the course-building connection.
     *
     * @param \stdClass $user User.
     * @param array $args Arguments.
     * @param bool $switchedon Whether the administrator switched the tool on for teachers.
     * @param array $settings Settings of the plugin for this call; the tools that change dates are on for teachers
     *                        unless said otherwise here.
     * @param string[]|null $scopes Scopes of the connection; every scope of the teacher profile when null.
     * @return \local_pluginiaconnect\local\mcp\pipeline_result
     */
    private function run_tool(
        \stdClass $user,
        array $args,
        bool $switchedon = true,
        array $settings = [],
        ?array $scopes = null
    ) {
        // The course of the test is hidden: hidden courses are only in scope when the site includes them.
        $settings += ['gatewayenabled' => 1, 'includehiddencourses' => 1, 'readonlymode' => 0];
        foreach (self::FIX_TOOLS as $tool) {
            $settings += ["tool_{$tool}_teacher" => 1];
        }
        if ($switchedon) {
            $settings['tool_check_course_dates_teacher'] = 1;
        }
        \local_pluginiaconnect_mcp_fixture::enable($settings);
        [, $grant] = \local_pluginiaconnect_mcp_fixture::grant(
            (int) $user->id,
            'teacher',
            $scopes ?? scope::max_for_profile('teacher'),
            ['resource' => urls::resource_for(urls::ENDPOINT_BUILD)]
        );
        $this->setUser(null);
        $loaded = user_session::load($grant);
        $this->assertNotNull($loaded);
        $result = call_pipeline::run($grant, $loaded, 'check_course_dates', $args, \core\uuid::generate(), '192.0.2.7');
        \local_pluginiaconnect_output_schema_check::assert_valid('check_course_dates', $result->envelope);
        return $result;
    }

    /**
     * Stored access restriction with dates.
     *
     * @param int|null $from "From" date.
     * @param int|null $until "Until" date.
     * @return string
     */
    private static function restriction(?int $from, ?int $until): string {
        $conditions = [];
        if ($from !== null) {
            $conditions[] = ['type' => 'date', 'd' => '>=', 't' => $from];
        }
        if ($until !== null) {
            $conditions[] = ['type' => 'date', 'd' => '<', 't' => $until];
        }
        return json_encode(['op' => '&', 'c' => $conditions, 'showc' => array_fill(0, count($conditions), true)]);
    }

    /**
     * ISO date as the tool returns it.
     *
     * @param int $timestamp Timestamp.
     * @return string
     */
    private static function iso(int $timestamp): string {
        return gmdate('Y-m-d\TH:i:s\Z', $timestamp);
    }

    /**
     * The tool belongs to the course-building connection, only reads and is off for every profile until an
     * administrator switches it on.
     */
    public function test_it_is_a_read_tool_of_the_build_connection_and_off_by_default(): void {
        $class = tool_registry::base()['check_course_dates'] ?? null;
        $this->assertSame(check_course_dates::class, $class);
        $this->assertSame(urls::ENDPOINT_BUILD, tool_registry::endpoint_of($class));
        $requirement = $class::requirement();
        $this->assertSame(profile::TEACHER, $requirement->profile);
        $this->assertSame('build.read', $requirement->scope);
        $this->assertFalse($requirement->write);
        $this->assertTrue(tool_registry::describe($class)['annotations']['readOnlyHint']);
        foreach (profile::all() as $candidate) {
            $this->assertFalse(site_policy::is_tool_enabled('check_course_dates', $candidate), $candidate);
        }
        // Off: the call is refused as for any action the administrator has not switched on, and nothing is read.
        $result = $this->run_tool($this->teacher, ['course_id' => (int) $this->course->id], false);
        $this->assertTrue($result->iserror);
        $this->assertSame('tool_disabled', $result->error_code());
        $this->assertArrayNotHasKey('data', $result->envelope);
    }

    /**
     * The early dates of a copied course: which are found, which close something, where each one is changed, and
     * what is left alone.
     */
    public function test_early_dates_of_a_copied_course(): void {
        global $DB;
        $generator = $this->getDataGenerator();
        $courseid = (int) $this->course->id;
        $old = $this->now - 200 * DAYSECS;
        $soon = $this->now + 10 * DAYSECS;
        $later = $this->now + 60 * DAYSECS;

        // A section closed since last year, and one that closes after the course starts.
        $sections = $DB->get_records('course_sections', ['course' => $courseid], 'section', 'section, id');
        $DB->set_field('course_sections', 'availability', self::restriction($old - DAYSECS, $old), ['id' => $sections[1]->id]);
        $DB->set_field('course_sections', 'availability', self::restriction(null, $later), ['id' => $sections[2]->id]);
        // An assignment with its three dates in the past and an opening date, which is never a problem.
        $assign = $generator->create_module('assign', [
            'course' => $courseid, 'section' => 1, 'name' => 'Lab report', 'allowsubmissionsfromdate' => $old - WEEKSECS,
            'duedate' => $old, 'cutoffdate' => $old + DAYSECS, 'gradingduedate' => $old + WEEKSECS,
            'completion' => COMPLETION_TRACKING_MANUAL, 'completionexpected' => $old + 2 * DAYSECS,
        ]);
        // A quiz that closes before the course starts, although the date has not passed yet; hidden.
        $quiz = $generator->create_module('quiz', [
            'course' => $courseid, 'section' => 2, 'name' => 'Test 1', 'timeopen' => $old, 'timeclose' => $soon, 'visible' => 0,
        ]);
        // Dates after the start of the course are fine; no date at all is fine.
        $generator->create_module('quiz', ['course' => $courseid, 'section' => 2, 'name' => 'Test 2', 'timeclose' => $later]);
        $generator->create_module('choice', ['course' => $courseid, 'section' => 2, 'name' => 'Poll']);
        $choice = $generator->create_module('choice', [
            'course' => $courseid, 'section' => 3, 'name' => 'Old poll', 'timeopen' => $old - DAYSECS, 'timeclose' => $old,
        ]);
        $forum = $generator->create_module('forum', [
            'course' => $courseid, 'section' => 3, 'name' => 'Debate', 'duedate' => $old, 'cutoffdate' => $old + DAYSECS,
        ]);
        $feedback = $generator->create_module('feedback', [
            'course' => $courseid, 'section' => 3, 'name' => 'Survey', 'timeclose' => $old,
        ]);
        $workshop = $generator->create_module('workshop', [
            'course' => $courseid, 'section' => 3, 'name' => 'Peer review', 'submissionend' => $old,
            'assessmentend' => $old + WEEKSECS,
        ]);
        $lesson = $generator->create_module('lesson', [
            'course' => $courseid, 'section' => 3, 'name' => 'Safety lesson', 'deadline' => $old,
        ]);
        // A page restricted until last year, and a type whose own dates are not read (a database activity).
        $page = $generator->create_module('page', [
            'course' => $courseid, 'section' => 3, 'name' => 'Syllabus', 'availability' => self::restriction(null, $old),
        ]);
        $data = $generator->create_module('data', [
            'course' => $courseid, 'section' => 3, 'name' => 'Samples', 'timeavailableto' => $old,
            'availability' => self::restriction(null, $old),
        ]);
        // A restriction the tool cannot read in full: a date inside a nested group of conditions.
        $generator->create_module('page', [
            'course' => $courseid, 'section' => 3, 'name' => 'Nested',
            'availability' => json_encode(['op' => '&', 'showc' => [true], 'c' => [
                ['op' => '|', 'c' => [
                    ['type' => 'date', 'd' => '<', 't' => $old],
                    ['type' => 'date', 'd' => '<', 't' => $old + 5],
                ]],
            ]]),
        ]);
        // Self enrolment that ended last year.
        $selfid = (int) enrol_get_plugin('self')->add_instance($this->course, [
            'status' => ENROL_INSTANCE_ENABLED, 'enrolenddate' => $old, 'name' => 'Open enrolment',
        ]);
        rebuild_course_cache($courseid, true);
        $before = [
            $DB->get_records('course_modules', ['course' => $courseid], 'id'),
            $DB->get_records('course_sections', ['course' => $courseid], 'id'),
            $DB->get_records('assign', ['course' => $courseid], 'id'),
            $DB->get_records('enrol', ['courseid' => $courseid], 'id'),
            $DB->get_record('course', ['id' => $courseid]),
        ];

        $result = $this->run_tool($this->teacher, ['course_id' => $courseid, 'limit' => 50]);
        $this->assertFalse($result->iserror, json_encode($result->envelope['error'] ?? null));
        $answer = $result->envelope['data'];

        $this->assertSame($courseid, $answer['course']['id']);
        $this->assertFalse($answer['course']['visible']);
        $this->assertSame(self::iso($this->now + 30 * DAYSECS), $answer['course']['start_date']);
        // The reference is the start of the course, which is later than now.
        $this->assertSame(self::iso($this->now + 30 * DAYSECS), $answer['reference_date']);
        $this->assertNull($answer['shift_days']);
        $this->assertSame([
            'sections' => 4,
            'activities' => 12,
            'enrolment_methods' => $DB->count_records('enrol', ['courseid' => $courseid]),
            // The seventeen early ones, the section that closes after the start and the second quiz.
            'dates' => 19,
        ], $answer['checked']);
        $this->assertSame([['type' => 'data', 'activities' => 1]], $answer['types_not_checked']);
        $this->assertSame(1, $answer['restrictions_not_read']);

        $found = [];
        foreach ($answer['dates'] as $entry) {
            $found[$entry['scope'] . ':' . $entry['id'] . ':' . $entry['kind']] = $entry;
        }
        $expected = [
            // Key => [date, blocks, fix tool, fix argument].
            "section:{$sections[1]->id}:access_until" => [$old, true, 'update_section', 'availability.until'],
            "activity:{$assign->cmid}:cutoff_date" => [$old + DAYSECS, true, 'update_activity', 'settings.cutoff_date'],
            "activity:{$quiz->cmid}:close" => [$soon, true, 'update_activity', 'settings.close'],
            "activity:{$choice->cmid}:close" => [$old, true, 'update_activity', 'settings.close'],
            "activity:{$forum->cmid}:cutoff_date" => [$old + DAYSECS, true, 'update_activity', 'settings.cutoff_date'],
            "activity:{$feedback->cmid}:close" => [$old, true, 'update_activity', 'settings.close'],
            "activity:{$workshop->cmid}:submission_end" => [$old, true, 'update_activity', 'settings.submission_end'],
            "activity:{$workshop->cmid}:assessment_end" => [$old + WEEKSECS, true, 'update_activity', 'settings.assessment_end'],
            // The deadline of a lesson is found, but no tool of the connection changes it.
            "activity:{$lesson->cmid}:deadline" => [$old, true, null, null],
            "activity:{$page->cmid}:access_until" => [$old, true, 'update_activity', 'availability.until'],
            // A type the connection does not edit: its restriction is found, without a tool to change it.
            "activity:{$data->cmid}:access_until" => [$old, true, null, null],
            "enrolment_method:{$selfid}:enrolment_end" => [$old, true, 'update_enrolment_method', 'settings.enrol_end'],
            "course:{$courseid}:course_end" => [$this->now - 100 * DAYSECS, false, 'update_course_settings', 'end_date'],
            "activity:{$assign->cmid}:due_date" => [$old, false, 'update_activity', 'settings.due_date'],
            "activity:{$assign->cmid}:grading_due_date" => [
                $old + WEEKSECS, false, 'update_activity', 'settings.grading_due_date',
            ],
            "activity:{$assign->cmid}:completion_expected" => [
                $old + 2 * DAYSECS, false, 'update_activity', 'completion.expected',
            ],
            "activity:{$forum->cmid}:due_date" => [$old, false, 'update_activity', 'settings.due_date'],
        ];
        $this->assertEqualsCanonicalizing(array_keys($expected), array_keys($found));
        foreach ($expected as $key => [$date, $blocks, $tool, $argument]) {
            $entry = $found[$key];
            $this->assertSame(self::iso($date), $entry['date'], $key);
            $this->assertSame($blocks, $entry['blocks'], $key);
            $this->assertSame($tool, $entry['fix_tool'], $key);
            $this->assertSame($argument, $entry['fix_argument'], $key);
            $this->assertSame($date < $this->now, $entry['past'], $key);
            $this->assertNotSame('', $entry['effect'], $key);
            $this->assertNull($entry['proposed_date'], $key);
        }
        $this->assertSame(['total' => 17, 'blocking' => 12], $answer['found']);
        $this->assertNull($result->envelope['meta']['next_cursor']);
        // The ones that close something come first.
        $this->assertSame(
            array_merge(array_fill(0, 12, true), array_fill(0, 5, false)),
            array_column($answer['dates'], 'blocks')
        );
        // The quiz that closes before the course starts has not passed yet, and it is hidden.
        $entry = $found["activity:{$quiz->cmid}:close"];
        $this->assertFalse($entry['past']);
        $this->assertFalse($entry['visible']);
        $this->assertSame('quiz', $entry['type']);
        $this->assertSame('Test 1', $entry['name']);
        $this->assertSame(2, $entry['section_number']);
        // Every tool named exists in the same connection.
        foreach (array_filter(array_unique(array_column($answer['dates'], 'fix_tool'))) as $tool) {
            $this->assertSame(urls::ENDPOINT_BUILD, tool_registry::endpoint_of(tool_registry::base()[$tool]), $tool);
        }
        // Nothing was changed.
        $this->assertEquals($before, [
            $DB->get_records('course_modules', ['course' => $courseid], 'id'),
            $DB->get_records('course_sections', ['course' => $courseid], 'id'),
            $DB->get_records('assign', ['course' => $courseid], 'id'),
            $DB->get_records('enrol', ['courseid' => $courseid], 'id'),
            $DB->get_record('course', ['id' => $courseid]),
        ]);

        // With a number of days every date comes with the date it would be, and still nothing is written.
        $shifted = $this->run_tool($this->teacher, ['course_id' => $courseid, 'limit' => 50, 'shift_days' => 365]);
        $this->assertSame(365, $shifted->envelope['data']['shift_days']);
        foreach ($shifted->envelope['data']['dates'] as $entry) {
            $moved = strtotime($entry['proposed_date']) - strtotime($entry['date']);
            // 365 days, give or take the hour of a change of clocks.
            $this->assertEqualsWithDelta(365 * DAYSECS, $moved, HOURSECS, $entry['kind']);
        }
        $this->assertEquals($before[2], $DB->get_records('assign', ['course' => $courseid], 'id'));
        $this->assertEquals($before[4], $DB->get_record('course', ['id' => $courseid]));

        // In pages.
        $first = $this->run_tool($this->teacher, ['course_id' => $courseid, 'limit' => 5]);
        $this->assertCount(5, $first->envelope['data']['dates']);
        $this->assertSame(17, $first->envelope['data']['found']['total']);
        $this->assertNotEmpty($first->envelope['meta']['next_cursor']);
        $second = $this->run_tool($this->teacher, [
            'course_id' => $courseid, 'limit' => 50, 'cursor' => $first->envelope['meta']['next_cursor'],
        ]);
        $this->assertCount(12, $second->envelope['data']['dates']);
        $this->assertSame(
            array_slice(array_column($answer['dates'], 'date'), 5),
            array_column($second->envelope['data']['dates'], 'date')
        );
    }

    /**
     * Names come as the site shows them, through the filters, as in get_course_structure: a name written in two
     * languages comes in the language of the user, not with both glued together.
     */
    public function test_names_go_through_the_filters(): void {
        global $DB;
        filter_set_global_state('multilang', TEXTFILTER_ON);
        filter_set_applies_to_strings('multilang', true);
        $multi = static fn(string $en, string $es): string => '<span lang="en" class="multilang">' . $en . '</span>'
            . '<span lang="es" class="multilang">' . $es . '</span>';
        $courseid = (int) $this->course->id;
        $old = $this->now - 200 * DAYSECS;
        $DB->set_field('course', 'fullname', $multi('Chemistry', 'Quimica'), ['id' => $courseid]);
        $sections = $DB->get_records('course_sections', ['course' => $courseid], 'section', 'section, id');
        $DB->update_record('course_sections', (object) [
            'id' => $sections[1]->id, 'name' => $multi('Unit one', 'Unidad uno'),
            'availability' => self::restriction(null, $old),
        ]);
        $this->getDataGenerator()->create_module('assign', [
            'course' => $courseid, 'section' => 1, 'name' => $multi('Assignment', 'Tarea'), 'cutoffdate' => $old,
        ]);
        rebuild_course_cache($courseid, true);

        $answer = $this->run_tool($this->teacher, ['course_id' => $courseid])->envelope['data'];
        $this->assertSame('Chemistry', $answer['course']['full_name']);
        $this->assertSame(
            ['access_until' => 'Unit one', 'cutoff_date' => 'Assignment', 'course_end' => 'Chemistry'],
            array_column($answer['dates'], 'name', 'kind')
        );
    }

    /**
     * 'fix_tool' names a tool only when this connection can call it: switched on for its profile, inside its scopes
     * and with the site not in read-only mode. A site that switched on only this action gets no name of a tool the
     * assistant does not have.
     */
    public function test_a_tool_is_only_named_when_the_connection_can_use_it(): void {
        global $DB;
        $courseid = (int) $this->course->id;
        $old = $this->now - 200 * DAYSECS;
        $sections = $DB->get_records('course_sections', ['course' => $courseid], 'section', 'section, id');
        $DB->set_field('course_sections', 'availability', self::restriction(null, $old), ['id' => $sections[1]->id]);
        $this->getDataGenerator()->create_module('assign', [
            'course' => $courseid, 'section' => 1, 'name' => 'Lab report', 'cutoffdate' => $old,
            'completion' => COMPLETION_TRACKING_MANUAL, 'completionexpected' => $old,
        ]);
        enrol_get_plugin('self')->add_instance($this->course, ['status' => ENROL_INSTANCE_ENABLED, 'enrolenddate' => $old]);
        rebuild_course_cache($courseid, true);
        $args = ['course_id' => $courseid];
        $named = function (array $settings = [], ?array $scopes = null) use ($args): array {
            $dates = $this->run_tool($this->teacher, $args, true, $settings, $scopes)->envelope['data']['dates'];
            $this->assertCount(5, $dates);
            foreach ($dates as $entry) {
                // The argument is only given with its tool.
                $this->assertSame($entry['fix_tool'] === null, $entry['fix_argument'] === null, $entry['kind']);
            }
            return array_column($dates, 'fix_tool', 'kind');
        };
        $all = [
            'access_until' => 'update_section', 'cutoff_date' => 'update_activity',
            'enrolment_end' => 'update_enrolment_method', 'course_end' => 'update_course_settings',
            'completion_expected' => 'update_activity',
        ];
        $none = array_fill_keys(array_keys($all), null);
        $off = [];
        foreach (self::FIX_TOOLS as $tool) {
            $off["tool_{$tool}_teacher"] = 0;
        }

        // Everything switched on, with a connection that may change things.
        $this->assertEquals($all, $named());
        // Only this action switched on: no tool is named.
        $this->assertEquals($none, $named($off));
        // One of them switched on: only the dates it changes name it.
        $this->assertEquals(
            ['cutoff_date' => 'update_activity', 'completion_expected' => 'update_activity'] + $none,
            $named(['tool_update_activity_teacher' => 1] + $off)
        );
        // A connection that only reads, and a site in read-only mode.
        $readonly = array_values(array_diff(scope::max_for_profile('teacher'), ['build.write']));
        $this->assertEquals($none, $named([], $readonly));
        $this->assertEquals($none, $named(['readonlymode' => 1]));
    }

    /**
     * A subsection keeps its restriction twice, in the activity and in the section delegated to it. It is reported
     * once, as the activity: update_section does not touch delegated sections.
     */
    public function test_a_subsection_is_read_once_as_its_activity(): void {
        global $DB;
        $installed = array_key_exists('subsection', \core_component::get_plugin_list('mod'));
        if (!$installed || !$DB->get_field('modules', 'visible', ['name' => 'subsection'])) {
            $this->markTestSkipped('Subsections exist from Moodle 4.5 and can be disabled.');
        }
        $courseid = (int) $this->course->id;
        $old = $this->now - 200 * DAYSECS;
        $subsection = $this->getDataGenerator()->create_module('subsection', [
            'course' => $courseid, 'section' => 1, 'name' => 'Lesson 1', 'availability' => self::restriction(null, $old),
        ]);
        rebuild_course_cache($courseid, true);
        $delegated = $DB->get_record('course_sections', ['course' => $courseid, 'component' => 'mod_subsection'], '*', MUST_EXIST);
        // Moodle keeps the restriction in both places.
        $this->assertNotEmpty($delegated->availability);

        $answer = $this->run_tool($this->teacher, ['course_id' => $courseid])->envelope['data'];
        $entries = array_values(array_filter($answer['dates'], static fn(array $entry): bool => $entry['kind'] === 'access_until'));
        $this->assertCount(1, $entries);
        $this->assertSame('activity', $entries[0]['scope']);
        $this->assertSame((int) $subsection->cmid, $entries[0]['id']);
        $this->assertSame('subsection', $entries[0]['type']);
        $this->assertNotSame('update_section', $entries[0]['fix_tool']);
        // The delegated section is not counted as a section of the course: the general one and the three listed.
        $this->assertSame(4, $answer['checked']['sections']);
    }

    /**
     * Once the course has started the reference is now: a date that has not come yet is not reported, and one that
     * passed is, whether it was left by a copy or closed on purpose.
     */
    public function test_reference_is_now_in_a_course_that_started(): void {
        global $DB;
        $generator = $this->getDataGenerator();
        $courseid = (int) $this->course->id;
        $DB->set_field('course', 'startdate', $this->now - 20 * DAYSECS, ['id' => $courseid]);
        $DB->set_field('course', 'enddate', 0, ['id' => $courseid]);
        rebuild_course_cache($courseid, true);
        $closed = $generator->create_module('quiz', [
            'course' => $courseid, 'section' => 1, 'name' => 'Closed', 'timeclose' => $this->now - DAYSECS,
        ]);
        $generator->create_module('quiz', [
            'course' => $courseid, 'section' => 1, 'name' => 'Open', 'timeclose' => $this->now + DAYSECS,
        ]);

        $answer = $this->run_tool($this->teacher, ['course_id' => $courseid])->envelope['data'];
        $this->assertEqualsWithDelta($this->now, strtotime($answer['reference_date']), 60);
        $this->assertNull($answer['course']['end_date']);
        $this->assertSame(['total' => 1, 'blocking' => 1], $answer['found']);
        $this->assertSame((int) $closed->cmid, $answer['dates'][0]['id']);
        $this->assertTrue($answer['dates'][0]['past']);
        $this->assertSame([], $answer['types_not_checked']);
        $this->assertSame(0, $answer['restrictions_not_read']);
    }

    /**
     * Only somebody who may edit the course gets an answer, and a course that does not exist is not found.
     */
    public function test_permissions(): void {
        $generator = $this->getDataGenerator();
        $courseid = (int) $this->course->id;
        // A non-editing teacher has the teacher profile but may not edit the course.
        $tutor = $generator->create_and_enrol($this->course, 'teacher');
        $result = $this->run_tool($tutor, ['course_id' => $courseid]);
        $this->assertTrue($result->iserror);
        $this->assertSame('permission_denied', $result->envelope['error']['code']);
        // An editing teacher of another course gets nothing about this one.
        $other = $generator->create_course();
        $stranger = $generator->create_and_enrol($other, 'editingteacher');
        $result = $this->run_tool($stranger, ['course_id' => $courseid]);
        $this->assertTrue($result->iserror);
        $this->assertArrayNotHasKey('data', $result->envelope);

        $missing = $this->run_tool($this->teacher, ['course_id' => 99999999]);
        $this->assertSame('not_found', $missing->envelope['error']['code']);
        // Arguments outside the schema are refused before anything runs.
        foreach ([['shift_days' => 4000], ['shift_days' => 1.5], ['until' => '2027-01-01']] as $extra) {
            $bad = $this->run_tool($this->teacher, ['course_id' => $courseid] + $extra);
            $this->assertSame('validation_error', $bad->envelope['error']['code'], json_encode($extra));
        }
    }
}
