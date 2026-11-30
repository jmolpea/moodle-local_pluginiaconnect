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
 * Amendment 3, C.1.6: views and distinct users of each activity of a course in a period (the activity report).
 *
 * The same counts as the activity report of Moodle: read events of the standard log at activity level, without
 * anonymous events. Only counts, never who viewed what. The period is compulsory and limited (D25).
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class get_course_activity_views extends base_tool {
    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'get_course_activity_views';
    }

    /**
     * Tool definition.
     *
     * @return tool_definition
     */
    public static function definition(): tool_definition {
        return new tool_definition(
            self::name(),
            'Get course activity views',
            'Returns, for each activity of a course that the signed-in teacher can see, how many times it was viewed and '
                . 'by how many distinct people in a period of at most 31 days, as the activity report of the site counts '
                . 'them. With separate groups, only the people of the teacher\'s groups count. Only totals are returned, '
                . 'never who viewed what. Activities without views are listed with zero.',
            ['course_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Course id.']]
                + report_helper::interval_properties(),
            ['course_id', 'from', 'to'],
            [
                'type' => 'object',
                'properties' => [
                    'course_id' => ['type' => 'integer'],
                    'from' => ['type' => 'string', 'format' => 'date-time'],
                    'to' => ['type' => 'string', 'format' => 'date-time'],
                    'before_retention' => ['type' => 'boolean'],
                    'activities' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'activity_id' => ['type' => 'integer'],
                                'name' => ['type' => 'string'],
                                'type' => ['type' => 'string'],
                                'views' => ['type' => 'integer'],
                                'distinct_users' => ['type' => 'integer'],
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
        return new tool_requirement(profile::TEACHER, 'reports.read', ['report/outline:view']);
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
        [$from, $to] = report_helper::interval($args);
        $table = report_helper::log_table();
        $params = ['courseid' => $course->id, 'modlevel' => CONTEXT_MODULE, 'tfrom' => $from, 'tto' => $to];
        // Views per activity and person; the people are never returned, only used to apply groups below.
        $rows = $DB->get_recordset_sql(
            "SELECT contextinstanceid AS cmid, userid, COUNT('x') AS views
               FROM {" . $table . "}
              WHERE courseid = :courseid AND anonymous = 0 AND crud = 'r' AND contextlevel = :modlevel
                AND timecreated >= :tfrom AND timecreated < :tto
           GROUP BY contextinstanceid, userid",
            $params
        );
        $byactivity = [];
        foreach ($rows as $row) {
            $byactivity[(int) $row->cmid][(int) $row->userid] = (int) $row->views;
        }
        $rows->close();
        $activities = [];
        $members = [];
        $coursegroups = people::restricted_groups($course, $call->context, $call->user);
        foreach (get_fast_modinfo($course, $call->user->id)->get_cms() as $cm) {
            if (!$cm->uservisible || $cm->deletioninprogress) {
                continue;
            }
            $viewers = $byactivity[(int) $cm->id] ?? [];
            // Separate groups without access to all groups, in the activity or in the whole course (activities
            // without group support follow the course): only the people of the caller's groups count (D25).
            $groups = report_helper::activity_groups($cm, $call->user) ?? $coursegroups;
            if ($groups !== null) {
                sort($groups);
                $key = implode(',', $groups);
                if (!isset($members[$key])) {
                    $members[$key] = [(int) $call->user->id => true];
                    $users = $groups ? (groups_get_groups_members($groups, null, 'u.id') ?: []) : [];
                    foreach ($users as $user) {
                        $members[$key][(int) $user->id] = true;
                    }
                }
                $viewers = array_intersect_key($viewers, $members[$key]);
            }
            $activities[] = [
                'activity_id' => (int) $cm->id,
                'name' => self::label($cm->get_formatted_name()),
                'type' => (string) $cm->modname,
                'views' => array_sum($viewers),
                'distinct_users' => count($viewers),
            ];
        }
        return new tool_result([
            'course_id' => (int) $course->id,
            'from' => self::iso($from),
            'to' => self::iso($to),
            'before_retention' => report_helper::before_retention($from),
            'activities' => $activities,
            'url' => (new \moodle_url('/report/outline/index.php', ['id' => $course->id]))->out(false),
        ], count($activities));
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
        return ['course_id', 'from', 'to', 'before_retention', 'url',
            'activities' => ['*' => ['activity_id', 'name', 'type', 'views', 'distinct_users']]];
    }
}
