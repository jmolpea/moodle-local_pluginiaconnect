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

use local_pluginiaconnect\extension\activity_type;
use local_pluginiaconnect\local\build\type\assign;
use local_pluginiaconnect\local\build\type\feedback;
use local_pluginiaconnect\local\build\type\glossary;
use local_pluginiaconnect\local\build\type\lesson;
use local_pluginiaconnect\local\build\type\quiz;
use local_pluginiaconnect\local\build\type\workshop;
use local_pluginiaconnect\local\tool\tool_exception;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/course/modlib.php');

#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\build\type\assign::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\build\type\quiz::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\build\type\feedback::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\build\type\glossary::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\build\type\lesson::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\build\type\workshop::class)]
/**
 * Core activity types assign, quiz, feedback, glossary, lesson and workshop of the course-building connection
 * (amendment 4, section 3.2): closed schemas, creation through add_moduleinfo(), partial updates through
 * update_moduleinfo() that keep every field not sent, child content, and user data.
 *
 * The module data is built here as activity_service builds it, so the types are tested on their own.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_pluginiaconnect\local\build\type\assign
 * @covers     \local_pluginiaconnect\local\build\type\quiz
 * @covers     \local_pluginiaconnect\local\build\type\feedback
 * @covers     \local_pluginiaconnect\local\build\type\glossary
 * @covers     \local_pluginiaconnect\local\build\type\lesson
 * @covers     \local_pluginiaconnect\local\build\type\workshop
 */
final class build_core_types_test extends \advanced_testcase {
    /** @var string[] Type classes under test. */
    private const TYPES = [assign::class, quiz::class, feedback::class, glossary::class, lesson::class, workshop::class];

    /**
     * Every schema is closed: objects without extra members, bounded strings and lists, a description per setting, and
     * no 'uri' format anywhere.
     */
    public function test_schemas_are_closed(): void {
        foreach (self::TYPES as $class) {
            $schema = $class::settings_schema();
            $this->assertSame('object', $schema['type'], $class);
            $this->assertFalse($schema['additionalProperties'], $class);
            foreach ($schema['properties'] as $name => $property) {
                $this->assertNotEmpty($property['description'] ?? '', "{$class} {$name}");
            }
            $this->check_closed($schema, $class);
            foreach ($class::required_settings() as $name) {
                $this->assertArrayHasKey($name, $schema['properties'], $class);
            }
            $this->assertNotEmpty($class::title());
            $this->assertNotEmpty($class::purpose());
            $this->assertTrue(is_subclass_of($class, activity_type::class));
            $this->assertSame((new \ReflectionClass($class))->getShortName(), $class::modname());
        }
        $this->assertTrue(quiz::takes_questions());
        $this->assertFalse(assign::takes_questions());
    }

    /**
     * An assignment is created with its submission and feedback plugins, and an update of one date keeps them all.
     */
    public function test_assign_create_and_partial_update(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();

        $settings = [
            'allow_submissions_from' => '2027-03-01T09:00:00+01:00', 'due_date' => '2027-03-15T23:59:00+01:00',
            'online_text' => true, 'word_limit' => 500, 'file_submissions' => true, 'max_files' => 3,
            'accepted_types' => ['.pdf', '.docx'], 'submission_statement' => true, 'grade' => 50, 'grade_to_pass' => 25,
            'feedback_comments' => true,
        ];
        $cm = $this->create_activity('assign', $settings, $course);
        $record = $DB->get_record('assign', ['id' => $cm->instance]);
        $this->assertEquals(50, $record->grade);
        $this->assertEquals(1, $record->requiresubmissionstatement);

        $type = new assign();
        $current = $type->current($cm);
        $this->assertTrue($current['online_text']);
        $this->assertSame(500, $current['word_limit']);
        $this->assertTrue($current['file_submissions']);
        $this->assertSame(3, $current['max_files']);
        $this->assertSame(['.pdf', '.docx'], $current['accepted_types']);
        $this->assertTrue($current['feedback_comments']);
        $this->assertEquals(25.0, $current['grade_to_pass']);
        $this->assertSame(strtotime('2027-03-15T23:59:00+01:00'), (int) $record->duedate);

        // Only the due date: nothing else goes back to a default.
        $cm = $this->update_activity($cm, ['due_date' => '2027-03-20T23:59:00+01:00'], $course);
        $after = $type->current($cm);
        $this->assertSame(strtotime('2027-03-20T23:59:00+01:00'), (int) $DB->get_field(
            'assign',
            'duedate',
            ['id' => $cm->instance]
        ));
        foreach (
            ['online_text', 'word_limit', 'file_submissions', 'max_files', 'accepted_types', 'feedback_comments',
                'submission_statement', 'grade', 'grade_to_pass'] as $name
        ) {
            $this->assertEquals($current[$name], $after[$name], $name);
        }

        // Turning one submission type off keeps the other.
        $cm = $this->update_activity($cm, ['online_text' => false], $course);
        $after = $type->current($cm);
        $this->assertFalse($after['online_text']);
        $this->assertTrue($after['file_submissions']);

        $this->assertFalse($type->has_user_data($cm));
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $DB->insert_record('assign_submission', (object) ['assignment' => $cm->instance, 'userid' => $student->id,
            'timecreated' => time(), 'timemodified' => time(), 'status' => 'submitted', 'groupid' => 0, 'attemptnumber' => 0,
            'latest' => 1]);
        $this->assertTrue($type->has_user_data($cm));

        // Team submission cannot change any more.
        $this->expect_error('settings.team_submission');
        $this->update_activity($cm, ['team_submission' => true], $course);
    }

    /**
     * The validation of an assignment names the setting.
     */
    public function test_assign_validation(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $type = new assign();
        $cases = [
            'scale_id' => ['grade' => 10, 'scale_id' => 1],
            'accepted_types' => ['accepted_types' => ['.notatype']],
            'due_date' => ['allow_submissions_from' => '2027-03-10T00:00:00Z', 'due_date' => '2027-03-01T00:00:00Z'],
            'grade_to_pass' => ['grade' => 10, 'grade_to_pass' => 20],
        ];
        foreach ($cases as $name => $settings) {
            try {
                $type->validate($settings, $course);
                $moduleinfo = $this->moduleinfo($course, 'assign');
                $type->to_moduleinfo($settings, $moduleinfo, $course, null);
                $this->fail("{$name} accepted");
            } catch (tool_exception $e) {
                $this->assertSame('validation_error', $e->error_code());
                $this->assertStringStartsWith("{$name}:", $e->getMessage());
            }
        }
    }

    /**
     * A quiz keeps its password, review options and overall feedback on an update, and changes its maximum grade the way
     * the quiz editing page does.
     */
    public function test_quiz_create_and_update(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $settings = [
            'open' => '2027-04-01T09:00:00+02:00', 'close' => '2027-04-30T09:00:00+02:00', 'time_limit_minutes' => 30,
            'attempts' => 2, 'grade_method' => 'average', 'grade' => 20, 'grade_to_pass' => 10, 'questions_per_page' => 5,
            'navigation' => 'sequential', 'shuffle_answers' => false,
            'review' => [
                'immediately_after' => ['attempt', 'correctness', 'max_marks', 'marks'],
                // A moment not sent keeps the default of the site; an empty list shows nothing then.
                'later_while_open' => [],
                'after_close' => ['attempt', 'correctness', 'max_marks', 'marks', 'right_answer', 'overall_feedback'],
            ],
        ];
        $cm = $this->create_activity('quiz', $settings, $course);
        $quiz = $DB->get_record('quiz', ['id' => $cm->instance]);
        $this->assertEquals(20, $quiz->grade);
        $this->assertEquals(1800, $quiz->timelimit);
        $this->assertEquals(2, $quiz->grademethod);
        $this->assertSame('sequential', $quiz->navmethod);

        $type = new quiz();
        $current = $type->current($cm);
        $this->assertSame($settings['review']['immediately_after'], $current['review']['immediately_after']);
        $this->assertSame($settings['review']['after_close'], $current['review']['after_close']);
        $this->assertSame([], $current['review']['later_while_open']);
        $this->assertContains('attempt', $current['review']['during']);

        // Stored values the form rebuilds: password and overall feedback.
        $DB->set_field('quiz', 'password', 'secret', ['id' => $quiz->id]);
        $DB->insert_record('quiz_feedback', (object) ['quizid' => $quiz->id, 'feedbacktext' => 'Well done',
            'feedbacktextformat' => FORMAT_HTML, 'mingrade' => 10, 'maxgrade' => 21]);
        $DB->insert_record('quiz_feedback', (object) ['quizid' => $quiz->id, 'feedbacktext' => 'Try again',
            'feedbacktextformat' => FORMAT_HTML, 'mingrade' => 0, 'maxgrade' => 10]);

        $cm = $this->update_activity($cm, ['attempts' => 3], $course);
        $quiz = $DB->get_record('quiz', ['id' => $cm->instance]);
        $this->assertEquals(3, $quiz->attempts);
        $this->assertSame('secret', $quiz->password);
        $this->assertEquals(20, $quiz->grade);
        $this->assertSame($current['review'], $type->current($cm)['review']);
        $feedback = $DB->get_records_menu('quiz_feedback', ['quizid' => $quiz->id], 'mingrade DESC', 'feedbacktext, mingrade');
        $this->assertEquals(['Well done' => 10, 'Try again' => 0], $feedback);

        // The maximum grade changes after the update; overall feedback boundaries are rescaled.
        $cm = $this->update_activity($cm, ['grade' => 40], $course);
        $this->assertEquals(40, $DB->get_field('quiz', 'grade', ['id' => $cm->instance]));
        $after = $DB->get_records_menu('quiz_feedback', ['quizid' => $cm->instance], 'mingrade DESC', 'feedbacktext, mingrade');
        $this->assertEquals(20, $after['Well done']);

        // Review dependencies.
        $this->expect_error('review.after_close');
        $type->validate(['review' => ['after_close' => ['right_answer']]], $course);
    }

    /**
     * Feedback questions are stored with the presentation strings of their item forms, are replaced on an update, and
     * cannot be replaced once there are responses.
     */
    public function test_feedback_items(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $items = [
            ['type' => 'label', 'label' => '<p>About this course</p>'],
            ['type' => 'multichoice', 'label' => 'How clear was it?', 'required' => true,
                'options' => ['Very clear', 'Clear', 'Unclear']],
            ['type' => 'multichoice_multiple', 'label' => 'What did you use?', 'options' => ['Videos', 'Readings']],
            ['type' => 'pagebreak'],
            ['type' => 'numeric', 'label' => 'Hours per week', 'min' => 0, 'max' => 40],
            ['type' => 'textfield', 'label' => 'One word'],
            ['type' => 'textarea', 'label' => 'Comments'],
        ];
        $cm = $this->create_activity('feedback', ['anonymous' => false, 'page_after_submit' => '<p>Thanks</p>',
            'items' => $items], $course);
        $record = $DB->get_record('feedback', ['id' => $cm->instance]);
        $this->assertEquals(2, $record->anonymous);
        $this->assertSame('<p>Thanks</p>', $record->page_after_submit);

        $rows = array_values($DB->get_records('feedback_item', ['feedback' => $cm->instance], 'position'));
        $this->assertCount(7, $rows);
        $this->assertSame('label', $rows[0]->typ);
        $this->assertEquals(0, $rows[0]->hasvalue);
        $this->assertSame('r>>>>>Very clear|Clear|Unclear', $rows[1]->presentation);
        $this->assertEquals(1, $rows[1]->required);
        $this->assertSame('c>>>>>Videos|Readings', $rows[2]->presentation);
        $this->assertSame('pagebreak', $rows[3]->typ);
        $this->assertSame('0|40', $rows[4]->presentation);
        $this->assertSame('30|255', $rows[5]->presentation);
        $this->assertSame('30|5', $rows[6]->presentation);
        $this->assertSame(range(1, 7), array_map('intval', array_column($rows, 'position')));

        $type = new feedback();
        $this->assertSame($items[1]['options'], $type->current($cm)['items'][1]['options']);

        // An update replaces the questions; the page after submitting stays.
        $cm = $this->update_activity($cm, ['items' => [['type' => 'textarea', 'label' => 'Anything else?']]], $course);
        $this->assertSame(1, $DB->count_records('feedback_item', ['feedback' => $cm->instance]));
        $this->assertSame('<p>Thanks</p>', $DB->get_field('feedback', 'page_after_submit', ['id' => $cm->instance]));

        // A pagebreak must be between two items.
        try {
            $type->validate(['items' => [['type' => 'pagebreak'], ['type' => 'textarea', 'label' => 'x']]], $course);
            $this->fail('pagebreak first accepted');
        } catch (tool_exception $e) {
            $this->assertStringStartsWith('items[0]:', $e->getMessage());
        }

        $DB->insert_record('feedback_completed', (object) ['feedback' => $cm->instance, 'userid' => 2,
            'timemodified' => time(), 'random_response' => 0, 'anonymous_response' => 2, 'courseid' => $course->id]);
        $this->assertTrue($type->has_user_data($cm));
        $this->expect_error('settings.items');
        $this->update_activity($cm, ['items' => [['type' => 'textarea', 'label' => 'New']]], $course);
    }

    /**
     * Glossary entries are written by the current user, approved, with their aliases; an update adds entries and refuses
     * a duplicated concept.
     */
    public function test_glossary_entries(): void {
        global $DB, $USER;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $cm = $this->create_activity('glossary', [
            'display_format' => 'encyclopedia', 'allow_comments' => true,
            'entries' => [
                ['concept' => 'Router', 'definition' => '<p>Forwards packets.</p>', 'aliases' => ['Gateway']],
                ['concept' => 'Switch', 'definition' => '<p>Connects devices.</p>'],
            ],
        ], $course);
        $glossary = $DB->get_record('glossary', ['id' => $cm->instance]);
        $this->assertSame('encyclopedia', $glossary->displayformat);
        $this->assertEquals(1, $glossary->allowcomments);
        $entries = $DB->get_records('glossary_entries', ['glossaryid' => $glossary->id], 'concept');
        $this->assertCount(2, $entries);
        foreach ($entries as $entry) {
            $this->assertEquals($USER->id, $entry->userid);
            $this->assertEquals(1, $entry->approved);
            $this->assertEquals(1, $entry->teacherentry);
        }
        $router = $DB->get_record('glossary_entries', ['glossaryid' => $glossary->id, 'concept' => 'Router']);
        $this->assertSame('Gateway', $DB->get_field('glossary_alias', 'alias', ['entryid' => $router->id]));

        $type = new glossary();
        $this->assertFalse($type->has_user_data($cm));
        $cm = $this->update_activity(
            $cm,
            ['entries' => [['concept' => 'Hub', 'definition' => '<p>Repeats.</p>']]],
            $course
        );
        $this->assertSame(3, $DB->count_records('glossary_entries', ['glossaryid' => $glossary->id]));
        $this->assertSame('encyclopedia', $DB->get_field('glossary', 'displayformat', ['id' => $glossary->id]));

        $this->expect_error('settings.entries[0].concept');
        $this->update_activity($cm, ['entries' => [['concept' => 'router', 'definition' => '<p>Again.</p>']]], $course);
    }

    /**
     * Lesson content pages are created in order, with buttons that jump to the next page, the end or another page by its
     * reference.
     */
    public function test_lesson_pages(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $cm = $this->create_activity('lesson', [
            'time_limit_minutes' => 20, 'retake' => true, 'grade' => 10,
            'pages' => [
                ['ref' => 'intro', 'title' => 'Welcome', 'content' => '<p>Start here.</p>', 'buttons' => [
                    ['label' => 'Learn more', 'jump' => 'next'], ['label' => 'Skip to summary', 'jump' => 'summary'],
                ]],
                ['title' => 'Details', 'content' => '<p>The details.</p>'],
                ['ref' => 'summary', 'title' => 'Summary', 'content' => '<p>Summary.</p>', 'buttons' => [
                    ['label' => 'Back', 'jump' => 'previous'], ['label' => 'Finish', 'jump' => 'end'],
                ]],
            ],
        ], $course);
        $lesson = $DB->get_record('lesson', ['id' => $cm->instance]);
        $this->assertEquals(1200, $lesson->timelimit);
        $this->assertEquals(1, $lesson->retake);
        $this->assertEquals(10, $lesson->grade);

        $pages = $DB->get_records('lesson_pages', ['lessonid' => $lesson->id], 'id');
        $this->assertCount(3, $pages);
        [$welcome, $details, $summary] = array_values($pages);
        $this->assertEquals(20, $welcome->qtype);
        $this->assertEquals(0, $welcome->prevpageid);
        $this->assertEquals($details->id, $welcome->nextpageid);
        $this->assertEquals($summary->id, $details->nextpageid);

        $jumps = $DB->get_records_menu('lesson_answers', ['pageid' => $welcome->id], 'id', 'answer, jumpto');
        $this->assertEquals(['Learn more' => -1, 'Skip to summary' => $summary->id], $jumps);
        $jumps = $DB->get_records_menu('lesson_answers', ['pageid' => $summary->id], 'id', 'answer, jumpto');
        $this->assertEquals(['Back' => -40, 'Finish' => -9], $jumps);
        $this->assertSame(1, $DB->count_records('lesson_answers', ['pageid' => $details->id]));

        $type = new lesson();
        $current = $type->current($cm);
        $this->assertCount(3, $current['pages']);
        $this->assertSame('page-' . $summary->id, $current['pages'][0]['buttons'][1]['jump']);

        // A partial update keeps the pages and the settings not sent.
        $cm = $this->update_activity($cm, ['time_limit_minutes' => 0], $course);
        $this->assertSame(3, $DB->count_records('lesson_pages', ['lessonid' => $lesson->id]));
        $this->assertEquals(1, $DB->get_field('lesson', 'retake', ['id' => $lesson->id]));

        // Unknown jump target.
        $this->expect_error('pages[0].buttons[0].jump');
        $type->validate(['pages' => [['title' => 'A', 'content' => '<p>A</p>', 'buttons' => [
            ['label' => 'Go', 'jump' => 'nowhere']]]]], $course);
    }

    /**
     * A workshop is created with its instructions and phases, and a partial update keeps them.
     */
    public function test_workshop(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $cm = $this->create_activity('workshop', [
            'instructions_submission' => '<p>Upload your essay.</p>', 'instructions_assessment' => '<p>Be fair.</p>',
            'grade' => 70, 'grading_grade' => 30, 'strategy' => 'rubric',
            'submission_start' => '2027-05-01T00:00:00Z', 'submission_end' => '2027-05-10T00:00:00Z',
            'assessment_start' => '2027-05-11T00:00:00Z', 'assessment_end' => '2027-05-20T00:00:00Z',
        ], $course);
        $record = $DB->get_record('workshop', ['id' => $cm->instance]);
        $this->assertSame('<p>Upload your essay.</p>', $record->instructauthors);
        $this->assertEquals(70, $record->grade);
        $this->assertEquals(30, $record->gradinggrade);
        $this->assertSame('rubric', $record->strategy);
        $this->assertEquals(10, $record->phase);

        $cm = $this->update_activity($cm, ['grade' => 60], $course);
        $record = $DB->get_record('workshop', ['id' => $cm->instance]);
        $this->assertEquals(60, $record->grade);
        $this->assertSame('<p>Upload your essay.</p>', $record->instructauthors);
        $this->assertSame('<p>Be fair.</p>', $record->instructreviewers);
        $this->assertSame('rubric', $record->strategy);
        $this->assertEquals(strtotime('2027-05-10T00:00:00Z'), $record->submissionend);

        $type = new workshop();
        $this->assertFalse($type->has_user_data($cm));
        $this->expect_error('assessment_start');
        $this->update_activity($cm, ['assessment_start' => '2027-05-05T00:00:00Z', 'assessment_end' => ''], $course);
    }

    /**
     * A completion rule of a type needs automatic completion.
     */
    public function test_completion_rule_needs_automatic_completion(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course(['enablecompletion' => 1]);
        $rules = [
            assign::class => ['completion_submit' => true],
            feedback::class => ['completion_submit' => true],
            glossary::class => ['completion_entries' => 2],
            lesson::class => ['completion_end_reached' => true],
            quiz::class => ['completion_min_attempts' => 1],
        ];
        foreach ($rules as $class => $settings) {
            $type = new $class();
            $moduleinfo = $this->moduleinfo($course, $class::modname());
            $moduleinfo->completion = 1;
            try {
                $type->to_moduleinfo($settings, $moduleinfo, $course, null);
                $this->fail("{$class} accepted a completion rule with manual completion");
            } catch (tool_exception $e) {
                $this->assertSame('validation_error', $e->error_code());
            }
            $moduleinfo = $this->moduleinfo($course, $class::modname());
            $moduleinfo->completion = 2;
            $type->to_moduleinfo($settings, $moduleinfo, $course, null);
        }
    }

    /**
     * Checks recursively that a schema is closed.
     *
     * @param array $schema Schema.
     * @param string $path Where, for messages.
     */
    private function check_closed(array $schema, string $path): void {
        $this->assertNotSame('uri', $schema['format'] ?? null, $path);
        switch ($schema['type'] ?? '') {
            case 'object':
                $this->assertArrayHasKey('additionalProperties', $schema, $path);
                $this->assertFalse($schema['additionalProperties'], $path);
                foreach ($schema['properties'] as $name => $property) {
                    $this->check_closed($property, "{$path}.{$name}");
                }
                break;
            case 'array':
                $this->assertArrayHasKey('maxItems', $schema, $path);
                $this->check_closed($schema['items'], "{$path}[]");
                break;
            case 'string':
                $this->assertTrue(isset($schema['maxLength']) || isset($schema['enum']), $path);
                break;
            case 'integer':
            case 'number':
                $this->assertArrayHasKey('minimum', $schema, $path);
                $this->assertArrayHasKey('maximum', $schema, $path);
                break;
            case 'boolean':
                break;
            default:
                $this->fail("{$path} has no known type");
        }
    }

    /**
     * Module data as activity_service builds it for a new activity.
     *
     * @param \stdClass $course Course.
     * @param string $modname Module name.
     * @return \stdClass
     */
    private function moduleinfo(\stdClass $course, string $modname): \stdClass {
        global $DB;
        return (object) [
            'course' => $course->id, 'section' => 1, 'modulename' => $modname,
            'module' => (int) $DB->get_field('modules', 'id', ['name' => $modname], MUST_EXIST),
            'name' => 'Test ' . $modname, 'introeditor' => ['text' => '<p>Intro</p>', 'format' => FORMAT_HTML, 'itemid' => 0],
            'showdescription' => 0, 'visible' => 1, 'visibleoncoursepage' => 1, 'cmidnumber' => '', 'groupmode' => 0,
            'groupingid' => 0,
        ];
    }

    /**
     * Creates an activity of a type as create_activity does.
     *
     * @param string $modname Module name.
     * @param array $settings Settings.
     * @param \stdClass $course Course.
     * @return \cm_info
     */
    private function create_activity(string $modname, array $settings, \stdClass $course): \cm_info {
        $class = 'local_pluginiaconnect\\local\\build\\type\\' . $modname;
        /** @var activity_type $type */
        $type = new $class();
        $type->validate($settings, $course);
        $moduleinfo = $this->moduleinfo($course, $modname);
        $type->to_moduleinfo($settings, $moduleinfo, $course, null);
        $moduleinfo = add_moduleinfo($moduleinfo, $course);
        $cm = get_fast_modinfo($course->id)->get_cm((int) $moduleinfo->coursemodule);
        $type->after_save($settings, $cm, true);
        return get_fast_modinfo($course->id)->get_cm($cm->id);
    }

    /**
     * Updates an activity with only the settings sent, as update_activity does.
     *
     * @param \cm_info $cm Module.
     * @param array $settings Settings.
     * @param \stdClass $course Course.
     * @return \cm_info
     */
    private function update_activity(\cm_info $cm, array $settings, \stdClass $course): \cm_info {
        global $DB;
        $class = 'local_pluginiaconnect\\local\\build\\type\\' . $cm->modname;
        /** @var activity_type $type */
        $type = new $class();
        $type->validate($settings, $course);
        // As activity_service::update(): the data of the module form, then the fields of the type.
        $cmrecord = get_coursemodule_from_id('', $cm->id, 0, false, MUST_EXIST);
        [$cmrecord, , , $moduleinfo] = get_moduleinfo_data($cmrecord, $course);
        foreach (array_keys(get_object_vars($moduleinfo)) as $field) {
            if (preg_match('/^gradepass(_[a-z0-9_]+)?$/', $field) && $moduleinfo->$field !== null && $moduleinfo->$field !== '') {
                $moduleinfo->$field = unformat_float((string) $moduleinfo->$field);
            }
        }
        $type->to_moduleinfo($settings, $moduleinfo, $course, $cm);
        update_moduleinfo($cmrecord, $moduleinfo, $course);
        $cm = get_fast_modinfo($course->id)->get_cm($cm->id);
        $type->after_save($settings, $cm, false);
        return get_fast_modinfo($course->id)->get_cm($cm->id);
    }

    /**
     * Expects a tool error whose message starts with a path.
     *
     * @param string $path Path at the start of the message.
     */
    private function expect_error(string $path): void {
        $this->expectException(tool_exception::class);
        $this->expectExceptionMessageMatches('/^' . preg_quote($path, '/') . ':/');
    }
}
