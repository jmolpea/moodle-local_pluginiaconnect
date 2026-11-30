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
 * Amendment 3, C.4: responses of a choice activity, with the count of each option.
 *
 * Extended connection (D31). Needs mod/choice:readresponses in the activity. The group is an explicit argument (the
 * core report reads it from the session); separate groups apply (report_helper::activity_participants()), and the
 * counts only include the participants the caller sees. Paginated by participant; each one counts for the exposure
 * budget. Option texts in plain text.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class get_choice_responses extends base_tool {
    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'get_choice_responses';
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
            'Get choice responses',
            'Returns the responses of a choice activity for a teacher who may read them: each option with the number '
                . 'of participants who chose it, and page by page the participants with the options they chose. '
                . 'Optionally for one group. Separate groups apply: counts and participants only cover the groups the '
                . 'teacher sees.',
            [
                'choice_id' => [
                    'type' => 'integer', 'minimum' => 1,
                    'description' => "Identifier of the choice activity, as returned by 'get_course_outline'.",
                ],
                'group_id' => [
                    'type' => 'integer', 'minimum' => 1,
                    'description' => "Optional: only this group, as returned by 'list_course_groups'.",
                ],
            ] + self::paging_properties(),
            ['choice_id'],
            [
                'type' => 'object',
                'properties' => [
                    'choice_id' => ['type' => 'integer'],
                    'name' => ['type' => 'string'],
                    'options' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'option_id' => ['type' => 'integer'],
                                'text' => ['type' => 'string'],
                                'count' => ['type' => 'integer'],
                            ],
                        ],
                    ],
                    'not_answered' => ['type' => 'integer'],
                    'responses' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'user_id' => ['type' => 'integer'],
                                'full_name' => ['type' => 'string'],
                                'option_ids' => ['type' => 'array', 'items' => ['type' => 'integer']],
                                'time' => ['type' => ['string', 'null'], 'format' => 'date-time'],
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
     * The choice the call is about.
     *
     * @param array $args Validated arguments.
     * @return \context
     */
    public function resolve_context(array $args): \context {
        [$cm] = self::activity('choice', (int) $args['choice_id'], 'Choice');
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
        [$cm, $course] = self::activity('choice', (int) $args['choice_id'], 'Choice');
        $info = self::visible_activity($course, (int) $cm->id, 'Choice');
        $context = \context_module::instance($info->id);
        if (!has_capability('mod/choice:readresponses', $context, $call->user)) {
            throw new tool_exception('permission_denied', 'You do not have permission to do this here.');
        }
        $users = report_helper::activity_participants($info, $call->user, 'mod/choice:choose');
        if (isset($args['group_id'])) {
            $groupid = (int) $args['group_id'];
            $allowed = report_helper::activity_groups($info, $call->user);
            $group = groups_get_group($groupid);
            $visible = $allowed === null || in_array($groupid, $allowed, true);
            if (!$group || (int) $group->courseid !== (int) $course->id || !$visible) {
                throw new tool_exception('not_found', 'Group not found in this course.');
            }
            $members = groups_get_members($groupid, 'u.id');
            $users = array_intersect_key($users, $members);
        }
        $choiceid = (int) $info->instance;
        $options = $DB->get_records('choice_options', ['choiceid' => $choiceid], 'id', 'id, text');
        $answers = [];
        if ($users) {
            [$in, $params] = $DB->get_in_or_equal(array_keys($users), SQL_PARAMS_NAMED, 'u');
            $rows = $DB->get_recordset_select(
                'choice_answers',
                "choiceid = :choiceid AND userid {$in}",
                $params + ['choiceid' => $choiceid],
                'id',
                'id, userid, optionid, timemodified'
            );
            foreach ($rows as $row) {
                $answers[(int) $row->userid][] = $row;
            }
            $rows->close();
        }
        $counts = array_fill_keys(array_keys($options), 0);
        foreach ($answers as $rows) {
            foreach ($rows as $row) {
                if (isset($counts[(int) $row->optionid])) {
                    $counts[(int) $row->optionid]++;
                }
            }
        }
        $list = [];
        foreach ($options as $option) {
            $list[] = [
                'option_id' => (int) $option->id,
                'text' => self::plain_stored((string) $option->text, FORMAT_HTML, $context),
                'count' => $counts[(int) $option->id],
            ];
        }
        $answered = array_intersect_key($users, $answers);
        [$page, $next] = self::page($answered, $args);
        $responses = [];
        foreach ($page as $user) {
            $rows = $answers[(int) $user->id];
            $responses[] = [
                'user_id' => (int) $user->id,
                'full_name' => people::name($user, $context),
                'option_ids' => array_map(fn($row) => (int) $row->optionid, $rows),
                'time' => self::iso(max(array_map(fn($row) => (int) $row->timemodified, $rows))),
            ];
        }
        $result = new tool_result([
            'choice_id' => (int) $info->id,
            'name' => self::label($info->get_formatted_name()),
            'options' => $list,
            'not_answered' => count($users) - count($answered),
            'responses' => $responses,
            'total' => count($answered),
            'url' => (new \moodle_url('/mod/choice/report.php', ['id' => $info->id]))->out(false),
        ], count($responses), $next);
        $result->thirdparty = count($responses);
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
        return ['choice_id', 'name', 'not_answered', 'total', 'url',
            'options' => ['*' => ['option_id', 'text', 'count']],
            'responses' => ['*' => ['user_id', 'full_name', 'option_ids', 'time']]];
    }
}
