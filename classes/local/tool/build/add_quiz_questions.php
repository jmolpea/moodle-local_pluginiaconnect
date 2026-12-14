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

namespace local_pluginiaconnect\local\tool\build;

use local_pluginiaconnect\local\build\limits;
use local_pluginiaconnect\local\build\question_service;
use local_pluginiaconnect\local\policy\profile;
use local_pluginiaconnect\local\tool\call_context;
use local_pluginiaconnect\local\tool\tool_definition;
use local_pluginiaconnect\local\tool\tool_exception;
use local_pluginiaconnect\local\tool\tool_requirement;
use local_pluginiaconnect\local\tool\tool_result;
use local_pluginiaconnect\local\tool\write_tool;

/**
 * Amendment 4, B11: creates questions in the question bank of a quiz and adds them to the quiz, with their marks and
 * pages (spec 3.4).
 *
 * Course-building connection (E4-5), scope build.write, two-step confirmation (E4-7). Thin wrapper of question_service,
 * which apply_course_plan shares: the preview validates and describes; the execution creates. Needs mod/quiz:manage on
 * the quiz and moodle/question:add where the questions are kept (Moodle 4.5: the course; 5.0+: the quiz). Refuses with
 * conflict a quiz that students have already attempted. Additive: it never changes nor removes a question already in
 * the quiz.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class add_quiz_questions extends write_tool {
    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'add_quiz_questions';
    }

    /**
     * Endpoint of the tool (amendment 4, E4-5).
     *
     * @return string
     */
    public static function endpoint(): string {
        return 'build';
    }

    /**
     * Tool definition.
     *
     * @return tool_definition
     */
    public static function definition(): tool_definition {
        return new tool_definition(
            self::name(),
            'Add quiz questions',
            'Creates questions (multiple choice, true/false, short answer, numerical, matching, essay or description) '
                . 'in the question bank of one quiz and adds them after its current questions or on the pages given, '
                . 'with their marks and the grade rules of the question forms of the site. It never changes nor removes '
                . 'the questions already in the quiz, and it refuses a quiz that students have already attempted.'
                . self::two_step_text(true),
            [
                'quiz_id' => [
                    'type' => 'integer', 'minimum' => 1,
                    'description' => "Course module identifier of the quiz, from 'get_course_structure'.",
                ],
                'questions' => question_service::schema(),
            ] + self::control_properties(),
            ['quiz_id', 'questions'],
            self::result_schema([
                'quiz_id' => ['type' => 'integer'],
                'quiz_name' => ['type' => 'string'],
                'course_id' => ['type' => 'integer'],
                'question_ids' => ['type' => 'array', 'items' => ['type' => 'integer']],
                'questions_added' => ['type' => 'integer'],
                'quiz_total_marks' => ['type' => 'number'],
                'url' => ['type' => 'string', 'format' => 'uri'],
            ]),
            false,
            // Directory rule: every tool that changes data says destructiveHint (mcp_catalog_test).
            true,
            false
        );
    }

    /**
     * Requirements: the teacher profile and the write scope of the course-building connection (E4-8, E4-9).
     *
     * @return tool_requirement
     */
    public static function requirement(): tool_requirement {
        return new tool_requirement(
            profile::TEACHER,
            'build.write',
            ['mod/quiz:manage', 'moodle/question:add'],
            true,
            tool_requirement::APPROVAL_CONFIRM
        );
    }

    /**
     * The quiz.
     *
     * @param array $args Validated arguments.
     * @return \context
     */
    public function resolve_context(array $args): \context {
        $cm = get_coursemodule_from_id('quiz', (int) $args['quiz_id']);
        if (!$cm) {
            throw self::activity_not_found('Quiz', (int) $args['quiz_id']);
        }
        self::course((int) $cm->course);
        return \context_module::instance($cm->id);
    }

    /**
     * Loads the quiz and checks that questions can be added to it.
     *
     * @param array $args Validated arguments.
     * @return array [cm_info, course record]
     */
    private static function plan(array $args): array {
        global $CFG;
        require_once($CFG->dirroot . '/mod/quiz/locallib.php');
        if (limits::args_bytes(self::change_args($args)) > limits::MAX_ARGS_BYTES) {
            throw new tool_exception(
                'validation_error',
                'The arguments are larger than ' . limits::MAX_ARGS_BYTES . ' bytes: split the questions into several calls.'
            );
        }
        $cmid = (int) $args['quiz_id'];
        $cm = get_coursemodule_from_id('quiz', $cmid);
        if (!$cm) {
            throw self::activity_not_found('Quiz', $cmid);
        }
        $course = self::course((int) $cm->course);
        $info = self::visible_activity($course, $cmid, 'Quiz');
        if (!empty($info->deletioninprogress)) {
            throw self::activity_not_found('Quiz', $cmid);
        }
        if (quiz_has_attempts((int) $info->instance)) {
            throw question_service::attempts_conflict();
        }
        question_service::validate($args['questions'], 'questions');
        return [$info, $course];
    }

    /**
     * Description of the change.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call context.
     * @return string|null
     */
    public function preview(array $args, call_context $call): ?string {
        global $DB;
        [$info, $course] = self::plan($args);
        $existing = $DB->count_records('quiz_slots', ['quizid' => $info->instance]);
        $lines = array_merge(
            ["Add to the quiz '" . self::label($info->get_formatted_name()) . "' (Course: "
                . self::label(format_string($course->fullname, true, ['context' => \context_course::instance($course->id)]))
                . '):'],
            question_service::describe($args['questions']),
            [
                question_service::describe_bank($info),
                'The quiz has ' . $existing . ($existing === 1 ? ' question' : ' questions')
                    . ' now; they are kept, and the new ones go after them or on the pages given.',
            ]
        );
        return implode(' ', $lines);
    }

    /**
     * Applies the change.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call context.
     * @return tool_result
     */
    public function execute(array $args, call_context $call): tool_result {
        global $DB;
        [$info, $course] = self::plan($args);
        $ids = question_service::add_to_quiz($info, $args['questions'], (int) $call->user->id);
        $sumgrades = (float) $DB->get_field('quiz', 'sumgrades', ['id' => $info->instance]);
        return new tool_result([
            'quiz_id' => (int) $info->id,
            'quiz_name' => self::label($info->get_formatted_name()),
            'course_id' => (int) $course->id,
            'question_ids' => $ids,
            'questions_added' => count($ids),
            'quiz_total_marks' => round($sumgrades, 2),
            'url' => (new \moodle_url('/mod/quiz/edit.php', ['cmid' => $info->id]))->out(false),
        ], count($ids), null, 'course_module', (int) $info->id);
    }

    /**
     * Output fields.
     *
     * @param string $profile Profile.
     * @return array
     */
    public static function output_fields(string $profile): array {
        return ['quiz_id', 'quiz_name', 'course_id', 'question_ids', 'questions_added', 'quiz_total_marks', 'url'];
    }
}
