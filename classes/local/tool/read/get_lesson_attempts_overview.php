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
 * Amendment 3, C.4: overview of the attempts at a lesson, one row per participant.
 *
 * Extended connection (D31). Needs mod/lesson:viewreports in the activity. Only the finished attempts of the grades
 * table (number, best and last grade, date): the answers table, with what each student answered, is never read.
 * Separate groups apply. Paginated by participant; each one counts for the exposure budget.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class get_lesson_attempts_overview extends base_tool {
    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'get_lesson_attempts_overview';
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
            'Get lesson attempts overview',
            'Returns, for a teacher who may see the reports of a lesson, each participant with the number of finished '
                . 'attempts, the highest and the last grade (as a percentage) and the date of the last one. Never the '
                . 'answers. Separate groups apply.',
            [
                'lesson_id' => [
                    'type' => 'integer', 'minimum' => 1,
                    'description' => "Identifier of the lesson activity, as returned by 'get_course_outline'.",
                ],
            ] + self::paging_properties(),
            ['lesson_id'],
            [
                'type' => 'object',
                'properties' => [
                    'lesson_id' => ['type' => 'integer'],
                    'name' => ['type' => 'string'],
                    'participants' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'user_id' => ['type' => 'integer'],
                                'full_name' => ['type' => 'string'],
                                'attempts' => ['type' => 'integer'],
                                'best_grade_percent' => ['type' => ['number', 'null']],
                                'last_grade_percent' => ['type' => ['number', 'null']],
                                'last_attempt' => ['type' => ['string', 'null'], 'format' => 'date-time'],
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
     * The lesson the call is about.
     *
     * @param array $args Validated arguments.
     * @return \context
     */
    public function resolve_context(array $args): \context {
        [$cm] = self::activity('lesson', (int) $args['lesson_id'], 'Lesson');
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
        [$cm, $course] = self::activity('lesson', (int) $args['lesson_id'], 'Lesson');
        $info = self::visible_activity($course, (int) $cm->id, 'Lesson');
        $context = \context_module::instance($info->id);
        if (!has_capability('mod/lesson:viewreports', $context, $call->user)) {
            throw new tool_exception('permission_denied', 'You do not have permission to do this here.');
        }
        $users = report_helper::activity_participants($info, $call->user, 'mod/lesson:view');
        [$page, $next] = self::page($users, $args);
        $grades = [];
        if ($page) {
            [$in, $params] = $DB->get_in_or_equal(array_map(fn($u) => (int) $u->id, $page), SQL_PARAMS_NAMED, 'u');
            // Only the grades table: the attempts table, with the answers, is never read.
            $rows = $DB->get_recordset_select(
                'lesson_grades',
                "lessonid = :lesson AND userid {$in}",
                $params + ['lesson' => (int) $info->instance],
                'userid, completed, id',
                'id, userid, grade, completed'
            );
            foreach ($rows as $row) {
                $grades[(int) $row->userid][] = $row;
            }
            $rows->close();
        }
        $participants = [];
        foreach ($page as $user) {
            $rows = $grades[(int) $user->id] ?? [];
            $last = $rows ? end($rows) : null;
            $participants[] = [
                'user_id' => (int) $user->id,
                'full_name' => people::name($user, $context),
                'attempts' => count($rows),
                'best_grade_percent' => $rows ? round(max(array_map(fn($r) => (float) $r->grade, $rows)), 2) : null,
                'last_grade_percent' => $last ? round((float) $last->grade, 2) : null,
                'last_attempt' => $last ? self::iso((int) $last->completed) : null,
            ];
        }
        $result = new tool_result([
            'lesson_id' => (int) $info->id,
            'name' => self::label($info->get_formatted_name()),
            'participants' => $participants,
            'total' => count($users),
            'url' => (new \moodle_url('/mod/lesson/report.php', ['id' => $info->id]))->out(false),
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
        return ['lesson_id', 'name', 'total', 'url', 'participants' => ['*' => ['user_id', 'full_name', 'attempts',
            'best_grade_percent', 'last_grade_percent', 'last_attempt']]];
    }
}
