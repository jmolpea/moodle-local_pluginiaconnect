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
use local_pluginiaconnect\local\tool\report_helper;
use local_pluginiaconnect\local\tool\tool_definition;
use local_pluginiaconnect\local\tool\tool_exception;
use local_pluginiaconnect\local\tool\tool_requirement;
use local_pluginiaconnect\local\tool\tool_result;

/**
 * Amendment 3, C.4: aggregated results of a feedback activity.
 *
 * Extended connection (D31). Needs mod/feedback:viewreports in the activity. Aggregates only, whatever the anonymity
 * of the feedback: never who answered, never a single response, never the text of free-text answers (only how many
 * there are). Multiple choice: count per option; numeric: count and average. With separate groups, only the
 * responses of the participants the caller sees count, and in an anonymous feedback no answer is given below
 * FEEDBACK_MIN_ANONYMOUS_COUNT_IN_GROUP responses, as on the core analysis page. No row about a person leaves the
 * site, so nothing counts for the exposure budget.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class get_feedback_analysis extends base_tool {
    /** @var int Most questions returned. */
    private const MAX_ITEMS = 100;

    /** @var int Most identifiers in one IN list. */
    private const CHUNK = 500;

    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'get_feedback_analysis';
    }

    /**
     * Endpoint of the tool (amendment 3, D31).
     *
     * @return string
     */
    public static function endpoint(): string {
        return 'extended';
    }

    /**
     * Tool definition.
     *
     * @return tool_definition
     */
    public static function definition(): tool_definition {
        return new tool_definition(
            self::name(),
            'Get feedback analysis',
            'Returns the aggregated results of a feedback (survey) activity for a teacher who may see its reports: the '
                . 'number of responses and, per question, the count of each option (multiple choice), the average '
                . '(numeric) or only how many answered (free text, whose texts are never returned). Never who answered. '
                . 'Separate groups apply; in an anonymous feedback, no answers are given when fewer than 2 responses '
                . 'come from the groups the teacher sees.',
            [
                'feedback_id' => [
                    'type' => 'integer', 'minimum' => 1,
                    'description' => "Identifier of the feedback activity, as returned by 'get_course_outline'.",
                ],
            ],
            ['feedback_id'],
            [
                'type' => 'object',
                'properties' => [
                    'feedback_id' => ['type' => 'integer'],
                    'name' => ['type' => 'string'],
                    'anonymous' => ['type' => 'boolean'],
                    'responses' => ['type' => 'integer'],
                    'questions' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'question' => ['type' => 'string'],
                                'type' => ['type' => 'string'],
                                'answered' => ['type' => 'integer'],
                                'average' => ['type' => ['number', 'null']],
                                'options' => [
                                    'type' => 'array',
                                    'items' => [
                                        'type' => 'object',
                                        'properties' => [
                                            'text' => ['type' => 'string'],
                                            'count' => ['type' => 'integer'],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                    'truncated' => ['type' => 'boolean'],
                    'note' => ['type' => ['string', 'null']],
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
        return new tool_requirement(profile::TEACHER, 'reports.read');
    }

    /**
     * The feedback the call is about.
     *
     * @param array $args Validated arguments.
     * @return \context
     */
    public function resolve_context(array $args): \context {
        [$cm] = self::activity('feedback', (int) $args['feedback_id'], 'Feedback');
        return \context_module::instance($cm->id);
    }

    /**
     * Options of a multiple choice question, from its stored presentation ("r>>>>>one|two<<<<<1").
     *
     * @param string $presentation Stored presentation.
     * @return array [type letter, option labels]
     */
    private static function choice_options(string $presentation): array {
        $type = 'r';
        if (str_contains($presentation, '>>>>>')) {
            [$type, $presentation] = explode('>>>>>', $presentation, 2);
        }
        if (str_contains($presentation, '<<<<<')) {
            [$presentation] = explode('<<<<<', $presentation, 2);
        }
        $options = [];
        foreach (explode('|', $presentation) as $option) {
            // Rated choices store "value####label".
            $parts = explode('####', $option, 2);
            $options[] = trim(end($parts));
        }
        return [$type, $options];
    }

    /**
     * Runs the tool.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call data.
     * @return tool_result
     */
    public function execute(array $args, call_context $call): tool_result {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/feedback/lib.php');
        [$cm, $course] = self::activity('feedback', (int) $args['feedback_id'], 'Feedback');
        $info = self::visible_activity($course, (int) $cm->id, 'Feedback');
        $context = \context_module::instance($info->id);
        if (!has_capability('mod/feedback:viewreports', $context, $call->user)) {
            throw new tool_exception('permission_denied', 'You do not have permission to do this here.');
        }
        $feedback = $DB->get_record('feedback', ['id' => $info->instance], 'id, anonymous', MUST_EXIST);
        // Ids of the responses that count, read in chunks so that no query carries a huge list (review 1126-04).
        $params = ['feedback' => (int) $feedback->id];
        $groupfiltered = report_helper::activity_groups($info, $call->user) !== null;
        if (!$groupfiltered) {
            $completed = $DB->get_fieldset_select('feedback_completed', 'id', 'feedback = :feedback', $params);
        } else {
            $completed = [];
            $visible = array_keys(report_helper::activity_participants($info, $call->user, 'mod/feedback:complete'));
            foreach (array_chunk($visible, self::CHUNK) as $chunk) {
                [$in, $inparams] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'u');
                $completed = array_merge($completed, $DB->get_fieldset_select(
                    'feedback_completed',
                    'id',
                    "feedback = :feedback AND userid {$in}",
                    $params + $inparams
                ));
            }
        }
        $anonymous = (int) $feedback->anonymous === FEEDBACK_ANONYMOUS_YES;
        // As in core (analysis.php, FEEDBACK_MIN_ANONYMOUS_COUNT_IN_GROUP): an anonymous feedback seen through groups
        // shows no answers below the minimum number of responses, which would point to who answered.
        if ($anonymous && $groupfiltered && count($completed) < FEEDBACK_MIN_ANONYMOUS_COUNT_IN_GROUP) {
            return new tool_result([
                'feedback_id' => (int) $info->id,
                'name' => self::label($info->get_formatted_name()),
                'anonymous' => true,
                'responses' => count($completed),
                'questions' => [],
                'truncated' => false,
                'note' => 'This feedback is anonymous and fewer than ' . FEEDBACK_MIN_ANONYMOUS_COUNT_IN_GROUP
                    . ' responses come from the groups you see, so no answers are shown, as on the analysis page.',
                'url' => (new \moodle_url('/mod/feedback/analysis.php', ['id' => $info->id]))->out(false),
            ], 0);
        }
        $items = $DB->get_records_select(
            'feedback_item',
            'feedback = :feedback AND hasvalue = 1',
            ['feedback' => (int) $feedback->id],
            'position, id',
            'id, name, typ, presentation'
        );
        $truncated = count($items) > self::MAX_ITEMS;
        $items = array_slice($items, 0, self::MAX_ITEMS, true);
        $values = [];
        if ($items) {
            [$iin, $iparams] = $DB->get_in_or_equal(array_keys($items), SQL_PARAMS_NAMED, 'i');
            foreach (array_chunk($completed, self::CHUNK) as $chunk) {
                [$cin, $cparams] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'c');
                $rows = $DB->get_recordset_select(
                    'feedback_value',
                    "completed {$cin} AND item {$iin}",
                    $cparams + $iparams,
                    '',
                    'id, item, value'
                );
                foreach ($rows as $row) {
                    $values[(int) $row->item][] = (string) $row->value;
                }
                $rows->close();
            }
        }
        $questions = [];
        foreach ($items as $item) {
            $answers = array_values(array_filter($values[(int) $item->id] ?? [], fn($v) => trim($v) !== ''));
            $question = [
                'question' => self::plain_stored((string) $item->name, FORMAT_HTML, $context),
                'type' => (string) $item->typ,
                'answered' => count($answers),
                'average' => null,
                'options' => [],
            ];
            if ($item->typ === 'multichoice' || $item->typ === 'multichoicerated') {
                [, $labels] = self::choice_options((string) $item->presentation);
                $counts = array_fill(0, count($labels), 0);
                foreach ($answers as $answer) {
                    foreach (explode('|', $answer) as $index) {
                        $index = (int) $index - 1;
                        if (isset($counts[$index])) {
                            $counts[$index]++;
                        }
                    }
                }
                foreach ($labels as $index => $label) {
                    $question['options'][] = [
                        'text' => self::plain_stored($label, FORMAT_HTML, $context),
                        'count' => $counts[$index],
                    ];
                }
            } else if ($item->typ === 'numeric') {
                $numbers = array_map('floatval', array_filter($answers, 'is_numeric'));
                $question['average'] = $numbers ? round(array_sum($numbers) / count($numbers), 2) : null;
            }
            $questions[] = $question;
        }
        return new tool_result([
            'feedback_id' => (int) $info->id,
            'name' => self::label($info->get_formatted_name()),
            'anonymous' => $anonymous,
            'responses' => count($completed),
            'questions' => $questions,
            'truncated' => $truncated,
            'note' => null,
            'url' => (new \moodle_url('/mod/feedback/analysis.php', ['id' => $info->id]))->out(false),
        ], count($questions));
    }

    /**
     * Output fields.
     *
     * @param string $profile Profile of the token.
     * @return array
     */
    public static function output_fields(string $profile): array {
        if (!profile::at_least($profile, profile::TEACHER)) {
            return [];
        }
        return ['feedback_id', 'name', 'anonymous', 'responses', 'truncated', 'note', 'url',
            'questions' => ['*' => ['question', 'type', 'answered', 'average', 'options' => ['*' => ['text', 'count']]]]];
    }
}
