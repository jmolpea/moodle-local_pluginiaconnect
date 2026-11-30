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

namespace local_pluginiaconnect\local\tool\write;

use core_reportbuilder\local\helpers\report as report_helper;
use core_reportbuilder\manager;
use core_reportbuilder\permission;
use local_pluginiaconnect\local\policy\profile;
use local_pluginiaconnect\local\tool\call_context;
use local_pluginiaconnect\local\tool\custom_report_helper;
use local_pluginiaconnect\local\tool\people;
use local_pluginiaconnect\local\tool\tool_definition;
use local_pluginiaconnect\local\tool\tool_exception;
use local_pluginiaconnect\local\tool\tool_requirement;
use local_pluginiaconnect\local\tool\tool_result;
use local_pluginiaconnect\local\tool\write_tool;

/**
 * Amendment 3, C.1.4: creates a new custom report, never touching an existing one (decision 1 of Julio).
 *
 * The source must be both in the closed list of the connector (C.1.1) and among the sources the site offers
 * (manager::get_report_datasources()); the columns must be columns that source offers. The report is created
 * without audience, schedule, conditions or filters, so only its creator and whoever may see every report can open
 * it; nothing is downloaded. Two-step confirmation.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class create_custom_report extends write_tool {
    /** @var int Most columns of a report created through the connector. */
    private const MAX_COLUMNS = 20;

    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'create_custom_report';
    }

    /**
     * Tool definition.
     *
     * @return tool_definition
     */
    public static function definition(): tool_definition {
        return new tool_definition(
            self::name(),
            'Create custom report',
            'Creates a new custom report of the site on one of the sources that describe_report_sources lists, with '
                . 'the columns given, and returns its identifier and the page where it is edited. The report has no '
                . 'audience, schedule, conditions or filters; those are added on the site, and existing reports are '
                . 'never changed.' . self::two_step_text(true),
            [
                'name' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255, 'description' => 'Name of the report.'],
                'source' => [
                    'type' => 'string', 'enum' => array_keys(custom_report_helper::KEYS),
                    'description' => "Source of the report, as returned by 'describe_report_sources'.",
                ],
                'columns' => [
                    'type' => 'array', 'minItems' => 1, 'maxItems' => self::MAX_COLUMNS,
                    'items' => ['type' => 'string', 'maxLength' => 100],
                    'description' => "Column identifiers of that source, as returned by 'describe_report_sources', in order.",
                ],
            ] + self::control_properties(),
            ['name', 'source', 'columns'],
            self::result_schema([
                'report_id' => ['type' => 'integer'],
                'name' => ['type' => 'string'],
                'source' => ['type' => 'string'],
                'column_count' => ['type' => 'integer'],
                'url' => ['type' => 'string', 'format' => 'uri'],
            ]),
            false,
            true,
            false
        );
    }

    /**
     * Requirements.
     *
     * @return tool_requirement
     */
    public static function requirement(): tool_requirement {
        return new tool_requirement(
            profile::MANAGER,
            'reports.write',
            // Core accepts moodle/reportbuilder:edit or editall (permission::can_create_report()), checked in plan().
            [],
            true,
            tool_requirement::APPROVAL_CONFIRM
        );
    }

    /**
     * Custom reports belong to the site.
     *
     * @param array $args Validated arguments.
     * @return \context
     */
    public function resolve_context(array $args): \context {
        return \context_system::instance();
    }

    /**
     * Checks everything that can be checked before the report exists.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call context.
     * @return array [name, source class, column identifiers]
     */
    private static function plan(array $args, call_context $call): array {
        custom_report_helper::require_reports_list();
        $system = \context_system::instance();
        if (!permission::can_create_report(null, $system)) {
            if (manager::report_limit_reached()) {
                throw new tool_exception('limit_exceeded', 'This site has reached its limit of custom reports.');
            }
            throw new tool_exception('permission_denied', 'You cannot create custom reports on this site.');
        }
        $key = (string) $args['source'];
        if (!isset(custom_report_helper::KEYS[$key])) {
            throw new tool_exception('validation_error', "'source' is not a source this connector reads.");
        }
        $source = custom_report_helper::KEYS[$key];
        // The source must also be one the site offers now (an available, enabled datasource).
        $offered = [];
        foreach (manager::get_report_datasources() as $classes) {
            foreach (array_keys($classes) as $class) {
                $offered[ltrim((string) $class, '\\')] = true;
            }
        }
        if (!isset($offered[$source]) || !custom_report_helper::is_allowed($source)) {
            throw new tool_exception('conflict', 'This source is not available on this site.');
        }
        custom_report_helper::require_source_in_scope($source);
        // Plain text, with hidden content removed: the name is shown on the site and returned to assistants.
        $name = custom_report_helper::text((string) $args['name'], 255);
        if (trim($name) === '') {
            throw new tool_exception('validation_error', "'name' must not be empty.");
        }
        $available = custom_report_helper::source_instance($key)->get_columns();
        $columns = [];
        $emails = people::may_see_emails($call);
        foreach ((array) $args['columns'] as $column) {
            $column = (string) $column;
            if (!array_key_exists($column, $available)) {
                throw new tool_exception('validation_error', "Column '" . self::caller_text($column, 100)
                    . "' is not offered by this source. Use the identifiers of 'describe_report_sources'.");
            }
            if (in_array($column, $columns, true)) {
                throw new tool_exception('validation_error', 'Each column may appear only once.');
            }
            // E-mail and custom profile field columns follow the settings of the connector (people.php).
            $withheld = custom_report_helper::column_withheld($column, $emails);
            if ($withheld !== null) {
                throw new tool_exception('permission_denied', "Column '" . self::caller_text($column, 100) . "': " . $withheld);
            }
            $columns[] = $column;
        }
        // Cohort columns of the users source, when the site limits the categories.
        custom_report_helper::require_source_in_scope($source, $columns);
        return [trim($name), $source, $columns];
    }

    /**
     * Description of the change.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call context.
     * @return string|null
     */
    public function preview(array $args, call_context $call): ?string {
        [$name, $source, $columns] = self::plan($args, $call);
        return "Create the custom report '{$name}' on the source '" . custom_report_helper::source_name($source)
            . "' with " . count($columns) . ' column(s): ' . implode(', ', $columns)
            . '. It has no audience, schedule, conditions or filters. No existing report changes.';
    }

    /**
     * Creates the report.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call context.
     * @return tool_result
     */
    public function execute(array $args, call_context $call): tool_result {
        global $DB;
        [$name, $source, $columns] = self::plan($args, $call);
        permission::require_can_create_report(null, \context_system::instance());
        $transaction = $DB->start_delegated_transaction();
        $report = report_helper::create_report((object) [
            'name' => $name,
            'source' => $source,
            'uniquerows' => 0,
            'contextid' => \context_system::instance()->id,
        ], false);
        $reportid = (int) $report->get('id');
        foreach ($columns as $column) {
            report_helper::add_report_column($reportid, $column);
        }
        $transaction->allow_commit();
        return new tool_result([
            'report_id' => $reportid,
            'name' => custom_report_helper::text($name, 255),
            'source' => (string) $args['source'],
            'column_count' => count($columns),
            'url' => (new \moodle_url('/reportbuilder/edit.php', ['id' => $reportid]))->out(false),
        ], 1, null, 'reportbuilder_report', $reportid);
    }

    /**
     * Output fields.
     *
     * @param string $profile Profile.
     * @return array
     */
    public static function output_fields(string $profile): array {
        if (!profile::at_least($profile, profile::MANAGER)) {
            return [];
        }
        return ['report_id', 'name', 'source', 'column_count', 'url'];
    }
}
