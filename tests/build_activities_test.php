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
use local_pluginiaconnect\local\build\provenance;
use local_pluginiaconnect\local\build\type_registry;
use local_pluginiaconnect\local\guardrail\output_filter;
use local_pluginiaconnect\local\mcp\tool_registry;
use local_pluginiaconnect\local\tool\build\create_activity;
use local_pluginiaconnect\local\tool\build\list_activity_types;
use local_pluginiaconnect\local\tool\build\update_activity;
use local_pluginiaconnect\local\tool\tool_exception;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/course/lib.php');
require_once($CFG->dirroot . '/course/modlib.php');

#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\build\activity_service::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\build\type\page::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\build\type\url::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\build\type\label::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\build\type\book::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\build\type\forum::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\build\type\choice::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\build\type\subsection::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\build\list_activity_types::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\build\create_activity::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\build\update_activity::class)]
/**
 * Activities of the course-building connection (amendment 4, B1, B9, B10): the service shared with apply_course_plan,
 * the core types page, url, label, book, forum, choice and subsection, and the three tools.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_pluginiaconnect\local\build\activity_service
 * @covers     \local_pluginiaconnect\local\build\type\page
 * @covers     \local_pluginiaconnect\local\build\type\url
 * @covers     \local_pluginiaconnect\local\build\type\label
 * @covers     \local_pluginiaconnect\local\build\type\book
 * @covers     \local_pluginiaconnect\local\build\type\forum
 * @covers     \local_pluginiaconnect\local\build\type\choice
 * @covers     \local_pluginiaconnect\local\build\type\subsection
 * @covers     \local_pluginiaconnect\local\tool\build\list_activity_types
 * @covers     \local_pluginiaconnect\local\tool\build\create_activity
 * @covers     \local_pluginiaconnect\local\tool\build\update_activity
 */
final class build_activities_test extends \advanced_testcase {
    /** @var \stdClass Course with completion tracking. */
    private \stdClass $course;

    /** @var \stdClass Admin user. */
    private \stdClass $admin;

    /**
     * Admin user and a course with completion tracking.
     */
    protected function setUp(): void {
        global $CFG, $USER;
        parent::setUp();
        $this->resetAfterTest();
        $CFG->enablecompletion = 1;
        $CFG->enableavailability = 1;
        $this->setAdminUser();
        $this->admin = clone $USER;
        $this->course = $this->getDataGenerator()->create_course(['numsections' => 3, 'enablecompletion' => 1]);
    }

    public function test_listing_is_compact_by_default_and_full_for_one_type(): void {
        $data = list_activity_types::listing();
        $types = array_column($data['types'], null, 'type');
        foreach (['page', 'url', 'label', 'book', 'forum', 'choice'] as $type) {
            $this->assertArrayHasKey($type, $types);
            $this->assertSame('core', $types[$type]['source']);
            $this->assertArrayNotHasKey('settings_schema', $types[$type]);
            $this->assertNotSame('', $types[$type]['purpose']);
        }
        $this->assertSame(['content', 'display_description'], $types['page']['setting_names']);
        $this->assertSame(['content'], $types['page']['required_settings']);
        $common = array_column($data['common_schema'], null, 'name');
        $this->assertTrue($common['type']['required']);
        // Nested fields are named by their path; questions and the activities of a subsection are not expanded.
        $names = array_keys($common);
        $this->assertEmpty(preg_grep('/^(questions|activities)\[/', $names));
        $this->assertSame('object', $common['availability']['type']);
        $this->assertNotEmpty(preg_grep('/^availability\./', $names));
        // Never above the size limit of an answer.
        $this->assertLessThan(48000, strlen(json_encode($data)));

        $book = list_activity_types::listing('book');
        $this->assertCount(1, $book['types']);
        $fields = array_column($book['types'][0]['settings_schema'], null, 'name');
        $this->assertSame('array', $fields['chapters']['type']);
        $this->assertSame('object', $fields['chapters[]']['type']);
        $this->assertTrue($fields['chapters[].title']['required']);
        $this->assertSame(255, $fields['chapters[].title']['max_length']);
        $this->assertArrayNotHasKey('question_schema', $book);

        // The output filter of the connector lets the whole nested answer through.
        foreach ([$data, $book] as $answer) {
            [$filtered, $truncated] = output_filter::apply($answer, list_activity_types::output_fields('teacher'), 1000000);
            $this->assertFalse($truncated);
            $this->assertEquals($answer, $filtered);
        }

        try {
            list_activity_types::listing('resource');
            $this->fail('A type outside the whitelist was described.');
        } catch (tool_exception $e) {
            $this->assertSame('validation_error', $e->error_code());
            $this->assertStringContainsString('page', $e->getMessage());
        }
    }

    public function test_validation_names_the_path_of_each_problem(): void {
        $path = 'sections[1].activities[0]';
        $cases = [
            [['type' => 'resource', 'name' => 'X'], "{$path}.type"],
            [['type' => 'page', 'settings' => ['content' => '<p>A</p>']], "{$path}.name"],
            [['type' => 'page', 'name' => 'P'], "{$path}.settings"],
            [['type' => 'page', 'name' => 'P', 'settings' => ['content' => '<p>A</p>', 'colour' => 'red']],
                "{$path}.settings"],
            [['type' => 'page', 'name' => 'P', 'settings' => ['content' => '<p>A</p>'], 'questions' => [
                ['type' => 'truefalse', 'text' => 'Q', 'correct' => true]]], "{$path}.questions"],
            [['type' => 'label', 'intro' => '<p>A</p>', 'settings' => ['content' => '<p>A</p>']], "{$path}.intro"],
            [['type' => 'page', 'name' => 'P', 'settings' => ['content' => '<p>A</p>'], 'addons' => ['forumia' => []]],
                "{$path}.addons.forumia"],
            [['type' => 'page', 'name' => 'P', 'settings' => ['content' => '<p>A</p>'], 'completion' => ['mode' => 'auto']],
                "{$path}.completion"],
            [['type' => 'url', 'name' => 'U', 'settings' => ['external_url' => 'javascript:alert(1)//x']], "{$path}.settings"],
            [['type' => 'book', 'name' => 'B', 'settings' => ['chapters' => [['title' => ' ', 'content' => '<p>x</p>']]]],
                "{$path}.settings.chapters[0].title"],
            [['type' => 'choice', 'name' => 'C', 'settings' => ['options' => [['text' => 'A'], ['text' => 'B']],
                'open' => '2027-03-02T00:00:00Z', 'close' => '2027-03-01T00:00:00Z']], "{$path}.settings.close"],
            [['type' => 'forum', 'name' => 'F', 'settings' => ['due_date' => '2027-03-02']], "{$path}.settings.due_date"],
            [['type' => 'page', 'name' => 'P', 'colour' => 'red', 'settings' => ['content' => '<p>A</p>']], $path],
        ];
        foreach ($cases as $index => [$activity, $expected]) {
            try {
                activity_service::validate($activity, $this->course, [], $path);
                $this->fail("Case {$index} passed.");
            } catch (tool_exception $e) {
                $this->assertSame('validation_error', $e->error_code(), "Case {$index}");
                $this->assertStringContainsString($expected, $e->getMessage(), "Case {$index}: {$e->getMessage()}");
            }
        }
        // A label needs no name; the same activity at the top level is named without a prefix.
        activity_service::validate(['type' => 'label', 'settings' => ['content' => '<p>Hello</p>']], $this->course, [], '');
        try {
            activity_service::validate(['type' => 'page', 'name' => 'P'], $this->course, [], '');
            $this->fail('A page without content passed.');
        } catch (tool_exception $e) {
            $this->assertStringStartsWith('settings', $e->getMessage());
        }
        // Completion needs completion tracking in the course.
        $off = $this->getDataGenerator()->create_course(['enablecompletion' => 0]);
        $this->expectException(tool_exception::class);
        activity_service::validate(['type' => 'page', 'name' => 'P', 'settings' => ['content' => '<p>A</p>'],
            'completion' => ['mode' => 'auto', 'view' => true]], $off, [], '');
    }

    public function test_creates_page_url_and_label_with_provenance(): void {
        global $DB;
        $page = activity_service::create($this->course, 1, [
            'type' => 'page', 'name' => 'Welcome', 'intro' => '<p>Intro</p>', 'show_intro' => true,
            'completion' => ['mode' => 'auto', 'view' => true],
            'settings' => ['content' => '<p>Hello <script>alert(1)</script>world</p>', 'display_description' => true],
        ], [], (int) $this->admin->id, 7, 'create_activity');
        $this->assertSame('page', $page->modname);
        $this->assertSame(1, (int) $page->sectionnum);
        $this->assertEquals(COMPLETION_TRACKING_AUTOMATIC, $page->completion);
        $this->assertEquals(1, $page->completionview);
        $this->assertEquals(1, $page->showdescription);
        $record = $DB->get_record('page', ['id' => $page->instance]);
        $this->assertStringNotContainsString('<script', $record->content);
        $this->assertStringContainsString('world', $record->content);
        $this->assertTrue(provenance::is_built(provenance::ACTIVITY, (int) $page->id));
        $this->assertSame(7, (int) $DB->get_field(provenance::TABLE, 'actionid', ['objectid' => $page->id]));
        $this->assertTrue((new local\build\type\page())->current($page)['display_description']);

        $url = activity_service::create($this->course, 1, [
            'type' => 'url', 'name' => 'Docs', 'settings' => ['external_url' => 'https://example.org/a?b=1', 'display' => 'open'],
        ], [], (int) $this->admin->id, null, 'create_activity');
        $this->assertSame('https://example.org/a?b=1', $DB->get_field('url', 'externalurl', ['id' => $url->instance]));
        $this->assertSame(
            ['external_url' => 'https://example.org/a?b=1', 'display' => 'open'],
            (new local\build\type\url())->current($url)
        );

        $label = activity_service::create($this->course, 2, [
            'type' => 'label', 'settings' => ['content' => '<p>Read this first</p>'],
        ], [], (int) $this->admin->id, null, 'create_activity');
        $this->assertSame('Read this first', $label->name);
        // The name follows the content when it came from it.
        $label = activity_service::update($this->course, $label, ['settings' => ['content' => '<p>New text</p>']], []);
        $this->assertSame('New text', $label->name);
        $this->assertFalse(activity_service::type_for('label')->has_user_data($label));
    }

    public function test_update_changes_only_what_is_sent_and_moves(): void {
        global $DB;
        $page = activity_service::create($this->course, 1, [
            'type' => 'page', 'name' => 'One', 'settings' => ['content' => '<p>First</p>'],
        ], [], (int) $this->admin->id, null, 'create_activity');
        $other = activity_service::create($this->course, 2, [
            'type' => 'page', 'name' => 'Two', 'settings' => ['content' => '<p>Second</p>'],
        ], [], (int) $this->admin->id, null, 'create_activity');
        $changes = ['name' => 'Renamed', 'visible' => false];
        activity_service::validate($changes, $this->course, [], '', true, $page);
        $page = activity_service::update($this->course, $page, $changes, []);
        $this->assertSame('Renamed', $page->name);
        $this->assertEquals(0, $page->visible);
        $this->assertStringContainsString('First', $DB->get_field('page', 'content', ['id' => $page->instance]));

        // Into section 2, before the page that is there.
        $page = activity_service::update($this->course, $page, ['section_number' => 2, 'position' => 0], []);
        $this->assertSame(2, (int) $page->sectionnum);
        $sequence = array_map('intval', get_fast_modinfo($this->course->id)->sections[2]);
        $this->assertSame([(int) $page->id, (int) $other->id], $sequence);

        // Settings change without touching the rest.
        $page = activity_service::update($this->course, $page, ['settings' => ['content' => '<p>Changed</p>']], []);
        $this->assertStringContainsString('Changed', $DB->get_field('page', 'content', ['id' => $page->instance]));
        $this->assertSame('Renamed', $page->name);
    }

    public function test_book_chapters_are_added_and_never_replaced(): void {
        global $DB;
        $book = activity_service::create($this->course, 1, [
            'type' => 'book', 'name' => 'Manual', 'settings' => ['numbering' => 'numbers', 'chapters' => [
                ['title' => 'Intro', 'content' => '<p>a</p>'],
                ['title' => 'Detail', 'content' => '<p>b</p>', 'subchapter' => true],
            ]],
        ], [], (int) $this->admin->id, null, 'create_activity');
        $this->assertSame(2, $DB->count_records('book_chapters', ['bookid' => $book->instance]));
        $book = activity_service::update($this->course, $book, ['settings' => ['chapters' => [
            ['title' => 'More', 'content' => '<p>c</p>'],
        ]]], []);
        $current = (new local\build\type\book())->current($book);
        $this->assertSame(['Intro', 'Detail', 'More'], array_column($current['chapters'], 'title'));
        $this->assertSame([false, true, false], array_column($current['chapters'], 'subchapter'));
        $this->assertFalse(activity_service::type_for('book')->has_user_data($book));
    }

    public function test_forum_and_choice_user_data(): void {
        global $DB;
        $forum = activity_service::create($this->course, 1, [
            'type' => 'forum', 'name' => 'Debate', 'intro' => '<p>Discuss</p>',
            'completion' => ['mode' => 'auto'],
            'settings' => ['forum_type' => 'single', 'completion_posts' => 2, 'grade' => 10],
        ], [], (int) $this->admin->id, null, 'create_activity');
        $record = $DB->get_record('forum', ['id' => $forum->instance]);
        $this->assertSame('single', $record->type);
        $this->assertEquals(2, $record->completionposts);
        $this->assertEquals(10, $record->grade_forum);
        $type = activity_service::type_for('forum');
        // The opening post of a single forum is not data of users.
        $this->assertFalse($type->has_user_data($forum));
        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $discussion = $DB->get_record('forum_discussions', ['forum' => $forum->instance]);
        $this->getDataGenerator()->get_plugin_generator('mod_forum')->create_post([
            'discussion' => $discussion->id, 'parent' => $discussion->firstpost, 'userid' => $student->id,
        ]);
        $this->assertTrue($type->has_user_data($forum));

        $choice = activity_service::create($this->course, 1, [
            'type' => 'choice', 'name' => 'Pick',
            'settings' => ['options' => [['text' => 'A', 'limit' => 3], ['text' => 'B']], 'show_results' => 'after_answer'],
        ], [], (int) $this->admin->id, null, 'create_activity');
        $options = $DB->get_records('choice_options', ['choiceid' => $choice->instance], 'id ASC');
        $this->assertCount(2, $options);
        $this->assertEquals(1, $DB->get_field('choice', 'limitanswers', ['id' => $choice->instance]));
        // While nobody answered, the options can be replaced.
        $choice = activity_service::update($this->course, $choice, ['settings' => ['options' => [['text' => 'X'],
            ['text' => 'Y'], ['text' => 'Z']]]], []);
        $this->assertSame(['X', 'Y', 'Z'], array_column((new local\build\type\choice())->current($choice)['options'], 'text'));
        // An update of something else keeps the options.
        $choice = activity_service::update($this->course, $choice, ['name' => 'Pick one'], []);
        $this->assertCount(3, $DB->get_records('choice_options', ['choiceid' => $choice->instance]));
        $option = $DB->get_records('choice_options', ['choiceid' => $choice->instance], 'id ASC', 'id', 0, 1);
        $DB->insert_record('choice_answers', ['choiceid' => $choice->instance, 'userid' => $student->id,
            'optionid' => (int) array_key_first($option), 'timemodified' => time()]);
        $this->assertTrue(activity_service::type_for('choice')->has_user_data($choice));
        try {
            activity_service::update(
                $this->course,
                $choice,
                ['settings' => ['options' => [['text' => 'A'], ['text' => 'B']]]],
                []
            );
            $this->fail('Options of an answered choice were replaced.');
        } catch (tool_exception $e) {
            $this->assertSame('conflict', $e->error_code());
        }
    }

    public function test_completion_rules_need_automatic_completion(): void {
        $this->expectException(tool_exception::class);
        $this->expectExceptionMessageMatches('/settings/');
        activity_service::create($this->course, 1, [
            'type' => 'forum', 'name' => 'F', 'settings' => ['completion_posts' => 2],
        ], [], (int) $this->admin->id, null, 'create_activity');
    }

    public function test_subsection_holds_its_activities(): void {
        if (type_registry::get('subsection') === null) {
            $this->markTestSkipped('Subsections are offered from Moodle 5.0 with the module enabled.');
        }
        $activity = [
            'type' => 'subsection', 'name' => 'Lesson 1', 'activities' => [
                ['ref' => 'p1', 'type' => 'page', 'name' => 'Read', 'completion' => ['mode' => 'manual'],
                    'settings' => ['content' => '<p>a</p>']],
                ['type' => 'choice', 'name' => 'Poll', 'availability' => ['after_completion_of' => ['p1']],
                    'settings' => ['options' => [['text' => 'A'], ['text' => 'B']]]],
            ],
        ];
        activity_service::validate($activity, $this->course, [], 'sections[0].activities[0]');
        $cm = activity_service::create($this->course, 1, $activity, [], (int) $this->admin->id, null, 'apply_course_plan');
        $section = activity_service::subsection_section($cm);
        $this->assertNotNull($section);
        $children = array_map('intval', get_fast_modinfo($this->course->id)->sections[$section->section]);
        $this->assertCount(2, $children);
        $this->assertSame($children[0], activity_service::created_refs()['p1']);
        foreach ($children as $cmid) {
            $this->assertTrue(provenance::is_built(provenance::ACTIVITY, $cmid));
        }
        $type = activity_service::type_for('subsection');
        $this->assertFalse($type->has_user_data($cm));

        // A subsection never goes inside another.
        try {
            activity_service::section_for($this->course, (int) $section->section, 'subsection', 'section_number');
            $this->fail('A subsection was accepted inside a subsection.');
        } catch (tool_exception $e) {
            $this->assertStringStartsWith('section_number', $e->getMessage());
        }
        $nested = $activity;
        $nested['activities'][] = ['type' => 'subsection', 'name' => 'Inner'];
        $this->expectException(tool_exception::class);
        activity_service::validate($nested, $this->course, [], '');
    }

    public function test_a_student_cannot_create(): void {
        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->setUser($student);
        $this->expectException(\required_capability_exception::class);
        activity_service::create(
            $this->course,
            1,
            ['type' => 'page', 'name' => 'P', 'settings' => ['content' => '<p>a</p>']],
            [],
            (int) $student->id,
            null,
            'create_activity'
        );
    }

    public function test_tool_definitions(): void {
        $this->assertSame(create_activity::class, tool_registry::get('create_activity'));
        $this->assertSame(update_activity::class, tool_registry::get('update_activity'));
        $this->assertSame(list_activity_types::class, tool_registry::get('list_activity_types'));
        foreach ([create_activity::class, update_activity::class, list_activity_types::class] as $class) {
            $this->assertSame('build', $class::endpoint());
            $definition = $class::definition();
            $json = json_encode($definition->input_schema());
            $this->assertStringNotContainsString('"uri"', $json);
            foreach (array_keys($definition->properties) as $property) {
                $this->assertDoesNotMatchRegularExpression('/url|html|file/', $property);
            }
        }
        $this->assertSame('build.write', create_activity::requirement()->scope);
        $this->assertSame('confirm', update_activity::requirement()->approval);
        $this->assertSame('build.read', list_activity_types::requirement()->scope);
    }
}
