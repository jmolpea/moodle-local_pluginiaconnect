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

use core_reportbuilder\local\helpers\audience;
use local_pluginiaconnect\local\policy\profile;
use local_pluginiaconnect\local\tool\base_tool;
use local_pluginiaconnect\local\tool\call_context;
use local_pluginiaconnect\local\tool\custom_report_helper;
use local_pluginiaconnect\local\tool\tool_definition;
use local_pluginiaconnect\local\tool\tool_requirement;
use local_pluginiaconnect\local\tool\tool_result;

/**
 * Amendment 3, C.1.1: custom reports the caller may see, metadata only.
 *
 * Same access rule as the list of reports of the site (the audience of each report, or the right to see or
 * edit them all), and only reports built on the closed list of sources. Manager profile at least (decision 2
 * of the product owner), although the scope starts at teacher.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class list_custom_reports extends base_tool {
    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'list_custom_reports';
    }

    /**
     * Tool definition.
     *
     * @return tool_definition
     */
    public static function definition(): tool_definition {
        return new tool_definition(
            self::name(),
            'List custom reports',
            'Lists the custom reports of the site that the signed-in manager may see, with their id, name, source and '
                . 'date of the last change. Only reports built on users, course participants, courses, course categories, '
                . 'cohorts, groups, badges, badge recipients or competencies are listed. Use the id with '
                . 'get_custom_report_rows to read a report; a report it cannot read in the scope this site gives the '
                . 'connector has available false and the reason. Nothing about the rows of a report is returned here.',
            self::paging_properties(),
            [],
            [
                'type' => 'object',
                'properties' => [
                    'reports' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'report_id' => ['type' => 'integer'],
                                'name' => ['type' => 'string'],
                                'source' => ['type' => 'string'],
                                'time_modified' => ['type' => ['string', 'null'], 'format' => 'date-time'],
                                'url' => ['type' => 'string', 'format' => 'uri'],
                                'available' => ['type' => 'boolean'],
                                'unavailable_reason' => ['type' => ['string', 'null']],
                            ],
                        ],
                    ],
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
        return new tool_requirement(profile::MANAGER, 'reports.read', ['moodle/reportbuilder:view']);
    }

    /**
     * Custom reports live at site level.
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
        custom_report_helper::require_reports_list();
        $limit = self::limit($args);
        $offset = self::position($args);
        [$access, $params] = audience::user_reports_list_access_sql('r');
        [$insql, $inparams] = $DB->get_in_or_equal(custom_report_helper::stored_values(), SQL_PARAMS_NAMED, 'pccsrc');
        $records = $DB->get_records_sql(
            "SELECT r.id, r.name, r.source, r.timemodified
               FROM {reportbuilder_report} r
              WHERE r.type = 0 AND r.source {$insql} AND {$access}
           ORDER BY r.name, r.id",
            $params + $inparams,
            $offset,
            $limit + 1
        );
        $system = \context_system::instance();
        $page = array_slice(array_values($records), 0, $limit);
        // The same rule as get_custom_report_rows: reports it would refuse in the scope of the site are marked.
        $identifiers = custom_report_helper::report_identifiers(array_column($page, 'id'));
        $reports = [];
        foreach ($page as $record) {
            $reason = custom_report_helper::scope_conflict((string) $record->source, $identifiers[(int) $record->id] ?? []);
            $reports[] = [
                'report_id' => (int) $record->id,
                'name' => custom_report_helper::text(format_string($record->name, true, ['context' => $system]), 500),
                'source' => custom_report_helper::source_name((string) $record->source),
                'time_modified' => self::iso((int) $record->timemodified),
                'url' => (new \moodle_url('/reportbuilder/view.php', ['id' => $record->id]))->out(false),
                'available' => $reason === null,
                'unavailable_reason' => $reason,
            ];
        }
        $next = count($records) > $limit ? self::cursor($offset + $limit) : null;
        return new tool_result(['reports' => $reports], count($reports), $next);
    }

    /**
     * Output fields.
     *
     * @param string $profile Profile of the token.
     * @return array
     */
    public static function output_fields(string $profile): array {
        if (!in_array($profile, [profile::MANAGER, profile::ADMIN], true)) {
            return [];
        }
        return ['reports' => ['*' => ['report_id', 'name', 'source', 'time_modified', 'url', 'available',
            'unavailable_reason']]];
    }
}
