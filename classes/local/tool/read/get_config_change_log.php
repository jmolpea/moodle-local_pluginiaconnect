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
 * Amendment 3, C.4: who changed which setting of the site, and when.
 *
 * Extended connection (D31). Needs moodle/site:config in the system context. Reads the config_log table with a
 * fixed query that never selects the old nor the new value (they can hold passwords and API keys in clear): only
 * the setting, its plugin, who and when. Newest first, optionally only the last days. Paginated; each change counts
 * for the exposure budget (it names an administrator).
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class get_config_change_log extends base_tool {
    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'get_config_change_log';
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
            'Get configuration change log',
            'Lists the changes to the settings of the site, newest first: setting, plugin, who changed it and when. '
                . 'Never the old nor the new value. Optionally only the last days.',
            [
                'days' => [
                    'type' => 'integer', 'minimum' => 1, 'maximum' => 365,
                    'description' => 'Optional: only changes of the last this many days.',
                ],
            ] + self::paging_properties(),
            [],
            [
                'type' => 'object',
                'properties' => [
                    'changes' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'setting' => ['type' => 'string'],
                                'plugin' => ['type' => ['string', 'null']],
                                'user_id' => ['type' => 'integer'],
                                'full_name' => ['type' => 'string'],
                                'time' => ['type' => ['string', 'null'], 'format' => 'date-time'],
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
        return new tool_requirement(profile::ADMIN, 'site.read', ['moodle/site:config']);
    }

    /**
     * Changes name the administrators who made them.
     *
     * @return bool
     */
    public static function returns_third_party_data(): bool {
        return true;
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
        $where = '1 = 1';
        $params = [];
        if (isset($args['days'])) {
            $where = 'timemodified >= :since';
            $params['since'] = time() - (int) $args['days'] * DAYSECS;
        }
        $total = $DB->count_records_select('config_log', $where, $params);
        $limit = self::limit($args);
        $offset = self::position($args);
        // Never the columns value and oldvalue.
        $rows = $DB->get_records_select(
            'config_log',
            $where,
            $params,
            'timemodified DESC, id DESC',
            'id, userid, timemodified, plugin, name',
            $offset,
            $limit
        );
        $users = report_helper::users(array_column($rows, 'userid'));
        $context = \context_system::instance();
        $changes = [];
        foreach ($rows as $row) {
            $user = $users[(int) $row->userid] ?? null;
            $changes[] = [
                'setting' => self::label($row->name),
                'plugin' => $row->plugin === null || $row->plugin === '' ? null : self::label($row->plugin),
                'user_id' => (int) $row->userid,
                'full_name' => $user ? people::name($user, $context) : '',
                'time' => self::iso((int) $row->timemodified),
            ];
        }
        $next = $offset + $limit < $total ? self::cursor($offset + $limit) : null;
        $result = new tool_result([
            'changes' => $changes,
            'total' => $total,
            'url' => (new \moodle_url('/report/configlog/index.php'))->out(false),
        ], count($changes), $next);
        $result->thirdparty = count($changes);
        return $result;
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
        return ['total', 'url', 'changes' => ['*' => ['setting', 'plugin', 'user_id', 'full_name', 'time']]];
    }
}
