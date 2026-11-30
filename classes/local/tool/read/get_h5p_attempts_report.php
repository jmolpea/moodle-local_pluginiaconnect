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
use local_pluginiaconnect\local\tool\people;
use local_pluginiaconnect\local\tool\report_helper;
use local_pluginiaconnect\local\tool\tool_definition;
use local_pluginiaconnect\local\tool\tool_exception;
use local_pluginiaconnect\local\tool\tool_requirement;
use local_pluginiaconnect\local\tool\tool_result;

/**
 * Amendment 3, C.4: scores of the attempts of each participant of an H5P activity.
 *
 * Extended connection (D31). Needs mod/h5pactivity:reviewattempts in the activity. Only the summary of each attempt
 * (number, score, maximum, completion, success, duration): never the detailed results, which carry the answers and
 * the correct responses, so the results table is not read at all. Separate groups apply
 * (report_helper::activity_participants()). Paginated by participant; each one counts for the exposure budget.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class get_h5p_attempts_report extends base_tool {
    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'get_h5p_attempts_report';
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
            'Get H5P attempts report',
            'Lists, page by page, the participants of an H5P activity that the signed-in teacher may review, with '
                . 'the summary of each attempt: number, score, maximum score, whether it was completed and passed, '
                . 'and duration. Separate groups apply. The answers and the detailed results of the attempts are never '
                . 'returned.',
            [
                'h5p_id' => [
                    'type' => 'integer', 'minimum' => 1,
                    'description' => "Identifier of the H5P activity, as returned by 'get_course_outline'.",
                ],
            ] + self::paging_properties(),
            ['h5p_id'],
            [
                'type' => 'object',
                'properties' => [
                    'h5p_id' => ['type' => 'integer'],
                    'name' => ['type' => 'string'],
                    'participants' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'user_id' => ['type' => 'integer'],
                                'full_name' => ['type' => 'string'],
                                'attempts' => [
                                    'type' => 'array',
                                    'items' => [
                                        'type' => 'object',
                                        'properties' => [
                                            'attempt' => ['type' => 'integer'],
                                            'score' => ['type' => ['integer', 'null']],
                                            'max_score' => ['type' => ['integer', 'null']],
                                            'completed' => ['type' => ['boolean', 'null']],
                                            'passed' => ['type' => ['boolean', 'null']],
                                            'duration_seconds' => ['type' => ['integer', 'null']],
                                            'time' => ['type' => ['string', 'null'], 'format' => 'date-time'],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                    'total' => ['type' => 'integer'],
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
     * Participants are other users.
     *
     * @return bool
     */
    public static function returns_third_party_data(): bool {
        return true;
    }

    /**
     * The H5P activity the call is about.
     *
     * @param array $args Validated arguments.
     * @return \context
     */
    public function resolve_context(array $args): \context {
        [$cm] = self::activity('h5pactivity', (int) $args['h5p_id'], 'H5P activity');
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
        global $DB;
        [$cm, $course] = self::activity('h5pactivity', (int) $args['h5p_id'], 'H5P activity');
        $info = self::visible_activity($course, (int) $cm->id, 'H5P activity');
        $context = \context_module::instance($info->id);
        if (!has_capability('mod/h5pactivity:reviewattempts', $context, $call->user)) {
            throw new tool_exception('permission_denied', 'You do not have permission to do this here.');
        }
        // Like the core report: without attempt tracking nobody reviews the attempts of others.
        if (!$DB->get_field('h5pactivity', 'enabletracking', ['id' => $info->instance])) {
            throw new tool_exception('permission_denied', 'This activity does not track attempts.');
        }
        $users = report_helper::activity_participants($info, $call->user, 'mod/h5pactivity:submit');
        [$page, $next] = self::page($users, $args);
        $attempts = [];
        if ($page) {
            [$in, $params] = $DB->get_in_or_equal(array_map(fn($u) => (int) $u->id, $page), SQL_PARAMS_NAMED, 'u');
            // Only the summary table: the results table, with the answers, is never read.
            $rows = $DB->get_recordset_select(
                'h5pactivity_attempts',
                "h5pactivityid = :activity AND userid {$in}",
                $params + ['activity' => (int) $info->instance],
                'userid, attempt',
                'id, userid, attempt, rawscore, maxscore, completion, success, duration, timemodified'
            );
            foreach ($rows as $row) {
                $attempts[(int) $row->userid][] = [
                    'attempt' => (int) $row->attempt,
                    'score' => $row->rawscore === null ? null : (int) $row->rawscore,
                    'max_score' => $row->maxscore === null ? null : (int) $row->maxscore,
                    'completed' => $row->completion === null ? null : (bool) $row->completion,
                    'passed' => $row->success === null ? null : (bool) $row->success,
                    'duration_seconds' => $row->duration === null ? null : (int) $row->duration,
                    'time' => self::iso((int) $row->timemodified),
                ];
            }
            $rows->close();
        }
        $participants = [];
        foreach ($page as $user) {
            $participants[] = [
                'user_id' => (int) $user->id,
                'full_name' => people::name($user, $context),
                'attempts' => $attempts[(int) $user->id] ?? [],
            ];
        }
        $result = new tool_result([
            'h5p_id' => (int) $info->id,
            'name' => self::label($info->get_formatted_name()),
            'participants' => $participants,
            'total' => count($users),
            'url' => (new \moodle_url('/mod/h5pactivity/report.php', ['a' => $info->instance]))->out(false),
        ], count($participants), $next);
        $result->thirdparty = count($participants);
        return $result;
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
        return ['h5p_id', 'name', 'total', 'url', 'participants' => ['*' => ['user_id', 'full_name',
            'attempts' => ['*' => ['attempt', 'score', 'max_score', 'completed', 'passed', 'duration_seconds', 'time']]]]];
    }
}
