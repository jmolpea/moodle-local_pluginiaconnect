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
use local_pluginiaconnect\local\tool\tool_definition;
use local_pluginiaconnect\local\tool\tool_requirement;
use local_pluginiaconnect\local\tool\tool_result;

/**
 * Amendment 3, C.4: state of the cron and of the task queues.
 *
 * Extended connection (D31). Needs moodle/site:config in the system context. Aggregated counts only: last cron start
 * and interval (as \core\cron records them), ad hoc tasks queued, due, failing and running, scheduled tasks enabled,
 * overdue, failing and running. Never a task's custom data, its owner nor its log.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class get_cron_status extends base_tool {
    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'get_cron_status';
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
            'Get cron status',
            'Returns the state of the cron of the site for an administrator: when it last started, the interval '
                . 'between the last two runs, and counts of ad hoc and scheduled tasks that are queued, due, overdue, '
                . 'failing or running. Counts only.',
            [],
            [],
            [
                'type' => 'object',
                'properties' => [
                    'last_start' => ['type' => ['string', 'null'], 'format' => 'date-time'],
                    'last_interval_seconds' => ['type' => ['integer', 'null']],
                    'adhoc' => [
                        'type' => 'object',
                        'properties' => [
                            'queued' => ['type' => 'integer'],
                            'due' => ['type' => 'integer'],
                            'failing' => ['type' => 'integer'],
                            'running' => ['type' => 'integer'],
                        ],
                    ],
                    'scheduled' => [
                        'type' => 'object',
                        'properties' => [
                            'enabled' => ['type' => 'integer'],
                            'overdue' => ['type' => 'integer'],
                            'failing' => ['type' => 'integer'],
                            'running' => ['type' => 'integer'],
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
        return new tool_requirement(profile::ADMIN, 'site.read', ['moodle/site:config']);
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
        $now = time();
        $laststart = (int) get_config('tool_task', 'lastcronstart');
        $interval = (int) get_config('tool_task', 'lastcroninterval');
        return new tool_result([
            'last_start' => self::iso($laststart ?: null),
            'last_interval_seconds' => $interval ?: null,
            'adhoc' => [
                'queued' => $DB->count_records('task_adhoc'),
                'due' => $DB->count_records_select('task_adhoc', 'nextruntime <= :now', ['now' => $now]),
                'failing' => $DB->count_records_select('task_adhoc', 'faildelay > 0'),
                'running' => $DB->count_records_select('task_adhoc', 'timestarted IS NOT NULL AND timestarted > 0'),
            ],
            'scheduled' => [
                'enabled' => $DB->count_records('task_scheduled', ['disabled' => 0]),
                'overdue' => $DB->count_records_select(
                    'task_scheduled',
                    'disabled = 0 AND nextruntime < :now',
                    ['now' => $now - HOURSECS]
                ),
                'failing' => $DB->count_records_select('task_scheduled', 'disabled = 0 AND faildelay > 0'),
                'running' => $DB->count_records_select('task_scheduled', 'timestarted IS NOT NULL AND timestarted > 0'),
            ],
            'url' => (new \moodle_url('/admin/tool/task/scheduledtasks.php'))->out(false),
        ], 1);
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
        return ['last_start', 'last_interval_seconds', 'url', 'adhoc' => ['queued', 'due', 'failing', 'running'],
            'scheduled' => ['enabled', 'overdue', 'failing', 'running']];
    }
}
