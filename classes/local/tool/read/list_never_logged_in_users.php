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
use local_pluginiaconnect\local\tool\tool_definition;
use local_pluginiaconnect\local\tool\tool_requirement;
use local_pluginiaconnect\local\tool\tool_result;

/**
 * Amendment 3, C.4: confirmed accounts that never logged in.
 *
 * Extended connection (D31). Needs moodle/user:update in the system context. Accounts that are confirmed, not
 * deleted and have no first access, oldest first. The fields every tool gives about a person (people::describe()),
 * the creation date and whether the account is suspended. Paginated; each account counts for the exposure budget.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class list_never_logged_in_users extends base_tool {
    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'list_never_logged_in_users';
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
            'List users who never logged in',
            'Lists the confirmed accounts that never logged in, oldest first, with the date each was created and '
                . 'whether it is suspended. E-mail only when the site allows it.',
            self::paging_properties(),
            [],
            [
                'type' => 'object',
                'properties' => [
                    'users' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => people::schema() + [
                                'created' => ['type' => ['string', 'null'], 'format' => 'date-time'],
                                'suspended' => ['type' => 'boolean'],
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
        return new tool_requirement(profile::ADMIN, 'users.read', ['moodle/user:update']);
    }

    /**
     * The accounts are other users.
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
        $where = 'confirmed = 1 AND deleted = 0 AND firstaccess = 0 AND id <> :guest';
        $params = ['guest' => (int) $CFG->siteguest];
        $total = $DB->count_records_select('user', $where, $params);
        $limit = self::limit($args);
        $offset = self::position($args);
        $rows = $DB->get_records_select('user', $where, $params, 'timecreated, id', '*', $offset, $limit);
        $emails = people::may_see_emails($call);
        $users = [];
        foreach ($rows as $user) {
            $users[] = people::describe($user, $call, null, $emails) + [
                'created' => self::iso((int) $user->timecreated),
                'suspended' => !empty($user->suspended),
            ];
        }
        $next = $offset + $limit < $total ? self::cursor($offset + $limit) : null;
        $result = new tool_result(['users' => $users, 'total' => $total], count($users), $next);
        $result->thirdparty = count($users);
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
        return ['total', 'users' => ['*' => array_merge(people::fields($profile), ['created', 'suspended'])]];
    }
}
