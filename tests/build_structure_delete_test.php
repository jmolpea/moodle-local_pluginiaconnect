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

use local_pluginiaconnect\local\build\activity_service;
use local_pluginiaconnect\local\build\deletion;
use local_pluginiaconnect\local\build\enrolment_service;
use local_pluginiaconnect\local\build\provenance;
use local_pluginiaconnect\local\build\section_service;
use local_pluginiaconnect\local\guardrail\approval_service;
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

#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\build\deletion::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\build\get_course_structure::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\build\delete_built_item::class)]
/**
 * Amendment 4, stage 4: get_course_structure (B2) and delete_built_item (B14) with the deletion service (E4-2).
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_pluginiaconnect\local\build\deletion
 * @covers     \local_pluginiaconnect\local\tool\build\get_course_structure
 * @covers     \local_pluginiaconnect\local\tool\build\delete_built_item
 */
final class build_structure_delete_test extends \advanced_testcase {
    /** @var string[] The tools of this part. */
    private const TOOLS = ['get_course_structure', 'delete_built_item'];

    /** @var \stdClass Course with completion tracking, hidden, four sections. */
    private \stdClass $course;
    /** @var \stdClass Editing teacher of the course. */
    private \stdClass $teacher;
    /** @var \stdClass Student of the course. */
    private \stdClass $student;

    /**
     * A hidden course with four sections, an editing teacher and a student.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        set_config('enableavailability', 1);
        set_config('enablecompletion', 1);
        $generator = $this->getDataGenerator();
        $this->course = $generator->create_course([
            'fullname' => 'Chemistry', 'enablecompletion' => 1, 'numsections' => 4, 'visible' => 0, 'format' => 'topics',
        ]);
        $this->teacher = $generator->create_and_enrol($this->course, 'editingteacher');
        $this->student = $generator->create_and_enrol($this->course, 'student');
    }

    /**
     * Fails unless the callable throws a tool_exception with the code.
     *
     * @param string $code Expected code.
     * @param callable $call Code to run.
     * @return string The message.
     */
    private function assert_tool_error(string $code, callable $call): string {
        try {
            $call();
        } catch (tool_exception $e) {
            $this->assertSame($code, $e->error_code(), $e->getMessage());
            return $e->getMessage();
        }
        $this->fail("Expected a tool_exception '{$code}'.");
    }

    /**
     * Creates a page through the activity service, as the connector does (recorded as built).
     *
     * @param int $sectionnum Section number.
     * @param string $name Name.
     * @return \cm_info
     */
    private function built_page(int $sectionnum, string $name): \cm_info {
        $this->setUser($this->teacher);
        return activity_service::create($this->course, $sectionnum, [
            'type' => 'page', 'name' => $name, 'settings' => ['content' => '<p>Content of ' . $name . '</p>'],
        ], [], (int) $this->teacher->id, null, 'test');
    }

    /**
     * Runs a tool through the pipeline of the course-building connection.
     *
     * @param \stdClass $user User.
     * @param string $tool Tool.
     * @param array $args Arguments.
     * @return \local_pluginiaconnect\local\mcp\pipeline_result
     */
    private function run_tool(\stdClass $user, string $tool, array $args) {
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
        $this->setUser(null);
        $loaded = user_session::load($grant);
        $this->assertNotNull($loaded);
        $result = call_pipeline::run($grant, $loaded, $tool, $args, \core\uuid::generate(), '192.0.2.7');
        \local_pluginiaconnect_output_schema_check::assert_valid($tool, $result->envelope);
        return $result;
    }

    /**
     * Both tools belong to the course-building connection with the right scope, profile and approval mode.
     */
    public function test_tools_are_of_the_build_connection(): void {
        $read = tool_registry::base()['get_course_structure'] ?? null;
        $delete = tool_registry::base()['delete_built_item'] ?? null;
        $this->assertNotNull($read);
        $this->assertNotNull($delete);
        foreach ([$read, $delete] as $class) {
            $this->assertSame(urls::ENDPOINT_BUILD, tool_registry::endpoint_of($class));
            $this->assertSame(profile::TEACHER, $class::requirement()->profile);
            $properties = $class::definition()->properties;
            $this->assertStringNotContainsString('"uri"', json_encode($properties));
            foreach (array_keys($properties) as $name) {
                $this->assertDoesNotMatchRegularExpression('/url|html|file/', $name);
            }
        }
        $this->assertSame('build.read', $read::requirement()->scope);
        $this->assertFalse($read::requirement()->write);
        $this->assertSame('build.write', $delete::requirement()->scope);
        $this->assertTrue($delete::requirement()->write);
        $this->assertSame(tool_requirement::APPROVAL_APPROVAL, $delete::requirement()->approval);
        $this->assertArrayNotHasKey('confirm_token', $delete::definition()->properties);
        $this->assertSame(deletion::TYPES, $delete::definition()->properties['item_type']['enum']);
    }

    /**
     * The structure names what the connector built, whether an activity holds data of students and the enrolment
     * methods without their keys.
     */
    public function test_structure_of_a_course(): void {
        global $DB;
        $this->setUser($this->teacher);
        $section = section_service::create(
            $this->course,
            ['name' => 'Built unit', 'summary' => '<p>Summary</p>'],
            [],
            (int) $this->teacher->id,
            null,
            'test'
        );
        $page = $this->built_page((int) $section->section, 'Reading');
        $forum = $this->getDataGenerator()->create_module('forum', ['course' => $this->course->id, 'section' => 1]);
        $this->getDataGenerator()->get_plugin_generator('mod_forum')->create_discussion([
            'course' => $this->course->id, 'forum' => $forum->id, 'userid' => $this->student->id,
        ]);
        $selfid = (int) enrol_get_plugin('self')->add_instance($this->course, [
            'password' => 'Secret-key-1', 'status' => ENROL_INSTANCE_ENABLED,
        ]);
        $manualid = (int) $DB->get_field('enrol', 'id', ['courseid' => $this->course->id, 'enrol' => 'manual']);

        $result = $this->run_tool($this->teacher, 'get_course_structure', ['course_id' => (int) $this->course->id]);
        $this->assertFalse($result->iserror, json_encode($result->envelope['error'] ?? null));
        $data = $result->envelope['data'];
        $this->assertStringNotContainsString('Secret-key-1', json_encode($result->envelope));
        $this->assertSame((int) $this->course->id, $data['course']['id']);
        $this->assertFalse($data['course']['visible']);
        $this->assertArrayNotHasKey('summary_html', $data['course']);

        $sections = array_column($data['sections'], null, 'id');
        $this->assertTrue($sections[(int) $section->id]['built_by_connector']);
        $this->assertSame('Summary', $sections[(int) $section->id]['summary']);
        $activity = $sections[(int) $section->id]['activities'][0];
        $this->assertSame((int) $page->id, $activity['course_module_id']);
        $this->assertSame('page', $activity['type']);
        $this->assertTrue($activity['built_by_connector']);
        $this->assertTrue($activity['whitelisted']);
        $this->assertFalse($activity['has_user_data']);
        $this->assertSame('none', $activity['completion']['mode']);
        $this->assertArrayNotHasKey('settings', $activity);

        $first = array_values(array_filter($data['sections'], fn($s) => $s['number'] === 1))[0];
        $forumitem = array_values(array_filter($first['activities'], fn($a) => $a['course_module_id'] === (int) $forum->cmid))[0];
        $this->assertFalse($forumitem['built_by_connector']);
        $this->assertTrue($forumitem['has_user_data']);

        $methods = array_column($data['enrolment_methods'], null, 'id');
        $this->assertSame('self', $methods[$selfid]['type']);
        $this->assertTrue($methods[$selfid]['has_key']);
        $this->assertFalse($methods[$selfid]['built_by_connector']);
        $this->assertTrue($methods[$selfid]['editable']);
        $this->assertSame(2, $methods[$manualid]['enrolled_users']);
        $this->assertFalse($methods[$manualid]['editable']);
    }

    /**
     * Sections come in pages: a count, then the cursor or the number of the next section.
     */
    public function test_structure_pages(): void {
        $first = $this->run_tool($this->teacher, 'get_course_structure', [
            'course_id' => (int) $this->course->id, 'section_count' => 2,
        ]);
        $data = $first->envelope['data'];
        $this->assertSame([0, 1], array_column($data['sections'], 'number'));
        $this->assertSame(2, $data['next_section_from']);
        $this->assertNotNull($first->envelope['meta']['next_cursor']);

        $second = $this->run_tool($this->teacher, 'get_course_structure', [
            'course_id' => (int) $this->course->id, 'section_count' => 2, 'cursor' => $first->envelope['meta']['next_cursor'],
        ]);
        $this->assertSame([2, 3], array_column($second->envelope['data']['sections'], 'number'));
        $this->assertSame(4, $second->envelope['data']['next_section_from']);

        $last = $this->run_tool($this->teacher, 'get_course_structure', [
            'course_id' => (int) $this->course->id, 'section_from' => 4,
        ]);
        $this->assertSame([4], array_column($last->envelope['data']['sections'], 'number'));
        $this->assertNull($last->envelope['data']['next_section_from']);
        $this->assertSame(4, $last->envelope['data']['course']['section_count']);
    }

    /**
     * One activity in full: its description as HTML and the current values of its type as fields; a text too long for
     * one answer field comes as null with a flag, never cut.
     */
    public function test_structure_of_one_activity(): void {
        $page = $this->built_page(1, 'Long page');
        $long = '<p>' . str_repeat('Atoms and molecules. ', 300) . '</p>';
        activity_service::update($this->course, $page, ['settings' => ['content' => $long]], []);

        $result = $this->run_tool($this->teacher, 'get_course_structure', [
            'course_id' => (int) $this->course->id, 'course_module_id' => (int) $page->id,
        ]);
        $this->assertFalse($result->iserror, json_encode($result->envelope['error'] ?? null));
        $data = $result->envelope['data'];
        $this->assertArrayNotHasKey('sections', $data);
        $activity = $data['activity'];
        $this->assertSame((int) $page->id, $activity['course_module_id']);
        $this->assertFalse($activity['settings_error']);
        $fields = array_column($activity['settings'], null, 'name');
        $this->assertNull($fields['content']['value']);
        $this->assertTrue($fields['content']['too_long']);
        $this->assertArrayHasKey('display_description', $fields);
        $this->assertArrayHasKey('intro_html', $activity);

        // The long text is read whole in chunks, none cut inside a tag or an entity.
        $pagecm = get_fast_modinfo($this->course)->get_cm((int) $page->id);
        $expected = activity_service::type_for('page')->current($pagecm)['content'];
        $text = '';
        $offset = 0;
        $chunks = 0;
        do {
            $chunk = $this->run_tool($this->teacher, 'get_course_structure', [
                'course_id' => (int) $this->course->id, 'course_module_id' => (int) $page->id,
                'text_field' => 'settings.content', 'text_offset' => $offset,
            ]);
            $this->assertFalse($chunk->iserror, json_encode($chunk->envelope['error'] ?? null));
            $part = $chunk->envelope['data']['text'];
            $this->assertSame($offset, $part['text_offset']);
            $this->assertSame(\core_text::strlen($expected), $part['total_length']);
            $this->assertLessThanOrEqual(3800, \core_text::strlen($part['text_chunk']));
            $this->assertDoesNotMatchRegularExpression('/<[^>]*$|&#?[a-zA-Z0-9]*$/', $part['next_text_offset'] === null
                ? '' : $part['text_chunk']);
            $text .= $part['text_chunk'];
            $offset = (int) $part['next_text_offset'];
            $chunks++;
        } while ($part['next_text_offset'] !== null && $chunks < 10);
        $this->assertGreaterThan(1, $chunks);
        $this->assertSame($expected, $text);

        // The arguments of a chunk are checked.
        $bad = $this->run_tool($this->teacher, 'get_course_structure', [
            'course_id' => (int) $this->course->id, 'text_field' => 'settings.content',
        ]);
        $this->assertSame('validation_error', $bad->envelope['error']['code']);
        $bad = $this->run_tool($this->teacher, 'get_course_structure', [
            'course_id' => (int) $this->course->id, 'course_module_id' => (int) $page->id,
            'text_field' => 'settings.content', 'text_offset' => 999999,
        ]);
        $this->assertSame('validation_error', $bad->envelope['error']['code']);
        $missing = $this->run_tool($this->teacher, 'get_course_structure', [
            'course_id' => (int) $this->course->id, 'course_module_id' => (int) $page->id, 'text_field' => 'settings.nothing',
        ]);
        $this->assertSame('not_found', $missing->envelope['error']['code']);

        // The summary of a section, by its id.
        $this->setUser($this->teacher);
        $section = section_service::create(
            $this->course,
            ['name' => 'Long', 'summary' => $long],
            [],
            (int) $this->teacher->id,
            null,
            'test'
        );
        $summary = $this->run_tool($this->teacher, 'get_course_structure', [
            'course_id' => (int) $this->course->id, 'section_id' => (int) $section->id, 'text_field' => 'summary_html',
        ]);
        $this->assertFalse($summary->iserror, json_encode($summary->envelope['error'] ?? null));
        $this->assertSame(0, $summary->envelope['data']['text']['text_offset']);
        $this->assertNotNull($summary->envelope['data']['text']['next_text_offset']);

        // An activity of another course is not found.
        $other = $this->getDataGenerator()->create_course();
        $foreign = $this->getDataGenerator()->create_module('page', ['course' => $other->id]);
        $result = $this->run_tool($this->teacher, 'get_course_structure', [
            'course_id' => (int) $this->course->id, 'course_module_id' => (int) $foreign->cmid,
        ]);
        $this->assertSame('not_found', $result->envelope['error']['code']);
    }

    /**
     * A student cannot read the structure of the course.
     */
    public function test_structure_needs_a_builder(): void {
        $result = $this->run_tool($this->student, 'get_course_structure', ['course_id' => (int) $this->course->id]);
        $this->assertTrue($result->iserror);
    }

    /**
     * An activity: deleted only when built and without data of students; it is forgotten afterwards.
     */
    public function test_delete_activity(): void {
        global $DB;
        $page = $this->built_page(1, 'Temporary page');
        $plan = deletion::plan(provenance::ACTIVITY, (int) $page->id);
        $text = implode("\n", deletion::describe($plan));
        $this->assertStringContainsString("'Temporary page'", $text);
        $this->assertStringContainsString('WARNING: DELETE', $text);
        $this->assertSame($text, implode("\n", deletion::describe(deletion::plan(provenance::ACTIVITY, (int) $page->id))));
        $outcome = deletion::apply($plan);
        $this->assertSame(1, $outcome['activities_deleted']);
        $this->assertFalse($DB->record_exists('course_modules', ['id' => $page->id, 'deletioninprogress' => 0]));
        $this->assertFalse(provenance::is_built(provenance::ACTIVITY, (int) $page->id));

        // Not built by the connector.
        $other = $this->getDataGenerator()->create_module('page', ['course' => $this->course->id]);
        $this->assert_tool_error('conflict', fn() => deletion::plan(provenance::ACTIVITY, (int) $other->cmid));

        // Built, but a student posted in it.
        $forum = activity_service::create(
            $this->course,
            1,
            ['type' => 'forum', 'name' => 'Talk'],
            [],
            (int) $this->teacher->id,
            null,
            'test'
        );
        $this->getDataGenerator()->get_plugin_generator('mod_forum')->create_discussion([
            'course' => $this->course->id, 'forum' => $forum->instance, 'userid' => $this->student->id,
        ]);
        $message = $this->assert_tool_error('conflict', fn() => deletion::plan(provenance::ACTIVITY, (int) $forum->id));
        $this->assertStringContainsString('data of students', $message);

        // Built (recorded), but of a type outside the whitelist: its data cannot be checked.
        $resource = $this->getDataGenerator()->create_module('resource', ['course' => $this->course->id]);
        provenance::record(
            provenance::ACTIVITY,
            (int) $resource->cmid,
            (int) $this->course->id,
            (int) $this->teacher->id,
            null,
            'test'
        );
        $this->assert_tool_error('conflict', fn() => deletion::plan(provenance::ACTIVITY, (int) $resource->cmid));

        // A completion state counts as data of students for every type.
        $graded = $this->built_page(1, 'Graded page');
        $this->assertFalse(deletion::has_user_data($graded));
        $DB->insert_record('course_modules_completion', (object) [
            'coursemoduleid' => $graded->id, 'userid' => $this->student->id, 'completionstate' => COMPLETION_COMPLETE,
            'timemodified' => time(),
        ]);
        $this->assertTrue(deletion::has_user_data($graded));

        // Missing.
        $this->assert_tool_error('not_found', fn() => deletion::plan(provenance::ACTIVITY, 99999999));
    }

    /**
     * A section: never section 0, never one with something not built, and otherwise deleted with its activities, its
     * summary included.
     */
    public function test_delete_section(): void {
        global $DB;
        $this->setUser($this->teacher);
        $before = $DB->count_records('course_sections', ['course' => $this->course->id]);
        $section = section_service::create(
            $this->course,
            ['name' => 'Extra', 'summary' => '<p>To go</p>'],
            [],
            (int) $this->teacher->id,
            null,
            'test'
        );
        $page = $this->built_page((int) $section->section, 'Inside');
        $plan = deletion::plan(provenance::SECTION, (int) $section->id);
        $text = implode("\n", deletion::describe($plan));
        $this->assertStringContainsString("'Extra'", $text);
        $this->assertStringContainsString("'Inside'", $text);
        $this->assertStringContainsString('WARNING: DELETE', $text);
        $outcome = deletion::apply($plan);
        $this->assertSame(1, $outcome['activities_deleted']);
        $this->assertFalse($DB->record_exists('course_sections', ['id' => $section->id]));
        $this->assertFalse($DB->record_exists('course_modules', ['id' => $page->id, 'deletioninprogress' => 0]));
        $this->assertSame($before, $DB->count_records('course_sections', ['course' => $this->course->id]));
        $this->assertFalse(provenance::is_built(provenance::SECTION, (int) $section->id));

        // A built section with an activity that was not built.
        $mixed = section_service::create($this->course, ['name' => 'Mixed'], [], (int) $this->teacher->id, null, 'test');
        $this->getDataGenerator()->create_module('page', ['course' => $this->course->id, 'section' => $mixed->section]);
        $this->assert_tool_error('conflict', fn() => deletion::plan(provenance::SECTION, (int) $mixed->id));

        // A section the connector did not build.
        $sectionone = get_fast_modinfo($this->course)->get_section_info(1);
        $this->assert_tool_error('conflict', fn() => deletion::plan(provenance::SECTION, (int) $sectionone->id));

        // Section 0, even if it were recorded.
        $general = get_fast_modinfo($this->course)->get_section_info(0);
        provenance::record(
            provenance::SECTION,
            (int) $general->id,
            (int) $this->course->id,
            (int) $this->teacher->id,
            null,
            'test'
        );
        $message = $this->assert_tool_error('conflict', fn() => deletion::plan(provenance::SECTION, (int) $general->id));
        $this->assertStringContainsString('general section', $message);
    }

    /**
     * An enrolment method: deleted only when built and nobody is enrolled through it.
     */
    public function test_delete_enrolment_method(): void {
        global $DB;
        $this->setUser($this->teacher);
        $id = enrolment_service::add(
            $this->course,
            ['type' => 'self', 'settings' => ['name' => 'Built self']],
            (int) $this->teacher->id,
            null,
            'test'
        );
        $instance = $DB->get_record('enrol', ['id' => $id], '*', MUST_EXIST);
        $plugin = enrol_get_plugin('self');
        $plugin->enrol_user($instance, (int) $this->student->id);
        $message = $this->assert_tool_error('conflict', fn() => deletion::plan(provenance::ENROL, $id));
        $this->assertStringContainsString('enrolled', $message);

        $DB->delete_records('user_enrolments', ['enrolid' => $id]);
        $plan = deletion::plan(provenance::ENROL, $id);
        $this->assertStringContainsString('WARNING: DELETE', implode("\n", deletion::describe($plan)));
        deletion::apply($plan);
        $this->assertFalse($DB->record_exists('enrol', ['id' => $id]));
        $this->assertFalse(provenance::is_built(provenance::ENROL, $id));

        // The manual method of the course was not built by the connector.
        $manual = $DB->get_record('enrol', ['courseid' => $this->course->id, 'enrol' => 'manual'], '*', MUST_EXIST);
        $this->assert_tool_error('conflict', fn() => deletion::plan(provenance::ENROL, (int) $manual->id));
    }

    /**
     * Through the pipeline: the request waits for the approval, the summary names the item and warns, and the item is
     * deleted only after the approval.
     */
    public function test_delete_through_the_pipeline(): void {
        global $DB;
        $page = $this->built_page(2, 'Draft page');
        $result = $this->run_tool($this->teacher, 'delete_built_item', [
            'item_type' => 'activity', 'item_id' => (int) $page->id,
        ]);
        $this->assertFalse($result->iserror, json_encode($result->envelope['error'] ?? null));
        $this->assertSame('approval_pending', $result->envelope['status']);
        $this->assertTrue($DB->record_exists('course_modules', ['id' => $page->id, 'deletioninprogress' => 0]));

        $this->setUser($this->teacher);
        $action = approval_service::load((int) $result->envelope['data']['action_id'], (int) $this->teacher->id);
        $summary = approval_service::current_summary($action, $this->teacher);
        $this->assertStringContainsString("'Draft page'", $summary);
        $this->assertStringContainsString('WARNING: DELETE', $summary);
        [$outcome] = approval_service::approve(
            (int) $action->id,
            $this->teacher,
            hash('sha256', $summary),
            \core\uuid::generate(),
            null
        );
        $this->assertSame('executed', $outcome);
        $this->assertFalse($DB->record_exists('course_modules', ['id' => $page->id, 'deletioninprogress' => 0]));
        $this->assertFalse(provenance::is_built(provenance::ACTIVITY, (int) $page->id));

        // Something not built is refused already when asked.
        $other = $this->getDataGenerator()->create_module('page', ['course' => $this->course->id]);
        $refused = $this->run_tool($this->teacher, 'delete_built_item', [
            'item_type' => 'activity', 'item_id' => (int) $other->cmid,
        ]);
        $this->assertSame('conflict', $refused->envelope['error']['code']);
    }
}
