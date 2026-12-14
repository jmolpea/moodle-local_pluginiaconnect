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

namespace local_pluginiaconnect\local\build;

use local_pluginiaconnect\local\guardrail\text_sanitizer;
use local_pluginiaconnect\local\tool\tool_exception;

/**
 * Quiz questions written by the assistant (amendment 4, section 3.4): the questions of a quiz in a course plan and of
 * the tool add_quiz_questions.
 *
 * Seven question types: multichoice, truefalse, shortanswer, numerical, match, essay and description. Each question is
 * checked with the same rules as the editing form of its type in Moodle (for example, a single-answer multiple choice
 * needs an answer worth 100 %, and the positive grades of a multiple-answer one add up to 100 %), and grades are
 * limited to the ones the form offers. A question is saved the way the editing form saves it, through
 * question_type::save_question() with the data the form would return, and added to the quiz with
 * quiz_add_quiz_question(), like the quiz editing page.
 *
 * Where the questions are kept:
 * - Moodle 4.5: in a category of the question bank of the course named after the quiz, created when missing under the
 *   top category of the course and found again by its id number, so later calls add to the same category.
 * - Moodle 5.0 and later: question banks belong to activities, and every quiz has its own; the questions go to the
 *   default category of the quiz's own bank (question_get_default_category() on the context of the quiz).
 *
 * Nothing here opens a transaction of its own beyond the delegated ones of the core functions, so a course plan can
 * run it inside its own transaction. No files: images only by https address (html::clean()).
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class question_service {
    /** @var string[] Question types, in the order they are described. */
    public const TYPES = ['multichoice', 'truefalse', 'shortanswer', 'numerical', 'match', 'essay', 'description'];

    /** @var int Answers of a multichoice, shortanswer or numerical question. */
    public const MAX_ANSWERS = 20;
    /** @var int Pairs of a matching question. */
    public const MAX_PAIRS = 20;
    /** @var int Extra wrong answers of a matching question. */
    public const MAX_DISTRACTORS = 10;
    /** @var int Characters of a question name, of a short answer and of an answer of a matching question. */
    public const MAX_PLAIN = 255;
    /** @var float Highest mark of one question. */
    public const MAX_MARK = 100;
    /** @var int Highest page number of the quiz. */
    public const MAX_PAGE = 1000;
    /** @var int Highest word limit of an essay. */
    public const MAX_WORDS = 100000;

    /** @var string Prefix of the id number of the category of a quiz in the bank of its course (Moodle 4.5). */
    public const CATEGORY_IDNUMBER = 'pluginiaconnect_quiz_';

    /** @var string[] Fields every type but description accepts. */
    private const COMMON = ['type', 'name', 'text', 'default_mark', 'page', 'general_feedback'];

    /** @var array Type => fields of its own. */
    private const FIELDS = [
        'multichoice' => ['single', 'shuffle', 'answers'],
        'truefalse' => ['correct', 'feedback_true', 'feedback_false'],
        'shortanswer' => ['case_sensitive', 'answers'],
        'numerical' => ['answers'],
        'match' => ['pairs', 'distractors', 'shuffle'],
        'essay' => ['response_format', 'min_words', 'max_words', 'grader_info'],
        'description' => [],
    ];

    /** @var array Type => fields it requires besides type and text. */
    private const REQUIRED = [
        'multichoice' => ['answers'],
        'truefalse' => ['correct'],
        'shortanswer' => ['answers'],
        'numerical' => ['answers'],
        'match' => ['pairs'],
    ];

    /** @var array Type => fields of one of its answers. */
    private const ANSWER_FIELDS = [
        'multichoice' => ['text', 'fraction', 'feedback'],
        'shortanswer' => ['text', 'fraction', 'feedback'],
        'numerical' => ['value', 'tolerance', 'fraction', 'feedback'],
    ];

    /** @var float How far a grade may be from one Moodle offers and still be taken as that one (0.33 is 1/3). */
    private const FRACTION_TOLERANCE = 0.005;

    /** @var float Penalty for each wrong try that the editing form proposes. */
    private const DEFAULT_PENALTY = 0.3333333;

    /**
     * JSON schema of a list of questions (spec 3.4). There is no oneOf: one object holds the fields of every type, and
     * validate() refuses the fields a type does not take.
     *
     * @return array
     */
    public static function schema(): array {
        $html = static fn(string $description): array => [
            'type' => 'string', 'maxLength' => limits::MAX_HTML_CHARS, 'description' => $description,
        ];
        return [
            'type' => 'array',
            'minItems' => 1,
            'maxItems' => limits::MAX_QUESTIONS,
            'description' => 'Questions, in the order they appear in the quiz. Fields by type: multichoice: single, '
                . 'shuffle, answers [{text, fraction, feedback}] (2-20); truefalse: correct, feedback_true, '
                . 'feedback_false; shortanswer: case_sensitive, answers [{text, fraction, feedback}] (1-20, * is a '
                . 'wildcard); numerical: answers [{value, tolerance, fraction, feedback}] (1-20); match: pairs '
                . '[{question, answer}] (2-20), distractors, shuffle; essay: response_format, min_words, max_words, '
                . 'grader_info; description: only text (no marks). Every type but description also takes name, '
                . 'default_mark, page and general_feedback. A fraction is a grade between -1 and 1 (negative only in '
                . 'multichoice) and must be one Moodle offers: 1, 0.9, 0.8333333, 0.8, 0.75, 0.7, 0.6666667, 0.6, '
                . '0.5, 0.4, 0.3333333, 0.3, 0.25, 0.2, 0.1666667, 0.1428571, 0.125, 0.1111111, 0.1, 0.05 or 0. A '
                . 'single-answer multichoice needs one answer with fraction 1; the positive fractions of a '
                . 'multiple-answer one add up to 1; shortanswer and numerical need one answer with fraction 1.',
            'items' => [
                'type' => 'object',
                'additionalProperties' => false,
                'required' => ['type', 'text'],
                'properties' => [
                    'type' => [
                        'type' => 'string', 'enum' => self::TYPES,
                        'description' => 'Question type.',
                    ],
                    'name' => [
                        'type' => 'string', 'minLength' => 1, 'maxLength' => self::MAX_PLAIN,
                        'description' => 'Optional name in the question bank, plain text; taken from the text when '
                            . 'missing.',
                    ],
                    'text' => $html('Question text, HTML. Images only from https addresses.'),
                    'default_mark' => [
                        'type' => 'number', 'minimum' => 0, 'maximum' => self::MAX_MARK,
                        'description' => 'Marks of the question in the quiz; 1 by default. Not for description.',
                    ],
                    'page' => [
                        'type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_PAGE,
                        'description' => 'Optional page of the quiz; without it the question goes at the end, '
                            . 'following the questions-per-page setting of the quiz.',
                    ],
                    'general_feedback' => $html('Optional feedback shown to every student after the attempt, HTML.'),
                    'single' => [
                        'type' => 'boolean',
                        'description' => 'multichoice: true (default) for one answer, false for several.',
                    ],
                    'shuffle' => [
                        'type' => 'boolean',
                        'description' => 'multichoice and match: shuffle the answers (default true).',
                    ],
                    'answers' => [
                        'type' => 'array', 'minItems' => 1, 'maxItems' => self::MAX_ANSWERS,
                        'description' => 'multichoice, shortanswer and numerical: the answers.',
                        'items' => [
                            'type' => 'object',
                            'additionalProperties' => false,
                            'properties' => [
                                'text' => [
                                    'type' => 'string', 'maxLength' => limits::MAX_HTML_CHARS,
                                    'description' => 'multichoice: answer, HTML; shortanswer: accepted answer, '
                                        . 'plain text up to 255 characters.',
                                ],
                                'value' => ['type' => 'number', 'description' => 'numerical: accepted value.'],
                                'tolerance' => [
                                    'type' => 'number', 'minimum' => 0,
                                    'description' => 'numerical: accepted error, plus or minus (default 0).',
                                ],
                                'fraction' => [
                                    'type' => 'number', 'minimum' => -1, 'maximum' => 1,
                                    'description' => 'Grade of this answer (default 0).',
                                ],
                                'feedback' => $html('Optional feedback for this answer, HTML.'),
                            ],
                        ],
                    ],
                    'correct' => ['type' => 'boolean', 'description' => 'truefalse: whether the statement is true.'],
                    'feedback_true' => $html('truefalse: feedback when the student answers true, HTML.'),
                    'feedback_false' => $html('truefalse: feedback when the student answers false, HTML.'),
                    'case_sensitive' => [
                        'type' => 'boolean', 'description' => 'shortanswer: whether case matters (default false).',
                    ],
                    'pairs' => [
                        'type' => 'array', 'minItems' => 2, 'maxItems' => self::MAX_PAIRS,
                        'description' => 'match: each item to match (HTML) and its answer (plain text).',
                        'items' => [
                            'type' => 'object',
                            'additionalProperties' => false,
                            'required' => ['question', 'answer'],
                            'properties' => [
                                'question' => [
                                    'type' => 'string', 'minLength' => 1, 'maxLength' => limits::MAX_HTML_CHARS,
                                ],
                                'answer' => ['type' => 'string', 'minLength' => 1, 'maxLength' => self::MAX_PLAIN],
                            ],
                        ],
                    ],
                    'distractors' => [
                        'type' => 'array', 'maxItems' => self::MAX_DISTRACTORS,
                        'description' => 'match: extra wrong answers, plain text. Moodle needs at least 3 answers in '
                            . 'all, so 2 pairs need 1 distractor.',
                        'items' => ['type' => 'string', 'minLength' => 1, 'maxLength' => self::MAX_PLAIN],
                    ],
                    'response_format' => [
                        'type' => 'string', 'enum' => ['editor', 'plain'],
                        'description' => 'essay: rich text editor (default) or plain text.',
                    ],
                    'min_words' => [
                        'type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_WORDS,
                        'description' => 'essay: optional minimum number of words.',
                    ],
                    'max_words' => [
                        'type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_WORDS,
                        'description' => 'essay: optional maximum number of words.',
                    ],
                    'grader_info' => $html('essay: optional information for the teacher who grades it, HTML.'),
                ],
            ],
        ];
    }

    /**
     * Checks a list of questions without saving anything.
     *
     * @param array $questions Questions as sent by the caller.
     * @param string $path Path of the list for error messages, e.g. 'sections[1].activities[2].questions'.
     * @return void
     * @throws tool_exception validation_error naming the path of the first problem.
     */
    public static function validate(array $questions, string $path): void {
        self::normalise($questions, $path);
    }

    /**
     * Plain-text lines that describe a list of questions already validated: how many of each type and the total marks.
     * Nothing written by the caller is repeated.
     *
     * @param array $questions Validated questions.
     * @return string[]
     */
    public static function describe(array $questions): array {
        $labels = [
            'multichoice1' => 'multiple choice (one answer)',
            'multichoice0' => 'multiple choice (several answers)',
            'truefalse' => 'true/false',
            'shortanswer' => 'short answer',
            'numerical' => 'numerical',
            'match' => 'matching',
            'essay' => 'essay (graded by the teacher)',
            'description' => 'description (text only, no marks)',
        ];
        $counts = array_fill_keys(array_keys($labels), 0);
        $marks = 0.0;
        $pages = [];
        foreach ($questions as $question) {
            $type = (string) ($question['type'] ?? '');
            $key = $type === 'multichoice' ? 'multichoice' . (($question['single'] ?? true) ? '1' : '0') : $type;
            if (!isset($counts[$key])) {
                continue;
            }
            $counts[$key]++;
            if ($type !== 'description') {
                $marks += (float) ($question['default_mark'] ?? 1);
            }
            if (isset($question['page'])) {
                $pages[(int) $question['page']] = true;
            }
        }
        $total = array_sum($counts);
        $parts = [];
        foreach ($counts as $key => $count) {
            if ($count) {
                $parts[] = $count . ' ' . $labels[$key];
            }
        }
        $lines = [$total . ($total === 1 ? ' question' : ' questions') . ($parts ? ': ' . implode(', ', $parts) : '') . '.'];
        $lines[] = 'Total marks: ' . self::number_text($marks) . '.';
        if ($pages) {
            ksort($pages);
            $lines[] = 'On quiz pages: ' . implode(', ', array_keys($pages)) . '.';
        }
        return $lines;
    }

    /**
     * Creates the questions in the bank of the quiz (4.5: a category of the course named after the quiz; 5.0+: the
     * quiz's own bank) and adds them to the quiz in order, with their marks and pages. Then deletes the previews of
     * the quiz and recomputes its total of marks, as the quiz editing page does.
     *
     * @param \cm_info $quiz The quiz.
     * @param array $questions Questions as sent by the caller; validated again here.
     * @param int $userid User the assistant acts for; capabilities are checked for this user.
     * @return int[] Ids of the questions created, in order.
     * @throws tool_exception conflict when the quiz already has attempts; validation_error on invalid questions.
     */
    public static function add_to_quiz(\cm_info $quiz, array $questions, int $userid): array {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/quiz/locallib.php');
        require_once($CFG->libdir . '/questionlib.php');
        if ($quiz->modname !== 'quiz') {
            throw new \coding_exception('Questions can only be added to a quiz.');
        }
        $record = $DB->get_record('quiz', ['id' => $quiz->instance], '*', MUST_EXIST);
        $record->cmid = (int) $quiz->id;
        require_capability('mod/quiz:manage', $quiz->context, $userid);
        if (quiz_has_attempts($record->id)) {
            throw self::attempts_conflict();
        }
        $items = self::normalise($questions, 'questions');
        $category = self::category($quiz, $record, $userid);

        $ids = [];
        foreach ($items as $item) {
            $question = self::save($item, $category);
            // A description has no marks: the slot takes the default mark of the question, which the core forces to 0.
            quiz_add_quiz_question(
                (int) $question->id,
                $record,
                $item['page'],
                $item['type'] === 'description' ? null : $item['mark']
            );
            $ids[] = (int) $question->id;
        }
        quiz_delete_previews($record);
        \mod_quiz\quiz_settings::create((int) $record->id)->get_grade_calculator()->recompute_quiz_sumgrades();
        return $ids;
    }

    /**
     * Where questions added to a quiz are kept, in plain text, for summaries.
     *
     * @param \cm_info $quiz The quiz.
     * @return string
     */
    public static function describe_bank(\cm_info $quiz): string {
        if (self::module_banks()) {
            return "They are saved in the quiz's own question bank.";
        }
        $formatted = format_string($quiz->name, true, ['context' => $quiz->context]);
        $name = text_sanitizer::clean_plain(html_entity_decode(strip_tags($formatted), ENT_QUOTES | ENT_HTML5, 'UTF-8'), 200);
        return "They are saved in the question bank of the course, in the category '" . $name . "'.";
    }

    /**
     * The error for a quiz that already has attempts.
     *
     * @return tool_exception
     */
    public static function attempts_conflict(): tool_exception {
        return new tool_exception(
            'conflict',
            'The quiz already has attempts by students, so questions cannot be added to it.'
        );
    }

    /**
     * Whether question banks belong to activities (Moodle 5.0 and later) instead of courses.
     *
     * @return bool
     */
    private static function module_banks(): bool {
        global $CFG;
        return (int) $CFG->branch >= 500;
    }

    /**
     * The question category the questions of a quiz go to, created when missing.
     *
     * @param \cm_info $quiz The quiz.
     * @param \stdClass $record Quiz record.
     * @param int $userid User the assistant acts for.
     * @return \stdClass Question category record (id, contextid, ...).
     */
    private static function category(\cm_info $quiz, \stdClass $record, int $userid): \stdClass {
        global $DB;
        if (self::module_banks()) {
            // Moodle 5.0+: the quiz's own bank, as the quiz editing page uses it (mod/quiz/edit.php).
            require_capability('moodle/question:add', $quiz->context, $userid);
            $category = question_get_default_category($quiz->context->id, true);
            if (!$category) {
                throw new tool_exception('internal_error', 'The question bank of the quiz could not be opened.');
            }
            return $category;
        }
        // Moodle 4.5: a category of the bank of the course named after the quiz, found again by its id number.
        $context = \context_course::instance((int) $quiz->course);
        require_capability('moodle/question:add', $context, $userid);
        $idnumber = self::CATEGORY_IDNUMBER . (int) $quiz->id;
        $existing = $DB->get_record('question_categories', ['contextid' => $context->id, 'idnumber' => $idnumber]);
        if ($existing) {
            return $existing;
        }
        $top = question_get_top_category($context->id, true);
        $name = trim(\core_text::substr(trim((string) $record->name), 0, 255));
        $manager = new \core_question\category_manager();
        // Checks moodle/question:managecategory in the course, like the category page.
        $id = $manager->add_category(
            $top->id . ',' . $context->id,
            $name === '' ? $idnumber : $name,
            '',
            FORMAT_HTML,
            $idnumber
        );
        return $DB->get_record('question_categories', ['id' => $id], '*', MUST_EXIST);
    }

    /**
     * Saves one question the way its editing form does.
     *
     * @param array $item Normalised question.
     * @param \stdClass $category Question category.
     * @return \stdClass Saved question (id, ...).
     */
    private static function save(array $item, \stdClass $category): \stdClass {
        $qtype = \question_bank::get_qtype($item['type']);
        $form = self::form_data($item);
        $form->category = $category->id . ',' . $category->contextid;
        $question = new \stdClass();
        $question->qtype = $item['type'];
        $question->category = (int) $category->id;
        $question->idnumber = null;
        $question->status = \core_question\local\bank\question_version_status::QUESTION_STATUS_READY;
        return $qtype->save_question($question, $form);
    }

    /**
     * Data of the editing form of a question, as question_type::save_question() expects it (the same shape the core
     * test helpers of each type build).
     *
     * @param array $item Normalised question.
     * @return \stdClass
     */
    private static function form_data(array $item): \stdClass {
        $form = new \stdClass();
        $form->name = $item['name'];
        $form->questiontext = self::editor($item['text']);
        $form->generalfeedback = self::editor($item['generalfeedback']);
        $form->defaultmark = $item['mark'];
        $form->penalty = self::DEFAULT_PENALTY;
        $form->status = \core_question\local\bank\question_version_status::QUESTION_STATUS_READY;
        switch ($item['type']) {
            case 'multichoice':
                $form->single = $item['single'] ? 1 : 0;
                $form->shuffleanswers = $item['shuffle'] ? 1 : 0;
                $numbering = (string) get_config('qtype_multichoice', 'answernumbering');
                $form->answernumbering = $numbering === '' ? 'abc' : $numbering;
                $form->showstandardinstruction = (int) get_config('qtype_multichoice', 'showstandardinstruction');
                $form->noanswers = count($item['answers']);
                $form->answer = [];
                $form->fraction = [];
                $form->feedback = [];
                foreach ($item['answers'] as $answer) {
                    $form->answer[] = self::editor($answer['text']);
                    $form->fraction[] = $answer['fraction'];
                    $form->feedback[] = self::editor($answer['feedback']);
                }
                self::combined_feedback($form);
                break;
            case 'truefalse':
                $form->correctanswer = $item['correct'] ? 1 : 0;
                $form->feedbacktrue = self::editor($item['feedbacktrue']);
                $form->feedbackfalse = self::editor($item['feedbackfalse']);
                $form->showstandardinstruction = 0;
                $form->penalty = 1;
                break;
            case 'shortanswer':
                $form->usecase = $item['casesensitive'] ? 1 : 0;
                $form->noanswers = count($item['answers']);
                $form->answer = [];
                $form->fraction = [];
                $form->feedback = [];
                foreach ($item['answers'] as $answer) {
                    $form->answer[] = $answer['text'];
                    $form->fraction[] = $answer['fraction'];
                    $form->feedback[] = self::editor($answer['feedback']);
                }
                break;
            case 'numerical':
                $form->noanswers = count($item['answers']);
                $form->answer = [];
                $form->tolerance = [];
                $form->fraction = [];
                $form->feedback = [];
                foreach ($item['answers'] as $answer) {
                    $form->answer[] = $answer['value'];
                    $form->tolerance[] = $answer['tolerance'];
                    $form->fraction[] = $answer['fraction'];
                    $form->feedback[] = self::editor($answer['feedback']);
                }
                // No units (qtype_numerical::UNITNONE), as the form leaves it by default.
                $form->unitrole = 3;
                $form->unitpenalty = 0.1;
                $form->unitgradingtypes = 1;
                $form->unitsleft = 0;
                break;
            case 'match':
                $form->shuffleanswers = $item['shuffle'] ? 1 : 0;
                $form->subquestions = [];
                $form->subanswers = [];
                foreach ($item['pairs'] as $pair) {
                    $form->subquestions[] = self::editor($pair['question']);
                    $form->subanswers[] = $pair['answer'];
                }
                // A distractor is an answer with no item to match, as in the editing form.
                foreach ($item['distractors'] as $distractor) {
                    $form->subquestions[] = self::editor('');
                    $form->subanswers[] = $distractor;
                }
                $form->noanswers = count($form->subanswers);
                self::combined_feedback($form);
                break;
            case 'essay':
                $form->penalty = 0;
                $form->responseformat = $item['responseformat'];
                $form->responserequired = 1;
                $form->responsefieldlines = 10;
                $form->attachments = 0;
                $form->attachmentsrequired = 0;
                $form->maxbytes = 0;
                $form->filetypeslist = '';
                $form->graderinfo = self::editor($item['graderinfo']);
                $form->responsetemplate = self::editor('');
                if ($item['minwords']) {
                    $form->minwordenabled = 1;
                    $form->minwordlimit = $item['minwords'];
                }
                if ($item['maxwords']) {
                    $form->maxwordenabled = 1;
                    $form->maxwordlimit = $item['maxwords'];
                }
                break;
            case 'description':
                $form->penalty = 0;
                $form->defaultmark = 0;
                break;
        }
        return $form;
    }

    /**
     * Sets the overall feedback of a question to the texts the editing form proposes.
     *
     * @param \stdClass $form Form data.
     * @return void
     */
    private static function combined_feedback(\stdClass $form): void {
        foreach (['correctfeedback', 'partiallycorrectfeedback', 'incorrectfeedback'] as $name) {
            $form->{$name} = self::editor(get_string($name . 'default', 'question'));
        }
        $form->shownumcorrect = 1;
    }

    /**
     * An editor value of the form.
     *
     * @param string $html Cleaned HTML.
     * @return array
     */
    private static function editor(string $html): array {
        return ['text' => $html, 'format' => FORMAT_HTML];
    }

    /**
     * Checks a list of questions and returns it ready to save: HTML cleaned, plain text cleaned, grades snapped to the
     * ones Moodle offers, defaults filled in.
     *
     * @param array $questions Questions as sent by the caller.
     * @param string $path Path of the list.
     * @return array[] Normalised questions.
     */
    private static function normalise(array $questions, string $path): array {
        global $CFG;
        require_once($CFG->libdir . '/questionlib.php');
        if ($questions === [] || !array_is_list($questions)) {
            throw self::invalid($path, 'must be a non-empty list of questions.');
        }
        if (count($questions) > limits::MAX_QUESTIONS) {
            throw self::invalid($path, 'must have at most ' . limits::MAX_QUESTIONS . ' questions.');
        }
        $items = [];
        foreach ($questions as $index => $question) {
            $items[] = self::question($question, "{$path}[{$index}]");
        }
        return $items;
    }

    /**
     * Checks one question.
     *
     * @param mixed $question Question as sent by the caller.
     * @param string $path Path of the question.
     * @return array Normalised question.
     */
    private static function question($question, string $path): array {
        if (!is_array($question) || ($question !== [] && array_is_list($question))) {
            throw self::invalid($path, 'must be an object.');
        }
        $type = $question['type'] ?? null;
        if (!is_string($type) || !in_array($type, self::TYPES, true)) {
            throw self::invalid("{$path}.type", 'must be one of: ' . implode(', ', self::TYPES) . '.');
        }
        if (!\question_bank::is_qtype_installed($type) || !\question_bank::qtype_enabled($type)) {
            throw self::invalid("{$path}.type", "the question type '{$type}' is not available on this site.");
        }
        $allowed = array_merge(self::COMMON, self::FIELDS[$type]);
        if ($type === 'description') {
            $allowed = ['type', 'name', 'text', 'page'];
        }
        foreach (array_keys($question) as $field) {
            if (!in_array($field, $allowed, true)) {
                throw self::invalid(
                    $path,
                    "the field '" . self::field_label((string) $field) . "' does not apply to a {$type} question."
                );
            }
        }
        foreach (array_merge(['text'], self::REQUIRED[$type] ?? []) as $field) {
            if (!array_key_exists($field, $question)) {
                throw self::invalid("{$path}.{$field}", "is required for a {$type} question.");
            }
        }

        $text = self::html($question['text'], "{$path}.text");
        if (html_is_blank($text)) {
            throw self::invalid("{$path}.text", 'cannot be empty.');
        }
        $item = [
            'type' => $type,
            'text' => $text,
            'name' => self::name($question, $text, $type, $path),
            'mark' => $type === 'description' ? 0.0 : self::number($question, 'default_mark', 1.0, $path, 0, self::MAX_MARK),
            'page' => self::page($question, $path),
            'generalfeedback' => self::html($question['general_feedback'] ?? '', "{$path}.general_feedback"),
        ];

        switch ($type) {
            case 'multichoice':
                $item['single'] = self::bool($question, 'single', true, $path);
                $item['shuffle'] = self::bool($question, 'shuffle', true, $path);
                $item['answers'] = self::answers($question['answers'], $type, "{$path}.answers");
                self::check_multichoice_grades($item['answers'], $item['single'], "{$path}.answers");
                break;
            case 'truefalse':
                $item['correct'] = self::bool($question, 'correct', true, $path);
                $item['feedbacktrue'] = self::html($question['feedback_true'] ?? '', "{$path}.feedback_true");
                $item['feedbackfalse'] = self::html($question['feedback_false'] ?? '', "{$path}.feedback_false");
                break;
            case 'shortanswer':
                $item['casesensitive'] = self::bool($question, 'case_sensitive', false, $path);
                $item['answers'] = self::answers($question['answers'], $type, "{$path}.answers");
                self::check_has_full_mark($item['answers'], "{$path}.answers");
                break;
            case 'numerical':
                $item['answers'] = self::answers($question['answers'], $type, "{$path}.answers");
                self::check_has_full_mark($item['answers'], "{$path}.answers");
                break;
            case 'match':
                $item['shuffle'] = self::bool($question, 'shuffle', true, $path);
                $item['pairs'] = self::pairs($question['pairs'], "{$path}.pairs");
                $item['distractors'] = self::distractors($question['distractors'] ?? [], "{$path}.distractors");
                if (count($item['pairs']) + count($item['distractors']) < 3) {
                    throw self::invalid(
                        "{$path}.pairs",
                        'a matching question needs at least 2 pairs and 3 answers in all: add a pair or a distractor.'
                    );
                }
                break;
            case 'essay':
                $format = $question['response_format'] ?? 'editor';
                if (!in_array($format, ['editor', 'plain'], true)) {
                    throw self::invalid("{$path}.response_format", 'must be one of: editor, plain.');
                }
                $item['responseformat'] = $format;
                $item['minwords'] = self::words($question, 'min_words', $path);
                $item['maxwords'] = self::words($question, 'max_words', $path);
                if ($item['minwords'] && $item['maxwords'] && $item['maxwords'] < $item['minwords']) {
                    throw self::invalid("{$path}.max_words", 'cannot be lower than min_words.');
                }
                $item['graderinfo'] = self::html($question['grader_info'] ?? '', "{$path}.grader_info");
                break;
        }
        return $item;
    }

    /**
     * Checks the answers of a multichoice, shortanswer or numerical question.
     *
     * @param mixed $answers Answers as sent by the caller.
     * @param string $type Question type.
     * @param string $path Path of the list.
     * @return array[] Normalised answers.
     */
    private static function answers($answers, string $type, string $path): array {
        $min = $type === 'multichoice' ? 2 : 1;
        if (!is_array($answers) || !array_is_list($answers)) {
            throw self::invalid($path, 'must be a list.');
        }
        if (count($answers) < $min || count($answers) > self::MAX_ANSWERS) {
            throw self::invalid($path, "must have between {$min} and " . self::MAX_ANSWERS . ' answers.');
        }
        $result = [];
        foreach ($answers as $index => $answer) {
            $answerpath = "{$path}[{$index}]";
            if (!is_array($answer) || ($answer !== [] && array_is_list($answer))) {
                throw self::invalid($answerpath, 'must be an object.');
            }
            foreach (array_keys($answer) as $field) {
                if (!in_array($field, self::ANSWER_FIELDS[$type], true)) {
                    throw self::invalid(
                        $answerpath,
                        "the field '" . self::field_label((string) $field) . "' does not apply to an answer of a {$type} question."
                    );
                }
            }
            $fraction = self::fraction(
                self::number($answer, 'fraction', 0.0, $answerpath, -1, 1),
                $type === 'multichoice',
                "{$answerpath}.fraction"
            );
            $normalised = [
                'fraction' => $fraction,
                'feedback' => self::html($answer['feedback'] ?? '', "{$answerpath}.feedback"),
            ];
            if ($type === 'numerical') {
                if (!array_key_exists('value', $answer)) {
                    throw self::invalid("{$answerpath}.value", 'is required.');
                }
                $value = self::number($answer, 'value', 0.0, $answerpath, null, null);
                $tolerance = self::number($answer, 'tolerance', 0.0, $answerpath, 0, null);
                $normalised['value'] = self::number_text($value);
                $normalised['tolerance'] = self::number_text($tolerance);
                // The question type reads the value back the same way when it saves it (qtype_numerical::apply_unit()).
                \question_bank::get_qtype('numerical');
                if (!\qtype_numerical::is_valid_number($normalised['value'])) {
                    throw self::invalid("{$answerpath}.value", 'must be a number.');
                }
            } else {
                if (!array_key_exists('text', $answer) || !is_string($answer['text'])) {
                    throw self::invalid("{$answerpath}.text", 'is required and must be a string.');
                }
                if ($type === 'multichoice') {
                    $text = self::html($answer['text'], "{$answerpath}.text");
                    if (html_is_blank($text)) {
                        throw self::invalid("{$answerpath}.text", 'cannot be empty.');
                    }
                } else {
                    $text = self::plain($answer['text'], "{$answerpath}.text");
                }
                $normalised['text'] = $text;
            }
            $result[] = $normalised;
        }
        return $result;
    }

    /**
     * The grade rules of the editing form of multichoice: one answer worth 100 % for a single answer; positive grades
     * that add up to 100 % for several.
     *
     * @param array[] $answers Normalised answers.
     * @param bool $single Whether only one answer can be chosen.
     * @param string $path Path of the list.
     * @return void
     */
    private static function check_multichoice_grades(array $answers, bool $single, string $path): void {
        $fractions = array_column($answers, 'fraction');
        if ($single) {
            if (abs(max($fractions) - 1) > 1e-6) {
                throw self::invalid($path, 'a single-answer question needs one answer with fraction 1.');
            }
            return;
        }
        $total = round(array_sum(array_filter($fractions, static fn(float $f): bool => $f > 0)), 2);
        if (abs($total - 1) > 1e-6) {
            throw self::invalid(
                $path,
                'the positive fractions of a multiple-answer question must add up to 1; they add up to '
                    . self::number_text($total) . '.'
            );
        }
    }

    /**
     * The rule of the editing forms of shortanswer and numerical: one answer worth 100 %.
     *
     * @param array[] $answers Normalised answers.
     * @param string $path Path of the list.
     * @return void
     */
    private static function check_has_full_mark(array $answers, string $path): void {
        foreach ($answers as $answer) {
            if (abs($answer['fraction'] - 1) <= 1e-6) {
                return;
            }
        }
        throw self::invalid($path, 'one answer needs fraction 1.');
    }

    /**
     * Checks the pairs of a matching question.
     *
     * @param mixed $pairs Pairs as sent by the caller.
     * @param string $path Path of the list.
     * @return array[] [question => cleaned HTML, answer => plain text]
     */
    private static function pairs($pairs, string $path): array {
        if (!is_array($pairs) || !array_is_list($pairs)) {
            throw self::invalid($path, 'must be a list.');
        }
        if (count($pairs) < 2 || count($pairs) > self::MAX_PAIRS) {
            throw self::invalid($path, 'must have between 2 and ' . self::MAX_PAIRS . ' pairs.');
        }
        $result = [];
        foreach ($pairs as $index => $pair) {
            $pairpath = "{$path}[{$index}]";
            if (!is_array($pair) || array_is_list($pair) || array_diff(array_keys($pair), ['question', 'answer'])) {
                throw self::invalid($pairpath, "must be an object with only 'question' and 'answer'.");
            }
            if (!isset($pair['question']) || !is_string($pair['question'])) {
                throw self::invalid("{$pairpath}.question", 'is required and must be a string.');
            }
            if (!isset($pair['answer']) || !is_string($pair['answer'])) {
                throw self::invalid("{$pairpath}.answer", 'is required and must be a string.');
            }
            $question = self::html($pair['question'], "{$pairpath}.question");
            if (html_is_blank($question)) {
                throw self::invalid("{$pairpath}.question", 'cannot be empty.');
            }
            $result[] = ['question' => $question, 'answer' => self::plain($pair['answer'], "{$pairpath}.answer")];
        }
        return $result;
    }

    /**
     * Checks the distractors of a matching question.
     *
     * @param mixed $distractors Distractors as sent by the caller.
     * @param string $path Path of the list.
     * @return string[]
     */
    private static function distractors($distractors, string $path): array {
        if (!is_array($distractors) || ($distractors !== [] && !array_is_list($distractors))) {
            throw self::invalid($path, 'must be a list.');
        }
        if (count($distractors) > self::MAX_DISTRACTORS) {
            throw self::invalid($path, 'must have at most ' . self::MAX_DISTRACTORS . ' items.');
        }
        $result = [];
        foreach ($distractors as $index => $distractor) {
            if (!is_string($distractor)) {
                throw self::invalid("{$path}[{$index}]", 'must be a string.');
            }
            $result[] = self::plain($distractor, "{$path}[{$index}]");
        }
        return $result;
    }

    /**
     * Snaps a grade to the nearest grade the editing form offers, or fails.
     *
     * @param float $value Grade sent by the caller.
     * @param bool $negative Whether negative grades are allowed (multichoice).
     * @param string $path Path of the grade.
     * @return float
     */
    private static function fraction(float $value, bool $negative, string $path): float {
        $options = array_map('floatval', array_keys($negative
            ? \question_bank::fraction_options_full() : \question_bank::fraction_options()));
        $best = null;
        foreach ($options as $option) {
            $distance = abs($option - $value);
            if ($distance <= self::FRACTION_TOLERANCE && ($best === null || $distance < abs($best - $value))) {
                $best = $option;
            }
        }
        if ($best === null) {
            $positive = array_filter($options, static fn(float $o): bool => $o >= 0);
            rsort($positive);
            throw self::invalid(
                $path,
                'must be one of the grades Moodle offers: '
                    . implode(', ', array_map(static fn(float $o): string => self::number_text($o), $positive))
                    . ($negative ? ', or the same values negative.' : '.')
            );
        }
        return $best;
    }

    /**
     * The name of a question: the one given, or the start of its text.
     *
     * @param array $question Question as sent by the caller.
     * @param string $text Cleaned text.
     * @param string $type Question type.
     * @param string $path Path of the question.
     * @return string
     */
    private static function name(array $question, string $text, string $type, string $path): string {
        if (array_key_exists('name', $question)) {
            if (!is_string($question['name'])) {
                throw self::invalid("{$path}.name", 'must be a string.');
            }
            if (\core_text::strlen($question['name']) > self::MAX_PLAIN) {
                throw self::invalid("{$path}.name", 'must have at most ' . self::MAX_PLAIN . ' characters.');
            }
            $name = trim(clean_param(text_sanitizer::clean_plain($question['name'], self::MAX_PLAIN), PARAM_TEXT));
            if ($name === '') {
                throw self::invalid("{$path}.name", 'cannot be empty.');
            }
            return $name;
        }
        $name = trim(clean_param(text_sanitizer::to_plain($text, 60), PARAM_TEXT));
        return $name !== '' ? $name : get_string('pluginname', 'qtype_' . $type);
    }

    /**
     * The page of a question; 0 when not given (at the end).
     *
     * @param array $question Question as sent by the caller.
     * @param string $path Path of the question.
     * @return int
     */
    private static function page(array $question, string $path): int {
        if (!array_key_exists('page', $question)) {
            return 0;
        }
        $page = $question['page'];
        if (!is_int($page) || $page < 1 || $page > self::MAX_PAGE) {
            throw self::invalid("{$path}.page", 'must be an integer between 1 and ' . self::MAX_PAGE . '.');
        }
        return $page;
    }

    /**
     * A word limit of an essay; 0 when not given.
     *
     * @param array $question Question as sent by the caller.
     * @param string $field Field name.
     * @param string $path Path of the question.
     * @return int
     */
    private static function words(array $question, string $field, string $path): int {
        if (!array_key_exists($field, $question)) {
            return 0;
        }
        $value = $question[$field];
        if (!is_int($value) || $value < 1 || $value > self::MAX_WORDS) {
            throw self::invalid("{$path}.{$field}", 'must be an integer between 1 and ' . self::MAX_WORDS . '.');
        }
        return $value;
    }

    /**
     * A boolean field.
     *
     * @param array $data Object as sent by the caller.
     * @param string $field Field name.
     * @param bool $default Value when missing.
     * @param string $path Path of the object.
     * @return bool
     */
    private static function bool(array $data, string $field, bool $default, string $path): bool {
        if (!array_key_exists($field, $data)) {
            return $default;
        }
        if (!is_bool($data[$field])) {
            throw self::invalid("{$path}.{$field}", 'must be true or false.');
        }
        return $data[$field];
    }

    /**
     * A number field.
     *
     * @param array $data Object as sent by the caller.
     * @param string $field Field name.
     * @param float $default Value when missing.
     * @param string $path Path of the object.
     * @param float|int|null $min Lowest value, if any.
     * @param float|int|null $max Highest value, if any.
     * @return float
     */
    private static function number(array $data, string $field, float $default, string $path, $min, $max): float {
        if (!array_key_exists($field, $data)) {
            return $default;
        }
        $value = $data[$field];
        if ((!is_int($value) && !is_float($value)) || !is_finite((float) $value)) {
            throw self::invalid("{$path}.{$field}", 'must be a number.');
        }
        if ($min !== null && $value < $min) {
            throw self::invalid("{$path}.{$field}", 'must be at least ' . $min . '.');
        }
        if ($max !== null && $value > $max) {
            throw self::invalid("{$path}.{$field}", 'must be at most ' . $max . '.');
        }
        return (float) $value;
    }

    /**
     * Cleans an HTML field.
     *
     * @param mixed $value Value as sent by the caller.
     * @param string $path Path of the field.
     * @return string
     */
    private static function html($value, string $path): string {
        if (!is_string($value)) {
            throw self::invalid($path, 'must be a string.');
        }
        return html::clean($value, $path);
    }

    /**
     * Cleans a short plain-text field that cannot be empty (a short answer, an answer of a matching question).
     *
     * @param string $value Value as sent by the caller.
     * @param string $path Path of the field.
     * @return string
     */
    private static function plain(string $value, string $path): string {
        if (\core_text::strlen($value) > self::MAX_PLAIN) {
            throw self::invalid($path, 'must have at most ' . self::MAX_PLAIN . ' characters.');
        }
        $value = trim(text_sanitizer::clean_plain($value, self::MAX_PLAIN));
        if ($value === '') {
            throw self::invalid($path, 'cannot be empty.');
        }
        return $value;
    }

    /**
     * A number written the way the numerical question type reads it, without a locale.
     *
     * @param float $value Number.
     * @return string
     */
    private static function number_text(float $value): string {
        if ($value == floor($value) && abs($value) < 1e15) {
            return (string) (int) $value;
        }
        // JSON writes the shortest form that reads back as the same number, with '.' and an 'e' exponent if needed.
        return (string) json_encode($value);
    }

    /**
     * A field name sent by the caller, safe to repeat in a message.
     *
     * @param string $name Field name.
     * @return string
     */
    private static function field_label(string $name): string {
        return substr((string) preg_replace('/[^A-Za-z0-9_.-]/', '?', $name), 0, 40);
    }

    /**
     * A validation error naming the path.
     *
     * @param string $path Path of the value.
     * @param string $message What is wrong.
     * @return tool_exception
     */
    private static function invalid(string $path, string $message): tool_exception {
        return new tool_exception('validation_error', ($path === '' ? '' : $path . ': ') . $message);
    }
}
