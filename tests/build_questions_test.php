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

use local_pluginiaconnect\local\build\limits;
use local_pluginiaconnect\local\build\question_service;
use local_pluginiaconnect\local\mcp\call_pipeline;
use local_pluginiaconnect\local\policy\scope;
use local_pluginiaconnect\local\tool\build\add_quiz_questions;
use local_pluginiaconnect\local\tool\tool_exception;
use local_pluginiaconnect\local\urls;
use local_pluginiaconnect\local\user_session;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/local/pluginiaconnect/tests/fixtures/mcp_fixture.php');

#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\build\question_service::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\build\add_quiz_questions::class)]
/**
 * Amendment 4, section 3.4: quiz questions written by the assistant (question_service and the tool add_quiz_questions).
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_pluginiaconnect\local\build\question_service
 * @covers     \local_pluginiaconnect\local\tool\build\add_quiz_questions
 */
final class build_questions_test extends \advanced_testcase {
    /** @var \stdClass Course. */
    private \stdClass $course;
    /** @var \stdClass Editing teacher of the course. */
    private \stdClass $teacher;
    /** @var \stdClass Student of the course. */
    private \stdClass $student;
    /** @var \stdClass Quiz record, with cmid. */
    private \stdClass $quiz;

    /**
     * A course with an editing teacher, a student and an empty quiz.
     */
    protected function setUp(): void {
        global $CFG;
        parent::setUp();
        $this->resetAfterTest();
        require_once($CFG->dirroot . '/mod/quiz/locallib.php');
        $generator = $this->getDataGenerator();
        $this->course = $generator->create_course(['fullname' => 'Networks 101']);
        $this->teacher = $generator->create_and_enrol($this->course, 'editingteacher');
        $this->student = $generator->create_and_enrol($this->course, 'student');
        $this->quiz = $generator->create_module('quiz', [
            'course' => $this->course->id, 'name' => 'Unit 1 quiz', 'questionsperpage' => 0, 'grade' => 10,
            'sumgrades' => 0,
        ]);
    }

    /**
     * The quiz as the service receives it.
     *
     * @return \cm_info
     */
    private function cm(): \cm_info {
        return get_fast_modinfo($this->course->id)->get_cm($this->quiz->cmid);
    }

    /**
     * One question of every type.
     *
     * @return array
     */
    private static function sample(): array {
        return [
            [
                'type' => 'multichoice', 'name' => 'Layers', 'text' => '<p>Which layer routes packets?</p>',
                'default_mark' => 2, 'general_feedback' => '<p>IP works at the network layer.</p>',
                'answers' => [
                    ['text' => 'Network', 'fraction' => 1, 'feedback' => '<p>Right.</p>'],
                    ['text' => 'Physical', 'fraction' => 0],
                    ['text' => 'Session', 'fraction' => -0.5],
                ],
            ],
            [
                'type' => 'multichoice', 'single' => false, 'shuffle' => false,
                'text' => '<p>Which of these are private address ranges?</p>',
                'answers' => [
                    ['text' => '10.0.0.0/8', 'fraction' => 0.33],
                    ['text' => '172.16.0.0/12', 'fraction' => 0.3333333],
                    ['text' => '192.168.0.0/16', 'fraction' => 0.333],
                    ['text' => '8.8.8.0/24', 'fraction' => -1],
                ],
            ],
            [
                'type' => 'truefalse', 'text' => '<p>TCP is connection oriented.</p>', 'correct' => true,
                'feedback_true' => '<p>Yes.</p>', 'feedback_false' => '<p>No, it is.</p>',
            ],
            [
                'type' => 'shortanswer', 'text' => '<p>Protocol that resolves names?</p>', 'case_sensitive' => false,
                'answers' => [['text' => 'DNS', 'fraction' => 1], ['text' => 'Domain*', 'fraction' => 0.5]],
            ],
            [
                'type' => 'numerical', 'text' => '<p>Bits in an IPv4 address?</p>', 'page' => 2,
                'answers' => [['value' => 32, 'fraction' => 1], ['value' => 3.14, 'tolerance' => 0.01, 'fraction' => 0]],
            ],
            [
                'type' => 'match', 'text' => '<p>Match each port.</p>',
                'pairs' => [['question' => '<p>HTTP</p>', 'answer' => '80'], ['question' => '<p>HTTPS</p>', 'answer' => '443']],
                'distractors' => ['21'],
            ],
            [
                'type' => 'essay', 'text' => '<p>Explain NAT.</p>', 'default_mark' => 5, 'response_format' => 'plain',
                'min_words' => 50, 'max_words' => 300, 'grader_info' => '<p>Look for address translation.</p>',
            ],
            ['type' => 'description', 'text' => '<p>The next questions are about routing.</p><script>alert(1)</script>'],
        ];
    }

    /**
     * Category the question is kept in.
     *
     * @param int $questionid Question id.
     * @return \stdClass
     */
    private function category_of(int $questionid): \stdClass {
        global $DB;
        return $DB->get_record_sql(
            "SELECT qc.*
               FROM {question_categories} qc
               JOIN {question_bank_entries} qbe ON qbe.questioncategoryid = qc.id
               JOIN {question_versions} qv ON qv.questionbankentryid = qbe.id
              WHERE qv.questionid = ?",
            [$questionid],
            MUST_EXIST
        );
    }

    /**
     * The schema has no oneOf, no format and closed answer objects; the tool takes no top-level name that the
     * course-building connection forbids.
     */
    public function test_schema(): void {
        $schema = question_service::schema();
        $this->assertSame('array', $schema['type']);
        $this->assertSame(limits::MAX_QUESTIONS, $schema['maxItems']);
        $this->assertSame(question_service::TYPES, $schema['items']['properties']['type']['enum']);
        $json = json_encode($schema);
        $this->assertStringNotContainsString('"format"', $json);
        $this->assertStringNotContainsString('oneOf', $json);
        $definition = add_quiz_questions::definition();
        foreach (array_keys($definition->properties) as $name) {
            $this->assertDoesNotMatchRegularExpression('/url|html|file/', $name);
        }
        $this->assertStringNotContainsString('"format"', json_encode($definition->input_schema()));
        $this->assertSame('build', add_quiz_questions::endpoint());
        $this->assertSame('build.write', add_quiz_questions::requirement()->scope);
    }

    /**
     * One question of every type passes, and the summary counts them without repeating their texts.
     */
    public function test_validate_and_describe(): void {
        question_service::validate(self::sample(), 'questions');
        $lines = question_service::describe(self::sample());
        $text = implode(' ', $lines);
        $this->assertStringContainsString('8 questions:', $text);
        $this->assertStringContainsString('1 multiple choice (one answer)', $text);
        $this->assertStringContainsString('1 multiple choice (several answers)', $text);
        $this->assertStringContainsString('1 matching', $text);
        $this->assertStringContainsString('1 description (text only, no marks)', $text);
        // 2 + 1 + 1 + 1 + 1 + 1 + 5; the description has no marks.
        $this->assertStringContainsString('Total marks: 12.', $text);
        $this->assertStringContainsString('On quiz pages: 2.', $text);
        $this->assertStringNotContainsString('routes packets', $text);
    }

    /**
     * Invalid questions and the path the error names.
     *
     * @return array
     */
    public static function invalid_provider(): array {
        $mc = static fn(array $answers, bool $single = true): array => [
            'type' => 'multichoice', 'text' => 'Q', 'single' => $single, 'answers' => $answers,
        ];
        return [
            'empty list' => [[], 'questions:'],
            'unknown type' => [[['type' => 'cloze', 'text' => 'Q']], 'questions[0].type'],
            'missing text' => [[['type' => 'truefalse', 'correct' => true]], 'questions[0].text'],
            'empty text' => [[['type' => 'truefalse', 'text' => '<p> </p>', 'correct' => true]], 'questions[0].text'],
            'field of another type' => [
                [['type' => 'truefalse', 'text' => 'Q', 'correct' => true, 'answers' => []]],
                "questions[0]: the field 'answers'",
            ],
            'missing answers' => [[['type' => 'multichoice', 'text' => 'Q']], 'questions[0].answers'],
            'one answer only' => [[$mc([['text' => 'A', 'fraction' => 1]])], 'questions[0].answers'],
            'single without full mark' => [
                [$mc([['text' => 'A', 'fraction' => 0.5], ['text' => 'B', 'fraction' => 0]])],
                'questions[0].answers: a single-answer question needs one answer with fraction 1',
            ],
            'several not adding up' => [
                [$mc([['text' => 'A', 'fraction' => 0.5], ['text' => 'B', 'fraction' => 0.25]], false)],
                'questions[0].answers: the positive fractions',
            ],
            'grade not offered' => [
                [$mc([['text' => 'A', 'fraction' => 1], ['text' => 'B', 'fraction' => 0.37]])],
                'questions[0].answers[1].fraction',
            ],
            'empty answer' => [
                [$mc([['text' => 'A', 'fraction' => 1], ['text' => ' ', 'fraction' => 0]])],
                'questions[0].answers[1].text',
            ],
            'answer field of numerical' => [
                [$mc([['text' => 'A', 'fraction' => 1], ['value' => 3, 'fraction' => 0]])],
                "questions[0].answers[1]: the field 'value'",
            ],
            'negative grade in short answer' => [
                [['type' => 'shortanswer', 'text' => 'Q', 'answers' => [['text' => 'A', 'fraction' => 1],
                    ['text' => 'B', 'fraction' => -0.5]]]],
                'questions[0].answers[1].fraction',
            ],
            'short answer without full mark' => [
                [['type' => 'shortanswer', 'text' => 'Q', 'answers' => [['text' => 'A', 'fraction' => 0.5]]]],
                'questions[0].answers: one answer needs fraction 1',
            ],
            'short answer too long' => [
                [['type' => 'shortanswer', 'text' => 'Q', 'answers' => [['text' => str_repeat('a', 256), 'fraction' => 1]]]],
                'questions[0].answers[0].text',
            ],
            'numerical without value' => [
                [['type' => 'numerical', 'text' => 'Q', 'answers' => [['fraction' => 1]]]],
                'questions[0].answers[0].value',
            ],
            'numerical negative tolerance' => [
                [['type' => 'numerical', 'text' => 'Q', 'answers' => [['value' => 1, 'tolerance' => -1, 'fraction' => 1]]]],
                'questions[0].answers[0].tolerance',
            ],
            'match with one pair' => [
                [['type' => 'match', 'text' => 'Q', 'pairs' => [['question' => 'A', 'answer' => '1']], 'distractors' => ['2']]],
                'questions[0].pairs',
            ],
            'match with two answers in all' => [
                [['type' => 'match', 'text' => 'Q', 'pairs' => [['question' => 'A', 'answer' => '1'],
                    ['question' => 'B', 'answer' => '2']]]],
                'questions[0].pairs: a matching question needs at least 2 pairs and 3 answers',
            ],
            'description with marks' => [
                [['type' => 'description', 'text' => 'Q', 'default_mark' => 1]],
                "questions[0]: the field 'default_mark'",
            ],
            'essay maximum below minimum' => [
                [['type' => 'essay', 'text' => 'Q', 'min_words' => 100, 'max_words' => 50]],
                'questions[0].max_words',
            ],
            'page zero' => [[['type' => 'truefalse', 'text' => 'Q', 'correct' => false, 'page' => 0]], 'questions[0].page'],
            'mark too high' => [
                [['type' => 'truefalse', 'text' => 'Q', 'correct' => false, 'default_mark' => 101]],
                'questions[0].default_mark',
            ],
            'not an object' => [['Q'], 'questions[0]: must be an object'],
        ];
    }

    /**
     * Each invalid question is refused with validation_error and the path of the problem.
     *
     * @dataProvider invalid_provider
     * @param array $questions Questions.
     * @param string $expected Start of the message, with the path.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalid_provider')]
    public function test_validate_refuses(array $questions, string $expected): void {
        try {
            question_service::validate($questions, 'questions');
            $this->fail('The questions should have been refused.');
        } catch (tool_exception $e) {
            $this->assertSame('validation_error', $e->error_code());
            $this->assertStringContainsString($expected, $e->getMessage());
        }
    }

    /**
     * The path given by the caller prefixes every message, as a course plan needs.
     */
    public function test_validate_uses_the_path_of_the_plan(): void {
        $this->expectException(tool_exception::class);
        $this->expectExceptionMessage('sections[2].activities[0].questions[0].type: ');
        question_service::validate([['type' => 'cloze', 'text' => 'Q']], 'sections[2].activities[0].questions');
    }

    /**
     * More questions than the limit are refused.
     */
    public function test_validate_refuses_too_many(): void {
        $questions = array_fill(0, limits::MAX_QUESTIONS + 1, ['type' => 'truefalse', 'text' => 'Q', 'correct' => true]);
        $this->expectException(tool_exception::class);
        $this->expectExceptionMessage('questions: must have at most ' . limits::MAX_QUESTIONS . ' questions.');
        question_service::validate($questions, 'questions');
    }

    /**
     * The questions are created in the bank of the right version of Moodle and added to the quiz with their marks and
     * pages; the total of marks of the quiz is updated.
     */
    public function test_add_to_quiz(): void {
        global $CFG, $DB;
        $this->setUser($this->teacher);
        $ids = question_service::add_to_quiz($this->cm(), self::sample(), (int) $this->teacher->id);
        $this->assertCount(8, $ids);

        // Where the questions are kept.
        $category = $this->category_of($ids[0]);
        if ((int) $CFG->branch >= 500) {
            $this->assertEquals(\context_module::instance($this->quiz->cmid)->id, $category->contextid);
        } else {
            $this->assertEquals(\context_course::instance($this->course->id)->id, $category->contextid);
            $this->assertSame('Unit 1 quiz', $category->name);
            $this->assertSame(question_service::CATEGORY_IDNUMBER . $this->quiz->cmid, $category->idnumber);
        }
        foreach ($ids as $id) {
            $this->assertEquals($category->id, $this->category_of($id)->id);
            $this->assertEquals($this->teacher->id, $DB->get_field('question', 'createdby', ['id' => $id]));
        }

        // Slots: in order, with marks; the numerical one on page 2 and the rest after it, as the core places them.
        $slots = array_values($DB->get_records('quiz_slots', ['quizid' => $this->quiz->id], 'slot'));
        $this->assertCount(8, $slots);
        $this->assertEquals(2, $slots[0]->maxmark);
        $this->assertEquals(5, $slots[6]->maxmark);
        $this->assertEquals(0, $slots[7]->maxmark);
        $this->assertEquals(2, $slots[4]->page);
        $this->assertEquals(12, $DB->get_field('quiz', 'sumgrades', ['id' => $this->quiz->id]));

        // What each type stored.
        $types = $DB->get_records_list('question', 'id', $ids, '', 'id, qtype, defaultmark, questiontext');
        $this->assertSame(question_service::TYPES[0], $types[$ids[0]]->qtype);
        $this->assertSame('description', $types[$ids[7]]->qtype);
        $this->assertEquals(0, $types[$ids[7]]->defaultmark);
        $this->assertStringNotContainsString('<script', $types[$ids[7]]->questiontext);
        $this->assertEquals(1, $DB->get_field('qtype_multichoice_options', 'single', ['questionid' => $ids[0]]));
        $this->assertEquals(0, $DB->get_field('qtype_multichoice_options', 'single', ['questionid' => $ids[1]]));
        $fractions = $DB->get_fieldset_select('question_answers', 'fraction', 'question = ? AND fraction > 0', [$ids[1]]);
        $this->assertEqualsWithDelta(1, array_sum($fractions), 0.001);
        $single = $DB->get_records('question_answers', ['question' => $ids[0]], 'id', 'id, fraction');
        $this->assertEquals([1, 0, -0.5], array_map('floatval', array_column($single, 'fraction')));
        $this->assertTrue($DB->record_exists('question_truefalse', ['question' => $ids[2]]));
        $this->assertEquals(0, $DB->get_field('qtype_shortanswer_options', 'usecase', ['questionid' => $ids[3]]));
        $numerical = $DB->get_records_menu('question_answers', ['question' => $ids[4]], 'id', 'answer, fraction');
        $this->assertEquals(['32' => 1, '3.14' => 0], $numerical);
        $this->assertSame(3, $DB->count_records('qtype_match_subquestions', ['questionid' => $ids[5]]));
        $essay = $DB->get_record('qtype_essay_options', ['questionid' => $ids[6]]);
        $this->assertSame('plain', $essay->responseformat);
        $this->assertEquals(50, $essay->minwordlimit);
        $this->assertEquals(300, $essay->maxwordlimit);
        $this->assertEquals(0, $essay->attachments);

        // A second call adds to the same bank category and keeps the questions already there.
        $more = question_service::add_to_quiz(
            $this->cm(),
            [['type' => 'truefalse', 'text' => 'More', 'correct' => false]],
            (int) $this->teacher->id
        );
        $this->assertEquals($category->id, $this->category_of($more[0])->id);
        $this->assertSame(9, $DB->count_records('quiz_slots', ['quizid' => $this->quiz->id]));
        $this->assertEquals(13, $DB->get_field('quiz', 'sumgrades', ['id' => $this->quiz->id]));
    }

    /**
     * A question on an earlier page goes after the last question of that page, before later pages.
     */
    public function test_pages(): void {
        global $DB;
        $this->setUser($this->teacher);
        $ids = question_service::add_to_quiz($this->cm(), [
            ['type' => 'truefalse', 'text' => 'One', 'correct' => true, 'page' => 1],
            ['type' => 'truefalse', 'text' => 'Two', 'correct' => true, 'page' => 2],
            ['type' => 'truefalse', 'text' => 'Three', 'correct' => true, 'page' => 1],
        ], (int) $this->teacher->id);
        $slots = array_values($DB->get_records('quiz_slots', ['quizid' => $this->quiz->id], 'slot'));
        $order = [];
        foreach ($slots as $slot) {
            $reference = $DB->get_record('question_references', ['component' => 'mod_quiz', 'questionarea' => 'slot',
                'itemid' => $slot->id]);
            $order[] = [(int) $DB->get_field(
                'question_versions',
                'questionid',
                ['questionbankentryid' => $reference->questionbankentryid]
            ), (int) $slot->page];
        }
        $this->assertSame([[$ids[0], 1], [$ids[2], 1], [$ids[1], 2]], $order);
    }

    /**
     * A quiz that a student has attempted is refused with conflict, and nothing is created.
     */
    public function test_refuses_attempted_quiz(): void {
        global $DB;
        $this->setUser($this->teacher);
        $DB->insert_record('quiz_attempts', (object) [
            'quiz' => $this->quiz->id, 'userid' => $this->student->id, 'attempt' => 1, 'uniqueid' => 987654,
            'layout' => '', 'preview' => 0, 'state' => 'finished', 'timestart' => time(), 'timefinish' => time(),
            'timemodified' => time(),
        ]);
        $before = $DB->count_records('question');
        try {
            question_service::add_to_quiz($this->cm(), self::sample(), (int) $this->teacher->id);
            $this->fail('An attempted quiz should have been refused.');
        } catch (tool_exception $e) {
            $this->assertSame('conflict', $e->error_code());
        }
        $this->assertSame($before, $DB->count_records('question'));
    }

    /**
     * Without moodle/question:add where the questions are kept, nothing is created.
     */
    public function test_needs_question_add(): void {
        global $DB;
        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'editingteacher']);
        assign_capability('moodle/question:add', CAP_PROHIBIT, $roleid, \context_course::instance($this->course->id)->id);
        $this->setUser($this->teacher);
        $before = $DB->count_records('question');
        try {
            question_service::add_to_quiz($this->cm(), self::sample(), (int) $this->teacher->id);
            $this->fail('A teacher who cannot add questions should have been refused.');
        } catch (\required_capability_exception $e) {
            $this->assertStringContainsString(get_capability_string('moodle/question:add'), $e->getMessage());
        }
        $this->assertSame($before, $DB->count_records('question'));
    }

    /**
     * The tool through the whole pipeline of the course-building connection: the first call changes nothing and
     * describes the change; the confirmed call adds the questions.
     */
    public function test_tool_through_the_pipeline(): void {
        global $DB;
        \local_pluginiaconnect_mcp_fixture::enable(['gatewayenabled' => 1, 'tool_add_quiz_questions_teacher' => 1]);
        [, $grant] = \local_pluginiaconnect_mcp_fixture::grant(
            (int) $this->teacher->id,
            'teacher',
            scope::max_for_profile('teacher'),
            ['resource' => urls::resource_for(urls::ENDPOINT_BUILD)]
        );
        $this->setUser(null);
        $args = ['quiz_id' => (int) $this->quiz->cmid, 'questions' => self::sample()];
        $run = function (array $args) use ($grant) {
            $loaded = user_session::load($grant);
            $this->assertNotNull($loaded);
            $result = call_pipeline::run($grant, $loaded, 'add_quiz_questions', $args, \core\uuid::generate(), '192.0.2.7');
            \local_pluginiaconnect_output_schema_check::assert_valid('add_quiz_questions', $result->envelope);
            return $result;
        };

        $first = $run($args);
        $this->assertFalse($first->iserror, json_encode($first->envelope['error'] ?? null));
        $this->assertSame('confirmation_required', $first->envelope['status']);
        $summary = $first->envelope['data']['summary'];
        $this->assertStringContainsString("Add to the quiz 'Unit 1 quiz'", $summary);
        $this->assertStringContainsString('8 questions', $summary);
        $this->assertStringContainsString('Total marks: 12.', $summary);
        $this->assertSame(0, $DB->count_records('quiz_slots', ['quizid' => $this->quiz->id]));

        $second = $run($args + ['confirm_token' => $first->envelope['data']['confirm_token']]);
        $this->assertFalse($second->iserror, json_encode($second->envelope['error'] ?? null));
        $this->assertSame('ok', $second->envelope['status']);
        $data = $second->envelope['data'];
        $this->assertSame(8, $data['questions_added']);
        $this->assertCount(8, $data['question_ids']);
        $this->assertEquals(12, $data['quiz_total_marks']);
        $this->assertSame(8, $DB->count_records('quiz_slots', ['quizid' => $this->quiz->id]));

        // An invalid question is refused on the first call, with its path.
        $bad = $run(['quiz_id' => (int) $this->quiz->cmid, 'questions' => [['type' => 'match', 'text' => 'Q',
            'pairs' => [['question' => 'A', 'answer' => '1'], ['question' => 'B', 'answer' => '2']]]]]);
        $this->assertTrue($bad->iserror);
        $this->assertSame('validation_error', $bad->error_code());
    }
}
