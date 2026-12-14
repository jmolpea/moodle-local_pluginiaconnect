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

namespace local_pluginiaconnect\local\build\type;

use local_pluginiaconnect\local\build\dates;
use local_pluginiaconnect\local\tool\tool_exception;

/**
 * Quiz (mod_quiz) as a type of the course-building connection (amendment 4, section 3.2). Only the settings: the
 * questions are added by question_service.
 *
 * The settings end up in quiz_add_instance() / quiz_update_instance() with the shape of the activity form. On an update
 * the fields the caller does not send come from the stored quiz, including the ones quiz_process_options() rebuilds
 * (password, review options, overall feedback with its files, minimum attempts for completion) and the settings of the
 * access rules (Safe Exam Browser), so nothing goes back to its default. quiz_update_instance() never changes the
 * maximum grade: after_save() does it with grade_calculator::update_quiz_maximum_grade(), as the quiz editing page does.
 * Verified against Moodle 4.5 and 5.3 (mod_quiz\question\display_options and mod_quiz\quiz_settings exist in both).
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class quiz extends \local_pluginiaconnect\extension\activity_type {
    /** @var string[] Fields of the instance row an update never copies back. */
    private const NOT_COPIED = ['id', 'course', 'timecreated', 'timemodified', 'password'];

    /** @var string[] Admin defaults (config of 'quiz') applied to a new quiz. */
    private const ADMIN_DEFAULTS = ['timelimit', 'overduehandling', 'graceperiod', 'preferredbehaviour', 'canredoquestions',
        'attempts', 'attemptonlast', 'grademethod', 'decimalpoints', 'questiondecimalpoints', 'questionsperpage', 'navmethod',
        'shuffleanswers', 'showuserpicture', 'showblocks', 'browsersecurity', 'delay1', 'delay2', 'subnet'];

    /** @var string[] Review option in the settings => name of the field in the quiz (review<field>). */
    private const REVIEW_ITEMS = ['attempt' => 'attempt', 'correctness' => 'correctness', 'max_marks' => 'maxmarks',
        'marks' => 'marks', 'specific_feedback' => 'specificfeedback', 'general_feedback' => 'generalfeedback',
        'right_answer' => 'rightanswer', 'overall_feedback' => 'overallfeedback'];

    /** @var string[] Review moment in the settings => suffix of the form fields. */
    private const REVIEW_TIMES = ['during' => 'during', 'immediately_after' => 'immediately',
        'later_while_open' => 'open', 'after_close' => 'closed'];

    /** @var string[] Grade method in the settings => value of the quiz (QUIZ_GRADEHIGHEST...). */
    private const GRADE_METHODS = ['highest' => 1, 'average' => 2, 'first' => 3, 'last' => 4];

    /**
     * Module name.
     *
     * @return string
     */
    public static function modname(): string {
        return 'quiz';
    }

    /**
     * Short English title.
     *
     * @return string
     */
    public static function title(): string {
        return 'Quiz';
    }

    /**
     * English guidance for an instructional designer.
     *
     * @return string
     */
    public static function purpose(): string {
        return 'A set of questions (multiple choice, true/false, short answer, numerical, matching, essay) marked '
            . 'automatically except essays, with timing, attempts and review options. Choose it for knowledge checks, '
            . 'practice with immediate feedback or graded exams; add its questions in the same activity under '
            . "'questions' or later with add_quiz_questions.";
    }

    /**
     * Whether this type takes 'questions'.
     *
     * @return bool
     */
    public static function takes_questions(): bool {
        return true;
    }

    /**
     * JSON schema of the fields under 'settings'.
     *
     * @return array
     */
    public static function settings_schema(): array {
        $review = [
            'type' => 'array', 'maxItems' => count(self::REVIEW_ITEMS), 'uniqueItems' => true,
            'items' => ['type' => 'string', 'enum' => array_keys(self::REVIEW_ITEMS)],
        ];
        $reviewtimes = [
            'during' => 'While attempting (only with immediate-feedback behaviours; the attempt itself is always shown and '
                . 'the overall feedback never).',
            'immediately_after' => 'Immediately after the attempt (within 2 minutes).',
            'later_while_open' => 'Later, while the quiz is still open.',
            'after_close' => 'After the quiz closes.',
        ];
        $reviewproperties = [];
        foreach ($reviewtimes as $time => $text) {
            $reviewproperties[$time] = $review + ['description' => $text . ' What the learner sees then; a list replaces '
                . 'the current one, an empty list shows nothing.'];
        }
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'open' => [
                    'type' => 'string', 'maxLength' => 40,
                    'description' => "Opens at this ISO 8601 date-time with time zone; '' = always open.",
                ],
                'close' => [
                    'type' => 'string', 'maxLength' => 40,
                    'description' => "Closes at this ISO 8601 date-time with time zone, after 'open'; '' = never closes.",
                ],
                'time_limit_minutes' => [
                    'type' => 'integer', 'minimum' => 0, 'maximum' => 10080,
                    'description' => 'Time limit of each attempt in minutes; 0 = no limit.',
                ],
                'attempts' => [
                    'type' => 'integer', 'minimum' => 0, 'maximum' => 10,
                    'description' => 'Attempts allowed per learner; 0 = unlimited.',
                ],
                'grade_method' => [
                    'type' => 'string', 'enum' => array_keys(self::GRADE_METHODS),
                    'description' => 'With several attempts, which one counts: highest, average, first or last.',
                ],
                'grade' => [
                    'type' => 'number', 'minimum' => 0, 'maximum' => 1000,
                    'description' => 'Maximum grade of the quiz; question marks are scaled to it. 0 = not graded.',
                ],
                'grade_to_pass' => [
                    'type' => 'number', 'minimum' => 0, 'maximum' => 1000,
                    'description' => 'Grade to pass, not above the maximum grade; 0 = none.',
                ],
                'questions_per_page' => [
                    'type' => 'integer', 'minimum' => 0, 'maximum' => 50,
                    'description' => 'New page after this many questions; 0 = all questions on one page.',
                ],
                'navigation' => [
                    'type' => 'string', 'enum' => ['free', 'sequential'],
                    'description' => "'free': learners move between pages in any order; 'sequential': forward only.",
                ],
                'shuffle_answers' => [
                    'type' => 'boolean',
                    'description' => 'Shuffle the choices inside each question (when the question allows it).',
                ],
                'review' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'description' => 'What learners see when they review an attempt, at each moment. Items: attempt (their '
                        . 'answers), correctness, max_marks, marks (needs max_marks), specific_feedback, general_feedback, '
                        . 'right_answer, overall_feedback. Except during the attempt, every item but max_marks, marks and '
                        . 'overall_feedback needs attempt. Moments not sent keep their value.',
                    'properties' => $reviewproperties,
                ],
                'completion_min_attempts' => [
                    'type' => 'integer', 'minimum' => 0, 'maximum' => 10,
                    'description' => "Completion condition: at least this many attempts; 0 = none. Needs completion mode "
                        . "'auto'.",
                ],
            ],
        ];
    }

    /**
     * Checks what the schema cannot express on the values sent.
     *
     * @param array $settings Settings sent.
     * @param \stdClass $course Course.
     * @throws tool_exception validation_error.
     */
    public function validate(array $settings, \stdClass $course): void {
        $open = isset($settings['open']) ? dates::parse($settings['open'], 'open') : 0;
        $close = isset($settings['close']) ? dates::parse($settings['close'], 'close') : 0;
        if ($open && $close && $close < $open) {
            throw self::invalid('close', "must not be earlier than 'open'.");
        }
        if (isset($settings['grade'], $settings['grade_to_pass']) && $settings['grade_to_pass'] > $settings['grade']) {
            throw self::invalid('grade_to_pass', 'must not be above the maximum grade.');
        }
        foreach ((array) ($settings['review'] ?? []) as $time => $items) {
            self::check_review((string) $time, (array) $items);
        }
    }

    /**
     * Writes the settings into the data passed to add_moduleinfo() / update_moduleinfo().
     *
     * @param array $settings Settings sent (all of them for a new activity, the changed ones for an update).
     * @param \stdClass $moduleinfo Module data, changed in place.
     * @param \stdClass $course Course.
     * @param \cm_info|null $cm Existing module for an update, null for a new activity.
     * @throws tool_exception validation_error.
     */
    public function to_moduleinfo(array $settings, \stdClass $moduleinfo, \stdClass $course, ?\cm_info $cm): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/quiz/lib.php');
        require_once($CFG->dirroot . '/mod/quiz/locallib.php');

        $bits = self::review_bits();
        if ($cm) {
            $record = $DB->get_record('quiz', ['id' => $cm->instance], '*', MUST_EXIST);
            foreach ((array) $record as $field => $value) {
                if (!in_array($field, self::NOT_COPIED, true) && !property_exists($moduleinfo, $field)) {
                    $moduleinfo->$field = $value;
                }
            }
            if (!property_exists($moduleinfo, 'instance')) {
                $moduleinfo->instance = $cm->instance;
            }
            // The form shows the stored password as 'quizpassword'; quiz_process_options() copies it back.
            if (!property_exists($moduleinfo, 'quizpassword')) {
                $moduleinfo->quizpassword = (string) $record->password;
            }
            // Settings of the access rules (Safe Exam Browser), as the form loads them.
            foreach (\mod_quiz\access_manager::load_settings((int) $record->id) as $name => $value) {
                if (!property_exists($moduleinfo, $name)) {
                    $moduleinfo->$name = $value;
                }
            }
            $masks = [];
            foreach (self::REVIEW_ITEMS as $field) {
                $masks[$field] = (int) $record->{'review' . $field};
            }
            self::keep_feedback($moduleinfo, $record, $cm);
            $moduleinfo->completionminattemptsenabled = (int) $record->completionminattempts > 0 ? 1 : 0;
        } else {
            $config = get_config('quiz');
            foreach (self::ADMIN_DEFAULTS as $field) {
                if (!property_exists($moduleinfo, $field) && isset($config->$field)) {
                    $moduleinfo->$field = $config->$field;
                }
            }
            if (!property_exists($moduleinfo, 'grade')) {
                $moduleinfo->grade = isset($config->maximumgrade) ? (float) $config->maximumgrade : 10.0;
            }
            foreach (['quizpassword' => '', 'timeopen' => 0, 'timeclose' => 0, 'sumgrades' => 0] as $field => $value) {
                if (!property_exists($moduleinfo, $field)) {
                    $moduleinfo->$field = $value;
                }
            }
            $masks = [];
            foreach (self::REVIEW_ITEMS as $field) {
                $masks[$field] = (int) ($config->{'review' . $field} ?? 0);
            }
            if (!property_exists($moduleinfo, 'completionminattempts')) {
                $moduleinfo->completionminattempts = 0;
                $moduleinfo->completionminattemptsenabled = 0;
            }
        }

        // Review options: the form fields <field><time> of every moment, sent or kept.
        foreach (self::REVIEW_TIMES as $time => $suffix) {
            $sent = isset($settings['review'][$time]) ? array_flip((array) $settings['review'][$time]) : null;
            foreach (self::REVIEW_ITEMS as $item => $field) {
                $on = $sent !== null ? isset($sent[$item]) : (bool) ($masks[$field] & $bits[$time]);
                $moduleinfo->{$field . $suffix} = $on ? 1 : 0;
            }
        }

        if (array_key_exists('open', $settings)) {
            $moduleinfo->timeopen = dates::parse($settings['open'], 'open');
        }
        if (array_key_exists('close', $settings)) {
            $moduleinfo->timeclose = dates::parse($settings['close'], 'close');
        }
        if (array_key_exists('time_limit_minutes', $settings)) {
            $moduleinfo->timelimit = 60 * (int) $settings['time_limit_minutes'];
        }
        if (array_key_exists('attempts', $settings)) {
            $moduleinfo->attempts = (int) $settings['attempts'];
        }
        if (array_key_exists('grade_method', $settings)) {
            $moduleinfo->grademethod = self::GRADE_METHODS[$settings['grade_method']];
        }
        // On an update quiz_update_instance() keeps the stored maximum grade; after_save() changes it.
        $newgrade = array_key_exists('grade', $settings) ? (float) $settings['grade'] : (float) $moduleinfo->grade;
        if (!$cm && array_key_exists('grade', $settings)) {
            $moduleinfo->grade = $newgrade;
        }
        if (array_key_exists('grade_to_pass', $settings)) {
            $moduleinfo->gradepass = (float) $settings['grade_to_pass'];
        }
        if (array_key_exists('questions_per_page', $settings)) {
            $moduleinfo->questionsperpage = (int) $settings['questions_per_page'];
            if ($cm) {
                // Repaginate the questions already in the quiz, as the form option does (only without attempts).
                $moduleinfo->repaginatenow = 1;
            }
        }
        if (array_key_exists('navigation', $settings)) {
            $moduleinfo->navmethod = $settings['navigation'];
        }
        if (array_key_exists('shuffle_answers', $settings)) {
            $moduleinfo->shuffleanswers = $settings['shuffle_answers'] ? 1 : 0;
        }
        if (array_key_exists('completion_min_attempts', $settings)) {
            $moduleinfo->completionminattempts = (int) $settings['completion_min_attempts'];
            $moduleinfo->completionminattemptsenabled = $settings['completion_min_attempts'] > 0 ? 1 : 0;
        }
        if (!self::automatic_completion($moduleinfo, $cm)) {
            if (!empty($settings['completion_min_attempts'])) {
                throw self::invalid('completion_min_attempts', "needs the completion mode 'auto'.");
            }
            if (property_exists($moduleinfo, 'completion')) {
                $moduleinfo->completionminattempts = 0;
                $moduleinfo->completionminattemptsenabled = 0;
            }
        }

        // The same checks as the activity form, on the values that will be saved.
        if ($moduleinfo->timeopen && $moduleinfo->timeclose && $moduleinfo->timeclose < $moduleinfo->timeopen) {
            throw self::invalid('close', "must not be earlier than 'open'.");
        }
        $gradepass = isset($moduleinfo->gradepass) ? (float) $moduleinfo->gradepass : self::stored_gradepass($cm);
        if ($gradepass > $newgrade) {
            throw self::invalid('grade_to_pass', 'must not be above the maximum grade (' . format_float($newgrade, -1) . ').');
        }
    }

    /**
     * Changes the maximum grade of an existing quiz, which quiz_update_instance() never does.
     *
     * @param array $settings Settings sent.
     * @param \cm_info $cm The module.
     * @param bool $created Whether it was just created.
     */
    public function after_save(array $settings, \cm_info $cm, bool $created): void {
        global $CFG;
        if ($created || !array_key_exists('grade', $settings)) {
            return;
        }
        require_once($CFG->dirroot . '/mod/quiz/locallib.php');
        // The quiz editing page, where Moodle changes the maximum grade, needs this capability.
        require_capability('mod/quiz:manage', $cm->context);
        \mod_quiz\quiz_settings::create((int) $cm->instance)->get_grade_calculator()
            ->update_quiz_maximum_grade((float) $settings['grade']);
    }

    /**
     * Plain-text summary of the settings sent.
     *
     * @param array $settings Settings sent.
     * @return string[]
     */
    public function describe(array $settings): array {
        $lines = [];
        foreach (['open' => 'Opens', 'close' => 'Closes'] as $name => $label) {
            if (isset($settings[$name])) {
                $lines[] = $label . ': ' . dates::shown(dates::parse($settings[$name], $name));
            }
        }
        if (isset($settings['time_limit_minutes'])) {
            $lines[] = 'Time limit: ' . ($settings['time_limit_minutes'] ? (int) $settings['time_limit_minutes'] . ' minutes'
                : 'none');
        }
        if (isset($settings['attempts'])) {
            $lines[] = 'Attempts: ' . ($settings['attempts'] ? (int) $settings['attempts'] : 'unlimited');
        }
        if (isset($settings['grade_method'])) {
            $lines[] = 'Grading method: ' . $settings['grade_method'] . ' attempt';
        }
        if (isset($settings['grade'])) {
            $lines[] = 'Maximum grade: ' . format_float((float) $settings['grade'], -1);
        }
        if (isset($settings['grade_to_pass'])) {
            $lines[] = 'Grade to pass: ' . format_float((float) $settings['grade_to_pass'], -1);
        }
        if (isset($settings['questions_per_page'])) {
            $lines[] = 'Questions per page: ' . ($settings['questions_per_page'] ? (int) $settings['questions_per_page'] : 'all');
        }
        if (isset($settings['navigation'])) {
            $lines[] = 'Navigation: ' . $settings['navigation'];
        }
        if (isset($settings['shuffle_answers'])) {
            $lines[] = 'Shuffle answers: ' . ($settings['shuffle_answers'] ? 'yes' : 'no');
        }
        foreach ((array) ($settings['review'] ?? []) as $time => $items) {
            $lines[] = 'Review ' . str_replace('_', ' ', (string) $time) . ': '
                . ($items ? str_replace('_', ' ', implode(', ', (array) $items)) : 'nothing');
        }
        if (!empty($settings['completion_min_attempts'])) {
            $lines[] = 'Completion: at least ' . (int) $settings['completion_min_attempts'] . ' attempts';
        }
        return $lines;
    }

    /**
     * Current values of the settings, with the keys of settings_schema().
     *
     * @param \cm_info $cm Course module.
     * @return array
     */
    public function current(\cm_info $cm): array {
        global $DB;
        $record = $DB->get_record('quiz', ['id' => $cm->instance], '*', MUST_EXIST);
        $bits = self::review_bits();
        $review = [];
        foreach (self::REVIEW_TIMES as $time => $suffix) {
            $review[$time] = [];
            foreach (self::REVIEW_ITEMS as $item => $field) {
                if ((int) $record->{'review' . $field} & $bits[$time]) {
                    $review[$time][] = $item;
                }
            }
        }
        $method = array_search((int) $record->grademethod, self::GRADE_METHODS, true);
        return [
            'open' => dates::iso((int) $record->timeopen) ?? '',
            'close' => dates::iso((int) $record->timeclose) ?? '',
            'time_limit_minutes' => intdiv((int) $record->timelimit, 60),
            'attempts' => (int) $record->attempts,
            'grade_method' => $method === false ? 'highest' : $method,
            'grade' => (float) $record->grade,
            'grade_to_pass' => self::stored_gradepass($cm),
            'questions_per_page' => (int) $record->questionsperpage,
            'navigation' => $record->navmethod === 'sequential' ? 'sequential' : 'free',
            'shuffle_answers' => !empty($record->shuffleanswers),
            'review' => $review,
            'completion_min_attempts' => (int) $record->completionminattempts,
        ];
    }

    /**
     * Whether learners have attempted the quiz (previews by teachers do not count) or have a grade in it.
     *
     * @param \cm_info $cm Course module.
     * @return bool
     */
    public function has_user_data(\cm_info $cm): bool {
        global $DB;
        return $DB->record_exists('quiz_attempts', ['quiz' => $cm->instance, 'preview' => 0])
            || $DB->record_exists('quiz_grades', ['quiz' => $cm->instance]);
    }

    /**
     * Bit of each review moment (mod_quiz\question\display_options, same values in 4.5 and 5.x).
     *
     * @return int[] Moment in the settings => bit.
     */
    private static function review_bits(): array {
        return [
            'during' => \mod_quiz\question\display_options::DURING,
            'immediately_after' => \mod_quiz\question\display_options::IMMEDIATELY_AFTER,
            'later_while_open' => \mod_quiz\question\display_options::LATER_WHILE_OPEN,
            'after_close' => \mod_quiz\question\display_options::AFTER_CLOSE,
        ];
    }

    /**
     * Checks the dependencies between review options that the form enforces by disabling boxes.
     *
     * @param string $time Moment.
     * @param array $items Items sent for that moment.
     * @throws tool_exception validation_error.
     */
    private static function check_review(string $time, array $items): void {
        $path = "review.{$time}";
        if (in_array('marks', $items, true) && !in_array('max_marks', $items, true)) {
            throw self::invalid($path, "'marks' needs 'max_marks'.");
        }
        if ($time === 'during') {
            if (in_array('overall_feedback', $items, true)) {
                throw self::invalid($path, "'overall_feedback' cannot be shown during the attempt.");
            }
            return;
        }
        foreach (['correctness', 'specific_feedback', 'general_feedback', 'right_answer'] as $item) {
            if (in_array($item, $items, true) && !in_array('attempt', $items, true)) {
                throw self::invalid($path, "'{$item}' needs 'attempt'.");
            }
        }
    }

    /**
     * Rebuilds the overall feedback of an existing quiz in the shape of the form, with its files in draft areas, because
     * quiz_after_add_or_update() deletes and recreates every overall feedback.
     *
     * @param \stdClass $moduleinfo Module data.
     * @param \stdClass $record Stored quiz.
     * @param \cm_info $cm Course module.
     */
    private static function keep_feedback(\stdClass $moduleinfo, \stdClass $record, \cm_info $cm): void {
        global $CFG, $DB;
        if (property_exists($moduleinfo, 'feedbacktext')) {
            return;
        }
        require_once($CFG->libdir . '/filelib.php');
        $feedbacks = array_values($DB->get_records('quiz_feedback', ['quizid' => $record->id], 'mingrade DESC'));
        if (!$feedbacks) {
            return;
        }
        $texts = [];
        $boundaries = [];
        foreach ($feedbacks as $key => $feedback) {
            $draftid = file_get_unused_draft_itemid();
            $text = file_prepare_draft_area(
                $draftid,
                $cm->context->id,
                'mod_quiz',
                'feedback',
                (int) $feedback->id,
                null,
                (string) $feedback->feedbacktext
            );
            $texts[$key] = ['text' => (string) $text, 'format' => (int) $feedback->feedbacktextformat, 'itemid' => $draftid];
            if ((float) $record->grade == 0) {
                // An ungraded quiz has a single overall feedback.
                break;
            }
            if ($feedback->mingrade > 0) {
                $boundaries[$key] = (float) $feedback->mingrade;
            }
        }
        $moduleinfo->feedbacktext = $texts;
        $moduleinfo->feedbackboundaries = $boundaries;
    }

    /**
     * Grade to pass stored in the gradebook for an existing quiz.
     *
     * @param \cm_info|null $cm Existing module, if any.
     * @return float 0 when there is none.
     */
    private static function stored_gradepass(?\cm_info $cm): float {
        global $CFG;
        if (!$cm) {
            return 0.0;
        }
        require_once($CFG->libdir . '/gradelib.php');
        $item = \grade_item::fetch(['itemtype' => 'mod', 'itemmodule' => 'quiz', 'iteminstance' => $cm->instance,
            'itemnumber' => 0, 'courseid' => $cm->course]);
        return $item ? (float) $item->gradepass : 0.0;
    }

    /**
     * Whether the module will use automatic completion.
     *
     * @param \stdClass $moduleinfo Module data.
     * @param \cm_info|null $cm Existing module, if any.
     * @return bool
     */
    private static function automatic_completion(\stdClass $moduleinfo, ?\cm_info $cm): bool {
        global $CFG;
        require_once($CFG->libdir . '/completionlib.php');
        $mode = property_exists($moduleinfo, 'completion') ? (int) $moduleinfo->completion : ($cm ? (int) $cm->completion : 0);
        return $mode === COMPLETION_TRACKING_AUTOMATIC;
    }

    /**
     * Validation error with the path of the setting.
     *
     * @param string $name Setting name or path below 'settings'.
     * @param string $message English message.
     * @return tool_exception
     */
    private static function invalid(string $name, string $message): tool_exception {
        return new tool_exception('validation_error', "{$name}: {$message}");
    }
}
