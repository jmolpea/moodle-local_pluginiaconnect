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
use local_pluginiaconnect\local\tool\custom_report_helper;
use local_pluginiaconnect\local\tool\people;
use local_pluginiaconnect\local\tool\tool_definition;
use local_pluginiaconnect\local\tool\tool_exception;
use local_pluginiaconnect\local\tool\tool_requirement;
use local_pluginiaconnect\local\tool\tool_result;

/**
 * Amendment 3, C.1.3: what each allowed Report Builder source offers (columns, conditions and filters).
 *
 * Only the closed list of sources (C.1.1). Nothing is read from the data of the site: the source is built on a
 * report that is never saved. For people who may build reports (moodle/reportbuilder:edit or editall).
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class describe_report_sources extends base_tool {
    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'describe_report_sources';
    }

    /**
     * Tool definition.
     *
     * @return tool_definition
     */
    public static function definition(): tool_definition {
        $item = [
            'type' => 'array',
            'items' => [
                'type' => 'object',
                'properties' => ['id' => ['type' => 'string'], 'title' => ['type' => 'string'],
                    'group' => ['type' => 'string']],
            ],
        ];
        return new tool_definition(
            self::name(),
            'Describe report sources',
            'Lists the sources a manager may build custom reports on (users, course participants, courses, course '
                . 'categories, cohorts, groups, badges, badge recipients and competencies). Without a source, returns each '
                . 'source with its name and how many columns, conditions and filters it offers. With a source, returns '
                . 'the identifier and title of each column, condition and filter of that source, and apart the columns '
                . 'this connector does not return on this site (e-mail addresses or custom profile fields it does not '
                . 'share, cohorts when the site limits the categories). No data of the site is returned.',
            [
                'source' => [
                    'type' => 'string', 'enum' => array_keys(custom_report_helper::KEYS),
                    'description' => 'Source to describe. Leave it out to list the sources.',
                ],
            ],
            [],
            [
                'type' => 'object',
                'properties' => [
                    'sources' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'source' => ['type' => 'string'],
                                'name' => ['type' => 'string'],
                                'column_count' => ['type' => 'integer'],
                                'condition_count' => ['type' => 'integer'],
                                'filter_count' => ['type' => 'integer'],
                                'columns' => $item,
                                'unavailable_columns' => $item,
                                'conditions' => $item,
                                'filters' => $item,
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
        custom_report_helper::require_reports_list();
        if (!has_any_capability(['moodle/reportbuilder:edit', 'moodle/reportbuilder:editall'], \context_system::instance())) {
            throw new tool_exception('permission_denied', 'You may not build custom reports on this site.');
        }
        $keys = isset($args['source']) ? [(string) $args['source']] : array_keys(custom_report_helper::KEYS);
        $sources = [];
        $emails = people::may_see_emails($call);
        foreach ($keys as $key) {
            if (!isset(custom_report_helper::KEYS[$key]) || !class_exists('\\' . custom_report_helper::KEYS[$key])) {
                throw new tool_exception('not_found', 'That source is not available on this site.');
            }
            $instance = custom_report_helper::source_instance($key);
            // Columns the connector would not return (people.php settings, cohorts in a limited scope) go apart.
            $columns = [];
            $unavailable = [];
            foreach (self::items($instance, $instance->get_columns()) as $column) {
                $withheld = custom_report_helper::column_withheld($column['id'], $emails) !== null
                    || ($key === 'users' && custom_report_helper::scope_conflict(
                        custom_report_helper::KEYS[$key],
                        [$column['id']]
                    ) !== null);
                if ($withheld) {
                    $unavailable[] = $column;
                } else {
                    $columns[] = $column;
                }
            }
            $conditions = self::items($instance, $instance->get_conditions());
            $filters = self::items($instance, $instance->get_filters());
            $entry = [
                'source' => $key,
                'name' => custom_report_helper::source_name(custom_report_helper::KEYS[$key]),
                'column_count' => count($columns),
                'condition_count' => count($conditions),
                'filter_count' => count($filters),
            ];
            if (isset($args['source'])) {
                $entry += ['columns' => $columns, 'unavailable_columns' => $unavailable, 'conditions' => $conditions,
                    'filters' => $filters];
            }
            $sources[] = $entry;
        }
        return new tool_result(['sources' => $sources], count($sources));
    }

    /**
     * Identifier, title and group of each column, condition or filter that is not deprecated.
     *
     * @param \core_reportbuilder\datasource $instance Source.
     * @param array $elements Columns or filters of the source.
     * @return array
     */
    private static function items(\core_reportbuilder\datasource $instance, array $elements): array {
        $items = [];
        foreach ($elements as $element) {
            if ($element->get_is_deprecated()) {
                continue;
            }
            $title = $element instanceof \core_reportbuilder\local\report\column ? $element->get_title()
                : $element->get_header();
            $items[] = [
                'id' => (string) $element->get_unique_identifier(),
                'title' => custom_report_helper::text((string) $title, 200),
                'group' => custom_report_helper::text((string) $instance->get_entity_title($element->get_entity_name()), 200),
            ];
        }
        return $items;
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
        $item = ['*' => ['id', 'title', 'group']];
        return ['sources' => ['*' => ['source', 'name', 'column_count', 'condition_count', 'filter_count',
            'columns' => $item, 'unavailable_columns' => $item, 'conditions' => $item, 'filters' => $item]]];
    }
}
