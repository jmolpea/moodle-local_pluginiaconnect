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
use local_pluginiaconnect\local\tool\tool_exception;
use local_pluginiaconnect\local\tool\tool_requirement;
use local_pluginiaconnect\local\tool\tool_result;

/**
 * Amendment 3, C.4: site badges and who holds them.
 *
 * Extended connection (D31). Needs badges switched on and moodle/badges:viewawarded in the system context. Without a
 * badge: the active site badges with their number of holders. With a badge: its holders page by page (deleted
 * accounts left out); each holder counts for the exposure budget. Descriptions in plain text.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class list_site_badges extends base_tool {
    /** @var int[] Badge statuses that can be awarded (BADGE_STATUS_ACTIVE and BADGE_STATUS_ACTIVE_LOCKED). */
    private const ACTIVE = [1, 3];

    /** @var int Badge type of a site badge (BADGE_TYPE_SITE). */
    private const TYPE_SITE = 1;

    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'list_site_badges';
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
            'List site badges',
            'Lists the active site badges with how many people hold each. With badge_id, lists who holds that badge and '
                . 'when it was issued, page by page.',
            [
                'badge_id' => [
                    'type' => 'integer', 'minimum' => 1,
                    'description' => 'Optional: list the holders of this site badge.',
                ],
            ] + self::paging_properties(),
            [],
            [
                'type' => 'object',
                'properties' => [
                    'badges' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'badge_id' => ['type' => 'integer'],
                                'name' => ['type' => 'string'],
                                'description' => ['type' => 'string'],
                                'holders' => ['type' => 'integer'],
                            ],
                        ],
                    ],
                    'holders' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'user_id' => ['type' => 'integer'],
                                'full_name' => ['type' => 'string'],
                                'issued' => ['type' => ['string', 'null'], 'format' => 'date-time'],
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
        return new tool_requirement(profile::MANAGER, 'reports.read', ['moodle/badges:viewawarded']);
    }

    /**
     * Holders are other users.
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
        global $CFG, $DB;
        if (empty($CFG->enablebadges)) {
            throw new tool_exception('conflict', 'Badges are switched off on this site.');
        }
        $context = \context_system::instance();
        [$in, $params] = $DB->get_in_or_equal(self::ACTIVE, SQL_PARAMS_NAMED, 's');
        $badges = $DB->get_records_select(
            'badge',
            "type = :type AND status {$in}",
            $params + ['type' => self::TYPE_SITE],
            'name, id',
            'id, name, description'
        );
        $url = (new \moodle_url('/badges/index.php', ['type' => self::TYPE_SITE]))->out(false);
        if (isset($args['badge_id'])) {
            $badge = $badges[(int) $args['badge_id']] ?? null;
            if ($badge === null) {
                throw new tool_exception('not_found', self::ITEM_NOT_FOUND);
            }
            $params = ['badge' => (int) $badge->id];
            $sql = "FROM {badge_issued} bi JOIN {user} u ON u.id = bi.userid WHERE bi.badgeid = :badge AND u.deleted = 0";
            $total = $DB->count_records_sql("SELECT COUNT(1) {$sql}", $params);
            $limit = self::limit($args);
            $offset = self::position($args);
            $rows = $DB->get_records_sql(
                "SELECT bi.id, bi.userid, bi.dateissued {$sql} ORDER BY bi.dateissued, bi.id",
                $params,
                $offset,
                $limit
            );
            $users = report_helper::users(array_column($rows, 'userid'));
            $holders = [];
            foreach ($rows as $row) {
                $holders[] = [
                    'user_id' => (int) $row->userid,
                    'full_name' => isset($users[(int) $row->userid]) ? people::name($users[(int) $row->userid], $context) : '',
                    'issued' => self::iso((int) $row->dateissued),
                ];
            }
            $next = $offset + $limit < $total ? self::cursor($offset + $limit) : null;
            $result = new tool_result(['holders' => $holders, 'total' => $total, 'url' => $url], count($holders), $next);
            $result->thirdparty = count($holders);
            return $result;
        }
        [$page, $next] = self::page($badges, $args);
        $list = [];
        foreach ($page as $badge) {
            $list[] = [
                'badge_id' => (int) $badge->id,
                'name' => self::label(format_string($badge->name, true, ['context' => $context])),
                'description' => self::plain((string) $badge->description),
                'holders' => $DB->count_records_sql(
                    'SELECT COUNT(1) FROM {badge_issued} bi JOIN {user} u ON u.id = bi.userid
                      WHERE bi.badgeid = :badge AND u.deleted = 0',
                    ['badge' => $badge->id]
                ),
            ];
        }
        return new tool_result(['badges' => $list, 'total' => count($badges), 'url' => $url], count($list), $next);
    }

    /**
     * Output fields.
     *
     * @param string $profile Profile of the token.
     * @return array
     */
    public static function output_fields(string $profile): array {
        if (!profile::at_least($profile, profile::MANAGER)) {
            return [];
        }
        return ['total', 'url', 'badges' => ['*' => ['badge_id', 'name', 'description', 'holders']],
            'holders' => ['*' => ['user_id', 'full_name', 'issued']]];
    }
}
