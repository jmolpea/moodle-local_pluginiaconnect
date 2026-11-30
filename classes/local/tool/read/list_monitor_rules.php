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
 * Amendment 3, C.4: rules of the event monitor of the site.
 *
 * Extended connection (D31). Needs tool/monitor:managerules in the system context. Read only: name, event, plugin,
 * course (site rules have none), how many events in how long trigger it, and its number of subscriptions. Never the
 * message template nor who subscribed. Paginated.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class list_monitor_rules extends base_tool {
    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'list_monitor_rules';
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
            'List event monitoring rules',
            'Lists the rules of the event monitor: name, event and plugin it watches, course (none for site rules), '
                . 'how many events within how many seconds trigger it, and how many subscriptions it has. Read only.',
            self::paging_properties(),
            [],
            [
                'type' => 'object',
                'properties' => [
                    'monitoring_enabled' => ['type' => 'boolean'],
                    'rules' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'rule_id' => ['type' => 'integer'],
                                'name' => ['type' => 'string'],
                                'event' => ['type' => 'string'],
                                'plugin' => ['type' => 'string'],
                                'course_id' => ['type' => ['integer', 'null']],
                                'frequency' => ['type' => 'integer'],
                                'time_window_seconds' => ['type' => 'integer'],
                                'subscriptions' => ['type' => 'integer'],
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
        return new tool_requirement(profile::ADMIN, 'site.read', ['tool/monitor:managerules']);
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
        global $DB;
        // Rules of a course only when the connector may show that course (review 1126-04); site rules always.
        $fields = 'id, name, plugin, eventname, courseid, frequency, timewindow';
        $all = array_filter(
            $DB->get_records('tool_monitor_rules', null, 'name, id', $fields),
            fn($row) => (int) $row->courseid === 0 || context_filter::is_course_allowed((int) $row->courseid)
        );
        $total = count($all);
        [$rows, $next] = self::page($all, $args);
        $context = \context_system::instance();
        $rules = [];
        foreach ($rows as $row) {
            // Only subscriptions of the site or of courses the connector may show (second review 1126-04).
            $subscriptions = 0;
            $courses = $DB->get_records_menu(
                'tool_monitor_subscriptions',
                ['ruleid' => $row->id],
                '',
                'id, courseid'
            );
            foreach ($courses as $courseid) {
                if ((int) $courseid === 0 || context_filter::is_course_allowed((int) $courseid)) {
                    $subscriptions++;
                }
            }
            $rules[] = [
                'rule_id' => (int) $row->id,
                'name' => self::label(format_string($row->name, true, ['context' => $context])),
                'event' => self::label($row->eventname),
                'plugin' => self::label($row->plugin),
                'course_id' => (int) $row->courseid ?: null,
                'frequency' => (int) $row->frequency,
                'time_window_seconds' => (int) $row->timewindow,
                'subscriptions' => $subscriptions,
            ];
        }
        return new tool_result([
            'monitoring_enabled' => (bool) get_config('tool_monitor', 'enablemonitor'),
            'rules' => $rules,
            'total' => $total,
            'url' => (new \moodle_url('/admin/tool/monitor/managerules.php', ['courseid' => 0]))->out(false),
        ], count($rules), $next);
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
        return ['monitoring_enabled', 'total', 'url', 'rules' => ['*' => ['rule_id', 'name', 'event', 'plugin',
            'course_id', 'frequency', 'time_window_seconds', 'subscriptions']]];
    }
}
