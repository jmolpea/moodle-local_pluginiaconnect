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

use core_reportbuilder\system_report_factory;
use local_pluginiaconnect\local\policy\profile;
use local_pluginiaconnect\local\tool\base_tool;
use local_pluginiaconnect\local\tool\call_context;
use local_pluginiaconnect\local\tool\custom_report_helper;
use local_pluginiaconnect\local\tool\people;
use local_pluginiaconnect\local\tool\system_report_rows_table;
use local_pluginiaconnect\local\tool\tool_definition;
use local_pluginiaconnect\local\tool\tool_exception;
use local_pluginiaconnect\local\tool\tool_requirement;
use local_pluginiaconnect\local\tool\tool_result;

/**
 * Amendment 3, C.1.5: one page of rows of a system report of the site, from a closed list, as plain text.
 *
 * Only the reports in REPORTS, at site level and without parameters. Never the reports of tokens, API keys or
 * OAuth secrets, nor the log of configuration changes (its values can hold keys in clear: T52). The report runs as
 * Moodle defines it, without the filters the administrator saved for themselves, and the action and selection
 * columns are left out. The first read of a report makes Moodle create its internal record (core behaviour).
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class get_system_report_rows extends base_tool {
    /** @var string[] System reports that may be read, by the name callers use. Nothing else, ever. */
    public const REPORTS = [
        'browse_users' => 'core_admin\\reportbuilder\\local\\systemreports\\users',
        'task_logs' => 'core_admin\\reportbuilder\\local\\systemreports\\task_logs',
        'cohorts' => 'core_cohort\\reportbuilder\\local\\systemreports\\cohorts',
    ];

    /** @var string[] Columns never returned: the name of the server that ran a task. */
    public const LEFT_OUT_COLUMNS = ['task_log:hostname'];

    /** @var int Longest text of a cell. */
    public const CELL_CHARS = 1000;

    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'get_system_report_rows';
    }

    /**
     * Tool definition.
     *
     * @return tool_definition
     */
    public static function definition(): tool_definition {
        return new tool_definition(
            self::name(),
            'Get system report rows',
            'Returns, for the site administrator, one page of rows of a report of the site, as plain text, with the '
                . 'column headings and the total number of rows: browse_users (the list of user accounts), task_logs '
                . '(runs of background tasks, without their output) or cohorts (site cohorts). The report runs as the '
                . 'site defines it, without filters. Every row counts against the hourly limit of records about other '
                . 'people. Columns with e-mail addresses or custom profile fields that the connector does not share on '
                . 'this site are left out and named in withheld_columns.',
            [
                'report' => ['type' => 'string', 'enum' => array_keys(self::REPORTS), 'description' => 'Report to read.'],
            ] + self::paging_properties(),
            ['report'],
            [
                'type' => 'object',
                'properties' => [
                    'report' => ['type' => 'string'],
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
        return new tool_requirement(profile::ADMIN, 'site.read');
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
     * The reports are read at site level.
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
        $key = (string) $args['report'];
        if (!isset(self::REPORTS[$key]) || !class_exists('\\' . self::REPORTS[$key])) {
            throw new tool_exception('not_found', 'That report is not available on this site.');
        }
        $limit = self::limit($args);
        $offset = self::position($args);
        if ($offset % $limit !== 0) {
            throw new tool_exception('validation_error', "Use the same 'limit' as in the call that returned the cursor.");
        }
        $context = \context_system::instance();
        $emails = people::may_see_emails($call);
        $savedpage = $PAGE;
        $table = null;
        try {
            $PAGE = new \moodle_page();
            $PAGE->set_context($context);
            $PAGE->set_url(new \moodle_url('/'));
            $report = system_report_factory::create(self::REPORTS[$key], $context);
            try {
                $report->require_can_view();
            } catch (\moodle_exception $e) {
                throw new tool_exception('permission_denied', 'You may not see this report.');
            }
            $table = system_report_rows_table::create(
                (int) $report->get_report_persistent()->get('id'),
                $report->get_parameters()
            );
            $table->guess_base_url();
            $table->setup();
            $table->set_page_number(intdiv($offset, $limit) + 1);
            $table->query_db($limit, false);
            // Only the columns the report defines: not the selection boxes nor the actions. The identity columns of
            // the users report (e-mail, custom profile fields) follow the settings of the connector, as in people.php.
            $defined = array_filter(
                $report->get_active_columns_by_alias(),
                static fn($column) => !in_array($column->get_unique_identifier(), self::LEFT_OUT_COLUMNS, true)
            );
            $allheaders = array_combine(array_keys($table->columns), $table->headers);
            $withheld = [];
            foreach ($defined as $alias => $column) {
                if (custom_report_helper::column_withheld($column->get_unique_identifier(), $emails) !== null) {
                    $withheld[] = custom_report_helper::text((string) ($allheaders[$alias] ?? ''), 500);
                    unset($defined[$alias]);
                }
            }
            $headers = array_intersect_key($allheaders, $defined);
            $columns = array_map(
                static fn($heading) => custom_report_helper::text((string) $heading, 500),
                array_values($headers)
            );
            $rows = [];
            foreach ($table->rawdata as $record) {
                $cells = [];
                foreach (array_values(array_intersect_key($table->format_row($record), $defined)) as $cell) {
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
        $next = $offset + count($rows) < $total && count($rows) === $limit ? self::cursor($offset + $limit) : null;
        $result = new tool_result(
            ['report' => $key, 'columns' => $columns, 'withheld_columns' => $withheld, 'rows' => $rows,
                'total_rows' => $total],
            count($rows),
            $next
        );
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
        if ($profile !== profile::ADMIN) {
            return [];
        }
        return ['report', 'columns', 'withheld_columns', 'total_rows', 'rows' => ['*' => ['cells_user_content']]];
    }
}
