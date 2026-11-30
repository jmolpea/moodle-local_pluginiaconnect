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

use core_reportbuilder\event\report_viewed;
use core_reportbuilder\manager;
use core_reportbuilder\table\custom_report_table;
use local_pluginiaconnect\local\policy\profile;
use local_pluginiaconnect\local\tool\base_tool;
use local_pluginiaconnect\local\tool\call_context;
use local_pluginiaconnect\local\tool\custom_report_helper;
use local_pluginiaconnect\local\tool\people;
use local_pluginiaconnect\local\tool\tool_definition;
use local_pluginiaconnect\local\tool\tool_exception;
use local_pluginiaconnect\local\tool\tool_requirement;
use local_pluginiaconnect\local\tool\tool_result;

/**
 * Amendment 3, C.1.2: one page of rows of a custom report, as plain text.
 *
 * The report runs with its saved conditions only (decision 3 of the product owner): the table is built the way
 * the editor of the report builds it, which applies the conditions and the default sorting and leaves out the
 * filters and the sorting each person saves for themselves. Nothing is written to the preferences of the caller.
 * The Report Builder does not limit rows to the courses of the viewer, so every row counts against the hourly
 * exposure budget (T49). No download, no filters, no schedules, no audiences. E-mail and custom profile field columns
 * follow the settings showemails and profilefields, as in every tool that returns people.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class get_custom_report_rows extends base_tool {
    /** @var int Longest text of a cell. */
    public const CELL_CHARS = 1000;

    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'get_custom_report_rows';
    }

    /**
     * Tool definition.
     *
     * @return tool_definition
     */
    public static function definition(): tool_definition {
        return new tool_definition(
            self::name(),
            'Get custom report rows',
            'Returns one page of rows of a custom report of the site that the signed-in manager may see, as plain text, '
                . 'with the column headings and the total number of rows. The report runs with the conditions saved in it; '
                . 'it takes no filters. Other rows need another report saved in the site. Every row counts against the '
                . 'hourly limit of records about other people. Columns with e-mail addresses or custom profile fields that '
                . 'the connector does not share on this site are left out and named in withheld_columns; the id comes '
                . 'from list_custom_reports.',
            [
                'report_id' => [
                    'type' => 'integer', 'minimum' => 1, 'description' => 'Id of the report, from list_custom_reports.',
                ],
            ] + self::paging_properties(),
            ['report_id'],
            [
                'type' => 'object',
                'properties' => [
                    'report_id' => ['type' => 'integer'],
                    'name' => ['type' => 'string'],
                    'source' => ['type' => 'string'],
                    'columns' => ['type' => 'array', 'items' => ['type' => 'string']],
                    'withheld_columns' => ['type' => 'array', 'items' => ['type' => 'string']],
                    'rows' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'cells_user_content' => ['type' => 'array', 'items' => ['type' => 'string']],
                            ],
                        ],
                    ],
                    'total_rows' => ['type' => 'integer'],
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
        return new tool_requirement(profile::MANAGER, 'reports.read', ['moodle/reportbuilder:view']);
    }

    /**
     * The tool reads records about other people.
     *
     * @return bool
     */
    public static function returns_third_party_data(): bool {
        return true;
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
        global $PAGE;
        $report = custom_report_helper::visible_report((int) $args['report_id']);
        $reportid = (int) $report->get('id');
        custom_report_helper::require_source_in_scope(
            (string) $report->get('source'),
            custom_report_helper::report_identifiers([$reportid])[$reportid]
        );
        $limit = self::limit($args);
        $offset = self::position($args);
        if ($offset % $limit !== 0) {
            throw new tool_exception('validation_error', "Use the same 'limit' as in the call that returned the cursor.");
        }
        $emails = people::may_see_emails($call);

        // The cells are rendered with the page and the renderer of core: give them a page of their own.
        $savedpage = $PAGE;
        $table = null;
        try {
            $PAGE = new \moodle_page();
            $PAGE->set_context($report->get_context());
            $PAGE->set_url(new \moodle_url('/reportbuilder/view.php', ['id' => $reportid]));
            // The editing table applies the saved conditions and never the personal filters or sorting.
            $table = custom_report_table::create($reportid);
            $table->setup();
            $table->set_page_number(intdiv($offset, $limit) + 1);
            $table->query_db($limit, false);
            // E-mail addresses and custom profile fields follow the settings of the connector (people.php):
            // those columns are left out and named in withheld_columns.
            $headers = [];
            foreach ((array) $table->columns as $alias => $index) {
                $headers[$alias] = $table->headers[$index] ?? '';
            }
            $kept = [];
            $withheld = [];
            foreach (manager::get_report_from_persistent($report)->get_active_columns_by_alias() as $alias => $column) {
                if (custom_report_helper::column_withheld($column->get_unique_identifier(), $emails) === null) {
                    $kept[$alias] = true;
                } else {
                    $withheld[] = custom_report_helper::text((string) ($headers[$alias] ?? ''), 500);
                }
            }
            $columns = array_map(
                static fn($heading) => custom_report_helper::text((string) $heading, 500),
                array_values(array_intersect_key($headers, $kept))
            );
            $rows = [];
            foreach ($table->rawdata as $record) {
                $cells = [];
                foreach (array_values(array_intersect_key($table->format_row($record), $kept)) as $cell) {
                    $cells[] = custom_report_helper::text(is_scalar($cell) ? (string) $cell : '', self::CELL_CHARS);
                }
                $rows[] = ['cells_user_content' => $cells];
            }
            $total = (int) $table->totalrows;
        } finally {
            if ($table) {
                $table->close_recordset();
            }
            $PAGE = $savedpage;
        }

        report_viewed::create_from_object($report)->trigger();

        $next = $offset + count($rows) < $total && count($rows) === $limit ? self::cursor($offset + $limit) : null;
        $result = new tool_result([
            'report_id' => $reportid,
            'name' => custom_report_helper::text($report->get_formatted_name(), 500),
            'source' => custom_report_helper::source_name((string) $report->get('source')),
            'columns' => $columns,
            'withheld_columns' => $withheld,
            'rows' => $rows,
            'total_rows' => $total,
            'url' => (new \moodle_url('/reportbuilder/view.php', ['id' => $reportid]))->out(false),
        ], count($rows), $next, 'reportbuilder_report', $reportid);
        $result->thirdparty = count($rows);
        return $result;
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
        return ['report_id', 'name', 'source', 'columns', 'withheld_columns', 'total_rows', 'url',
            'rows' => ['*' => ['cells_user_content']]];
    }
}
