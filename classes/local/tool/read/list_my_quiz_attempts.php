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

namespace local_pluginiaconnect\local\tool\read;

use local_pluginiaconnect\local\policy\profile;
use local_pluginiaconnect\local\tool\base_tool;
use local_pluginiaconnect\local\tool\call_context;
use local_pluginiaconnect\local\tool\tool_definition;
use local_pluginiaconnect\local\tool\tool_exception;
use local_pluginiaconnect\local\tool\tool_requirement;
use local_pluginiaconnect\local\tool\tool_result;

/**
 * Amendment 3, C.2.12: the signed-in student's own attempts at one quiz.
 *
 * Needs mod/quiz:attempt or mod/quiz:reviewmyattempts in the activity (mod/quiz/db/access.php, 4.5 and 5.3). The
 * mark of an attempt is given only when the review options of the quiz show marks at that moment
 * (quiz_get_review_options() with question_display_options::MARK_AND_MAX), as the quiz page does. Never a
 * question, an answer, a review page or the overall feedback. Previews are left out.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class list_my_quiz_attempts extends base_tool {
    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'list_my_quiz_attempts';
    }

    /**
     * Tool definition.
     *
     * @return tool_definition
     */
    public static function definition(): tool_definition {
        return new tool_definition(
            self::name(),
            'List my quiz attempts',
            'Lists the attempts of the signed-in student at one quiz, the 50 most recent at most, with their state, '
                . 'dates and mark, the mark only when the review options of the quiz show it at that moment. It also says '
                . 'whether another attempt is possible now and, if not, why. Questions, answers and reviews are never returned.',
            [
                'quiz_id' => [
                    'type' => 'integer', 'minimum' => 1,
                    'description' => "Identifier of the quiz activity, as returned by 'get_course_outline'.",
                ],
            ],
            ['quiz_id'],
            [
                'type' => 'object',
                'properties' => [
                    'quiz_id' => ['type' => 'integer'],
                    'name' => ['type' => 'string'],
                    'grade_max' => ['type' => ['string', 'null']],
                    'attempt_count' => ['type' => 'integer'],
                    'attempts' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'attempt' => ['type' => 'integer'],
                                'state' => ['type' => 'string'],
                                'started' => ['type' => ['string', 'null'], 'format' => 'date-time'],
                                'finished' => ['type' => ['string', 'null'], 'format' => 'date-time'],
                                'grade' => ['type' => ['string', 'null']],
                            ],
                        ],
                    ],
                    'can_start_new_attempt' => ['type' => 'boolean'],
                    'reasons' => ['type' => 'array', 'items' => ['type' => 'string']],
                    'url' => ['type' => 'string', 'format' => 'uri'],
                ],
            ]
        );
    }

    /**
     * Requirements.
     *
     * @return tool_requirement
     */
    public static function requirement(): tool_requirement {
        return new tool_requirement(profile::STUDENT, 'grades.read', ['mod/quiz:view']);
    }

    /**
     * The quiz the call is about.
     *
     * @param array $args Validated arguments.
     * @return \context
     */
    public function resolve_context(array $args): \context {
        [$cm] = self::activity('quiz', (int) $args['quiz_id'], 'Quiz');
        return \context_module::instance($cm->id);
    }

    /**
     * Runs the tool.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call data.
     * @return tool_result
     */
    public function execute(array $args, call_context $call): tool_result {
        global $CFG;
        require_once($CFG->dirroot . '/mod/quiz/locallib.php');
        [$cm, $course] = self::activity('quiz', (int) $args['quiz_id'], 'Quiz');
        $info = self::visible_activity($course, (int) $cm->id, 'Quiz');
        $context = \context_module::instance($info->id);
        if (!has_any_capability(['mod/quiz:attempt', 'mod/quiz:reviewmyattempts'], $context, $call->user)) {
            throw new tool_exception('permission_denied', 'You do not have permission to do this here.');
        }
        $userid = (int) $call->user->id;
        $quizobj = \mod_quiz\quiz_settings::create((int) $info->instance, $userid);
        $quiz = $quizobj->get_quiz();
        $attempts = quiz_get_user_attempts($quiz->id, $userid, 'all', false);
        $total = count($attempts);
        $hasgrades = quiz_has_grades($quiz);
        $list = [];
        $lastfinished = null;
        foreach ($attempts as $attempt) {
            $options = quiz_get_review_options($quiz, $attempt, $context);
            $finished = $attempt->state === \mod_quiz\quiz_attempt::FINISHED;
            $showmark = $finished && $hasgrades && $attempt->sumgrades !== null
                && $options->marks >= \question_display_options::MARK_AND_MAX;
            $list[] = [
                'attempt' => (int) $attempt->attempt,
                'state' => (string) $attempt->state,
                'started' => self::iso((int) $attempt->timestart),
                'finished' => $finished ? self::iso((int) $attempt->timefinish) : null,
                'grade' => $showmark ? self::label(quiz_format_grade($quiz, quiz_rescale_grade($attempt->sumgrades, $quiz, false)))
                    : null,
            ];
            if ($finished) {
                $lastfinished = $attempt;
            }
        }
        $reasons = [];
        if (has_capability('mod/quiz:attempt', $context, $call->user)) {
            $manager = $quizobj->get_access_manager(time());
            $unfinished = array_filter($attempts, static fn($a) => $a->state !== \mod_quiz\quiz_attempt::FINISHED
                && $a->state !== \mod_quiz\quiz_attempt::ABANDONED);
            $messages = array_merge(
                $manager->prevent_access(),
                $unfinished ? [] : $manager->prevent_new_attempt(count($attempts), $lastfinished ?: false)
            );
            foreach ($messages as $message) {
                $reasons[] = self::label((string) $message);
            }
            $canstart = !$unfinished && !$reasons;
        } else {
            $reasons[] = 'You can review your attempts at this quiz but not make new ones.';
            $canstart = false;
        }
        return new tool_result([
            'quiz_id' => (int) $info->id,
            'name' => self::label($info->get_formatted_name()),
            'grade_max' => $hasgrades ? self::label(quiz_format_grade($quiz, $quiz->grade)) : null,
            // The 50 most recent attempts at most; attempt_count gives them all.
            'attempts' => array_slice($list, -50),
            'attempt_count' => $total,
            'can_start_new_attempt' => $canstart,
            'reasons' => array_values(array_filter($reasons, static fn($r) => $r !== '')),
            'url' => (new \moodle_url('/mod/quiz/view.php', ['id' => $info->id]))->out(false),
        ], count($list));
    }

    /**
     * Output fields.
     *
     * @param string $profile Profile of the token.
     * @return array
     */
    public static function output_fields(string $profile): array {
        return ['quiz_id', 'name', 'grade_max', 'attempt_count', 'can_start_new_attempt', 'reasons', 'url',
            'attempts' => ['*' => ['attempt', 'state', 'started', 'finished', 'grade']]];
    }
}
