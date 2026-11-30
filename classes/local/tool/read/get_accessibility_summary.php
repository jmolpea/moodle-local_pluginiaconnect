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

use local_pluginiaconnect\local\policy\context_filter;
use local_pluginiaconnect\local\policy\profile;
use local_pluginiaconnect\local\tool\base_tool;
use local_pluginiaconnect\local\tool\call_context;
use local_pluginiaconnect\local\tool\tool_definition;
use local_pluginiaconnect\local\tool\tool_requirement;
use local_pluginiaconnect\local\tool\tool_result;

/**
 * Amendment 3, C.4: the results of the accessibility toolkit (tool_brickfield) already computed by the site.
 *
 * Extended connection (D31), scope reports.read. Needs tool/brickfield:viewsystemtools in the system context. Reads
 * only the summary table the toolkit fills in its own scheduled task, with a fixed query: per course, activities
 * checked, passed and failed and the number of errors found. It never requests nor runs an analysis, and never
 * returns the content that failed. Says whether the toolkit is switched on.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class get_accessibility_summary extends base_tool {
    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'get_accessibility_summary';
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
            'Get accessibility summary',
            'Returns the results of the accessibility toolkit that the site has already computed: per course, the '
                . 'activities checked, passed and failed and the number of errors. It never starts an analysis.',
            self::paging_properties(),
            [],
            [
                'type' => 'object',
                'properties' => [
                    'enabled' => ['type' => 'boolean'],
                    'courses' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'course_id' => ['type' => 'integer'],
                                'course' => ['type' => 'string'],
                                'activities' => ['type' => 'integer'],
                                'activities_passed' => ['type' => 'integer'],
                                'activities_failed' => ['type' => 'integer'],
                                'errors' => ['type' => 'integer'],
                            ],
                        ],
                    ],
                    'total' => ['type' => 'integer'],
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
        return new tool_requirement(profile::ADMIN, 'reports.read', ['tool/brickfield:viewsystemtools']);
    }

    /**
     * The tool exists only where the toolkit is installed (D27).
     *
     * @return bool
     */
    public static function available(): bool {
        return \core_component::get_component_directory('tool_brickfield') !== null;
    }

    /**
     * The site.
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
        global $CFG, $DB;
        // The seven check groups of the toolkit are fixed columns of its table, not input.
        $errors = implode(' + ', array_map(fn(int $n) => "COALESCE(s.errorschecktype{$n}, 0)", range(1, 7)));
        // Only courses inside the scope of the connector on this site (context_filter), as list_monitor_rules.
        $all = array_filter($DB->get_records_sql(
            "SELECT s.id, s.courseid, c.fullname, s.activities, s.activitiespassed, s.activitiesfailed, {$errors} AS errors
               FROM {tool_brickfield_summary} s
               JOIN {course} c ON c.id = s.courseid
              WHERE s.courseid <> :site
           ORDER BY c.fullname, s.courseid",
            ['site' => SITEID]
        ), fn($row) => context_filter::is_course_allowed((int) $row->courseid));
        $total = count($all);
        [$rows, $next] = self::page(array_values($all), $args);
        $courses = [];
        foreach ($rows as $row) {
            $courses[] = [
                'course_id' => (int) $row->courseid,
                'course' => self::label(format_string(
                    $row->fullname,
                    true,
                    ['context' => \context_course::instance((int) $row->courseid)]
                )),
                'activities' => (int) $row->activities,
                'activities_passed' => (int) $row->activitiespassed,
                'activities_failed' => (int) $row->activitiesfailed,
                'errors' => (int) $row->errors,
            ];
        }
        return new tool_result([
            'enabled' => !empty($CFG->enableaccessibilitytools),
            'courses' => $courses,
            'total' => $total,
        ], count($courses), $next);
    }

    /**
     * Output fields.
     *
     * @param string $profile Profile of the token.
     * @return array
     */
    public static function output_fields(string $profile): array {
        if (!profile::at_least($profile, profile::ADMIN)) {
            return [];
        }
        return ['enabled', 'total', 'courses' => ['*' => ['course_id', 'course', 'activities', 'activities_passed',
            'activities_failed', 'errors']]];
    }
}
