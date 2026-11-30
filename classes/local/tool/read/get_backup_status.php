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

use local_pluginiaconnect\local\config;
use local_pluginiaconnect\local\policy\profile;
use local_pluginiaconnect\local\tool\base_tool;
use local_pluginiaconnect\local\tool\call_context;
use local_pluginiaconnect\local\tool\tool_definition;
use local_pluginiaconnect\local\tool\tool_requirement;
use local_pluginiaconnect\local\tool\tool_result;

/**
 * Amendment 3, C.1.8: state of the last automated backup of each course (the backups report of the site).
 *
 * Only the state and the times kept by Moodle for the automated backups. Never the backup files, their names, the
 * destination folder nor any path. Courses whose last backup failed come first.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class get_backup_status extends base_tool {
    /** @var string[] States of an automated backup as Moodle stores them, in a one-character field. */
    public const STATES = [0 => 'error', 1 => 'ok', 2 => 'unfinished', 3 => 'skipped', 4 => 'warning', 5 => 'not_yet_run',
        6 => 'queued'];

    /** @var string[] Setting of the automated backups. */
    private const MODES = [0 => 'disabled', 1 => 'enabled', 2 => 'manual'];

    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'get_backup_status';
    }

    /**
     * Tool definition.
     *
     * @return tool_definition
     */
    public static function definition(): tool_definition {
        return new tool_definition(
            self::name(),
            'Get backup status',
            'Returns, for the site administrator, whether automated course backups are switched on, how many courses '
                . 'are in each state of their last automated backup, and the courses with that state and its times, '
                . 'those with errors, warnings or unfinished backups first. No backup file, name or folder is returned.',
            self::paging_properties(),
            [],
            [
                'type' => 'object',
                'properties' => [
                    'automated_backups' => ['type' => 'string', 'enum' => array_values(self::MODES)],
                    'states' => ['type' => 'object', 'properties' => array_fill_keys(
                        array_values(self::STATES),
                        ['type' => 'integer']
                    )],
                    'total' => ['type' => 'integer'],
                    'courses' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'course_id' => ['type' => 'integer'],
                                'name' => ['type' => 'string'],
                                'state' => ['type' => 'string'],
                                'last_start' => ['type' => ['string', 'null'], 'format' => 'date-time'],
                                'last_end' => ['type' => ['string', 'null'], 'format' => 'date-time'],
                                'next_start' => ['type' => ['string', 'null'], 'format' => 'date-time'],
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
        return new tool_requirement(profile::ADMIN, 'site.read', ['moodle/backup:backupcourse']);
    }

    /**
     * The tool looks at the site.
     *
     * @param array $args Validated arguments.
     * @return \context
     */
    public function resolve_context(array $args): \context {
        return \context_system::instance();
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
        $limit = self::limit($args);
        $offset = self::position($args);
        $states = array_fill_keys(array_values(self::STATES), 0);
        [$scope, $params] = self::scope_sql();
        $counts = $DB->get_records_sql(
            "SELECT bc.laststatus, COUNT(1) AS total
               FROM {backup_courses} bc
               JOIN {course} c ON c.id = bc.courseid
               JOIN {course_categories} cc ON cc.id = c.category
              WHERE {$scope}
           GROUP BY bc.laststatus",
            $params
        );
        $total = 0;
        foreach ($counts as $count) {
            $state = self::STATES[(int) $count->laststatus] ?? null;
            if ($state !== null) {
                $states[$state] += (int) $count->total;
                $total += (int) $count->total;
            }
        }
        // Failed, unfinished and warning first, then the rest; inside each, the oldest start first.
        $records = $DB->get_records_sql(
            "SELECT bc.courseid, bc.laststatus, bc.laststarttime, bc.lastendtime, bc.nextstarttime, c.fullname
               FROM {backup_courses} bc
               JOIN {course} c ON c.id = bc.courseid
               JOIN {course_categories} cc ON cc.id = c.category
              WHERE bc.laststatus IN ('0', '1', '2', '3', '4', '5', '6') AND {$scope}
           ORDER BY CASE WHEN bc.laststatus IN ('0', '2', '4') THEN 0 ELSE 1 END, bc.laststarttime, bc.courseid",
            $params,
            $offset,
            $limit + 1
        );
        $courses = [];
        foreach (array_slice(array_values($records), 0, $limit) as $record) {
            $context = \context_course::instance((int) $record->courseid, IGNORE_MISSING) ?: \context_system::instance();
            $courses[] = [
                'course_id' => (int) $record->courseid,
                'name' => self::label(format_string($record->fullname, true, ['context' => $context])),
                'state' => self::STATES[(int) $record->laststatus],
                'last_start' => self::iso((int) $record->laststarttime),
                'last_end' => self::iso((int) $record->lastendtime),
                'next_start' => self::iso((int) $record->nextstarttime),
            ];
        }
        $next = count($records) > $limit ? self::cursor($offset + $limit) : null;
        $mode = (int) get_config('backup', 'backup_auto_active');
        return new tool_result([
            'automated_backups' => self::MODES[$mode] ?? 'disabled',
            'states' => $states,
            'total' => $total,
            'courses' => $courses,
            'url' => (new \moodle_url('/report/backups/index.php'))->out(false),
        ], count($courses), $next);
    }

    /**
     * Fixed SQL condition, with bound parameters, that keeps only the courses inside the scope the site allows the
     * connector (the same rules as context_filter::is_course_allowed): excluded courses, hidden courses unless the
     * site includes them, and allowed and excluded categories with their subcategories.
     *
     * @return array [SQL on aliases c (course) and cc (course_categories), parameters]
     */
    public static function scope_sql(): array {
        global $DB;
        $where = ['c.id <> :siteid'];
        $params = ['siteid' => SITEID];
        $excludedcourses = config::ids('excludedcourses');
        if ($excludedcourses) {
            [$insql, $inparams] = $DB->get_in_or_equal($excludedcourses, SQL_PARAMS_NAMED, 'pccxc', false);
            $where[] = "c.id {$insql}";
            $params += $inparams;
        }
        if (!config::bool('includehiddencourses')) {
            $where[] = 'c.visible = 1';
        }
        $path = $DB->sql_concat('cc.path', "'/'");
        foreach (['allowedcategories' => 'pccac', 'excludedcategories' => 'pccec'] as $setting => $prefix) {
            $likes = [];
            foreach (config::ids($setting) as $index => $categoryid) {
                $likes[] = $DB->sql_like($path, ":{$prefix}{$index}");
                $params["{$prefix}{$index}"] = '%/' . (int) $categoryid . '/%';
            }
            if ($likes) {
                $any = '(' . implode(' OR ', $likes) . ')';
                $where[] = $setting === 'allowedcategories' ? $any : "NOT {$any}";
            }
        }
        return [implode(' AND ', $where), $params];
    }

    /**
     * Output fields.
     *
     * @param string $profile Profile of the token.
     * @return array
     */
    public static function output_fields(string $profile): array {
        if ($profile !== profile::ADMIN) {
            return [];
        }
        return ['automated_backups', 'total', 'url', 'states' => array_values(self::STATES),
            'courses' => ['*' => ['course_id', 'name', 'state', 'last_start', 'last_end', 'next_start']]];
    }
}
