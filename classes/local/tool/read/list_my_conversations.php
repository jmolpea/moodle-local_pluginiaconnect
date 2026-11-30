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
use local_pluginiaconnect\local\tool\conversation_helper;
use local_pluginiaconnect\local\tool\tool_definition;
use local_pluginiaconnect\local\tool\tool_requirement;
use local_pluginiaconnect\local\tool\tool_result;

/**
 * Amendment 3, part E (decision of Julio of 26-11-2026): lists the private conversations of the signed-in user.
 *
 * Extended connection (D31), scope conversations.read, teacher profile and above. Only conversations the user is a
 * member of, enabled, and not deleted by the user; never anybody else's. For each one only the name shown on the site
 * (the other person's name or the group name), the type, the number of members and of unread messages and the time of
 * the last message: no text, no e-mail and no other profile data of the other members. Nothing is marked as read.
 * Needs private messaging switched on for the site.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class list_my_conversations extends base_tool {
    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'list_my_conversations';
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
            'List my conversations',
            'Lists the private conversations of the signed-in user, most recent first: name, type, number of members '
                . 'and of unread messages, and when the last message arrived. It returns no message text and does not '
                . 'mark anything as read.',
            self::paging_properties(),
            [],
            [
                'type' => 'object',
                'properties' => [
                    'conversations' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'conversation_id' => ['type' => 'integer'],
                                'name' => ['type' => 'string'],
                                'type' => ['type' => 'string', 'enum' => array_values(conversation_helper::TYPES)],
                                'members' => ['type' => 'integer'],
                                'unread' => ['type' => 'integer'],
                                'last_message' => ['type' => ['string', 'null'], 'format' => 'date-time'],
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
        return new tool_requirement(profile::TEACHER, 'conversations.read');
    }

    /**
     * The user's own conversations.
     *
     * @param array $args Validated arguments.
     * @return \context
     */
    public function resolve_context(array $args): \context {
        return \context_system::instance();
    }

    /**
     * The result names other people.
     *
     * @return bool
     */
    public static function returns_third_party_data(): bool {
        return true;
    }

    /**
     * Runs the tool.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call data.
     * @return tool_result
     */
    public function execute(array $args, call_context $call): tool_result {
        conversation_helper::require_messaging();
        $userid = (int) $call->user->id;
        $limit = self::limit($args);
        $offset = self::position($args);
        [$rows, $total] = conversation_helper::page($userid, $offset, $limit);
        $items = [];
        $others = 0;
        foreach ($rows as $row) {
            $items[] = [
                'conversation_id' => (int) $row->id,
                'name' => conversation_helper::name($row, $userid),
                'type' => conversation_helper::TYPES[(int) $row->type] ?? 'individual',
                'members' => (int) $row->members,
                'unread' => (int) $row->unread,
                'last_message' => self::iso((int) $row->lasttime ?: null),
            ];
            $others += (int) $row->type === \core_message\api::MESSAGE_CONVERSATION_TYPE_SELF ? 0 : 1;
        }
        $next = $offset + $limit < $total ? self::cursor($offset + $limit) : null;
        $result = new tool_result(['conversations' => $items, 'total' => $total], count($items), $next);
        $result->thirdparty = $others;
        return $result;
    }

    /**
     * Output fields.
     *
     * @param string $profile Profile of the token.
     * @return array
     */
    public static function output_fields(string $profile): array {
        return ['total', 'conversations' => ['*' => ['conversation_id', 'name', 'type', 'members', 'unread', 'last_message']]];
    }
}
