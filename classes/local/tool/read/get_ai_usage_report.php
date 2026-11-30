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
use local_pluginiaconnect\local\tool\tool_requirement;
use local_pluginiaconnect\local\tool\tool_result;

/**
 * Amendment 3, C.1.9: use of the AI features of the site in a course, as the AI usage report of the course counts it.
 *
 * Only on sites with the course AI usage report (Moodle 5.x): elsewhere the tool is not listed nor run (D27, see
 * {@see self::available()}). Totals by action and provider, never who used it, never the text of the prompts, the
 * answers or the error messages. Separate groups apply as in the core report. One fixed query with bound parameters.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class get_ai_usage_report extends base_tool {
    /** @var string Class of the core report the tool depends on. */
    private const CORE_REPORT = '\\report_aiusage\\reportbuilder\\local\\systemreports\\course_usage';

    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'get_ai_usage_report';
    }

    /**
     * Whether this site has what the tool needs (D27): the AI usage report of courses, from Moodle 5.x.
     *
     * @return bool
     */
    public static function available(): bool {
        return \core_component::get_component_directory('report_aiusage') !== null && class_exists(self::CORE_REPORT);
    }

    /**
     * Tool definition.
     *
     * @return tool_definition
     */
    public static function definition(): tool_definition {
        return new tool_definition(
            self::name(),
            'Get AI usage report',
            'Returns how the AI features of the site were used in a course during a period of at most 31 days, as the '
                . 'AI usage report of the course counts them: number of requests, successful requests and tokens, by '
                . 'action and provider. With separate groups, only the people of the teacher\'s groups count. Only '
                . 'totals are returned, never who made a request nor the text of any prompt or answer.',
            ['course_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Course id.']]
                + report_helper::interval_properties(),
            ['course_id', 'from', 'to'],
            [
                'type' => 'object',
                'properties' => [
                    'course_id' => ['type' => 'integer'],
                    'from' => ['type' => 'string', 'format' => 'date-time'],
                    'to' => ['type' => 'string', 'format' => 'date-time'],
                    'usage' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'action' => ['type' => 'string'],
                                'provider' => ['type' => 'string'],
                                'requests' => ['type' => 'integer'],
                                'successful' => ['type' => 'integer'],
                                'prompt_tokens' => ['type' => 'integer'],
                                'completion_tokens' => ['type' => 'integer'],
                            ],
                        ],
                    ],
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
        return new tool_requirement(profile::TEACHER, 'reports.read', ['report/aiusage:view']);
    }

    /**
     * The tool acts on one course.
     *
     * @param array $args Validated arguments.
     * @return \context
     */
    public function resolve_context(array $args): \context {
        return \context_course::instance(self::course((int) $args['course_id'])->id);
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
        $course = self::course((int) $args['course_id']);
        $context = \context_course::instance($course->id);
        require_capability('report/aiusage:view', $context);
        [$from, $to] = report_helper::interval($args);
        $params = ['courseid' => $course->id, 'tfrom' => $from, 'tto' => $to];
        $groupsql = '';
        $groups = people::restricted_groups($course, $context, $call->user);
        if ($groups !== null) {
            if (!$groups) {
                $groupsql = ' AND 1 = 2';
            } else {
                [$in, $inparams] = $DB->get_in_or_equal($groups, SQL_PARAMS_NAMED, 'grp');
                $groupsql = " AND r.userid IN (SELECT gm.userid FROM {groups_members} gm WHERE gm.groupid {$in})";
                $params += $inparams;
            }
        }
        $rows = $DB->get_recordset_sql(
            "SELECT r.actionname, r.provider, COUNT(r.id) AS requests, SUM(r.success) AS successful,
                    SUM(COALESCE(r.prompttokens, 0)) AS prompttokens, SUM(COALESCE(r.completiontokens, 0)) AS completiontokens
               FROM {ai_action_register} r
              WHERE r.courseid = :courseid AND r.timecreated >= :tfrom AND r.timecreated < :tto{$groupsql}
           GROUP BY r.actionname, r.provider
           ORDER BY r.actionname, r.provider",
            $params
        );
        $usage = [];
        foreach ($rows as $row) {
            $usage[] = [
                'action' => self::label((string) $row->actionname),
                'provider' => self::label((string) $row->provider),
                'requests' => (int) $row->requests,
                'successful' => (int) $row->successful,
                'prompt_tokens' => (int) $row->prompttokens,
                'completion_tokens' => (int) $row->completiontokens,
            ];
        }
        $rows->close();
        return new tool_result([
            'course_id' => (int) $course->id,
            'from' => self::iso($from),
            'to' => self::iso($to),
            'usage' => $usage,
            'url' => (new \moodle_url('/report/aiusage/index.php', ['id' => $course->id]))->out(false),
        ], count($usage));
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
        return ['course_id', 'from', 'to', 'url',
            'usage' => ['*' => ['action', 'provider', 'requests', 'successful', 'prompt_tokens', 'completion_tokens']]];
    }
}
