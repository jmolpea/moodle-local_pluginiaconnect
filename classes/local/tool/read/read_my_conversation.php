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
use local_pluginiaconnect\local\tool\people;
use local_pluginiaconnect\local\tool\tool_definition;
use local_pluginiaconnect\local\tool\tool_requirement;
use local_pluginiaconnect\local\tool\tool_result;

/**
 * Amendment 3, part E (decision of Julio of 26-11-2026): reads the messages of one conversation of the signed-in user.
 *
 * Extended connection (D31), scope conversations.read, teacher profile and above. Only a conversation the user is a
 * member of, enabled and not deleted by the user; any other id gets the same "not found". Messages the user deleted are
 * left out. Each message gives only its text as plain text, its time, whether the user wrote it and the name of who
 * wrote it as the site shows it: no e-mail, picture or other profile data. Nothing is marked as read. Every person
 * other than the user named on the page is charged to the exposure budget.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class read_my_conversation extends base_tool {
    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'read_my_conversation';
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
            'Read my conversation',
            'Returns the messages of one private conversation of the signed-in user, newest first, as plain text with '
                . 'the name of who wrote each one. Messages the user deleted are not returned, and nothing is marked as '
                . 'read.',
            [
                'conversation_id' => [
                    'type' => 'integer', 'minimum' => 1,
                    'description' => "Conversation, as returned by 'list_my_conversations'.",
                ],
            ] + self::paging_properties(),
            ['conversation_id'],
            [
                'type' => 'object',
                'properties' => [
                    'conversation_id' => ['type' => 'integer'],
                    'name' => ['type' => 'string'],
                    'type' => ['type' => 'string', 'enum' => array_values(conversation_helper::TYPES)],
                    'messages' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'message_id' => ['type' => 'integer'],
                                'mine' => ['type' => 'boolean'],
                                'writer' => ['type' => 'string'],
                                'text' => ['type' => 'string'],
                                'time' => ['type' => ['string', 'null'], 'format' => 'date-time'],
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
     * The result holds messages of other people.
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
        global $DB;
        conversation_helper::require_messaging();
        $userid = (int) $call->user->id;
        $conversation = conversation_helper::conversation((int) $args['conversation_id'], $userid);
        $limit = self::limit($args);
        $offset = self::position($args);
        [$rows, $total] = conversation_helper::messages((int) $conversation->id, $userid, $offset, $limit);
        $writers = array_diff(array_unique(array_map(fn($row) => (int) $row->useridfrom, $rows)), [$userid]);
        $names = [];
        if ($writers) {
            $fields = \core_user\fields::for_name()->get_sql('', false, '', '', false)->selects;
            [$in, $inparams] = $DB->get_in_or_equal(array_values($writers), SQL_PARAMS_NAMED);
            // A deleted account is shown as a deleted user, never by its old name (review 1127, M5).
            $rows2 = $DB->get_records_select('user', "id {$in} AND deleted = 0", $inparams, '', "id, {$fields}");
            foreach ($rows2 as $writer) {
                $names[(int) $writer->id] = people::name($writer, \context_system::instance());
            }
        }
        $messages = [];
        foreach ($rows as $row) {
            $from = (int) $row->useridfrom;
            $messages[] = [
                'message_id' => (int) $row->id,
                'mine' => $from === $userid,
                'writer' => $from === $userid ? people::name($call->user, \context_system::instance())
                    : ($names[$from] ?? 'Deleted user'),
                'text' => conversation_helper::text($row),
                'time' => self::iso((int) $row->timecreated),
            ];
        }
        $next = $offset + $limit < $total ? self::cursor($offset + $limit) : null;
        $result = new tool_result([
            'conversation_id' => (int) $conversation->id,
            'name' => conversation_helper::name($conversation, $userid),
            'type' => conversation_helper::TYPES[(int) $conversation->type],
            'messages' => $messages,
            'total' => $total,
        ], count($messages), $next, 'message_conversations', (int) $conversation->id);
        // The name of the conversation names the other person even on a page of the user's own messages (M6).
        $named = (int) $conversation->type === \core_message\api::MESSAGE_CONVERSATION_TYPE_SELF ? 0 : 1;
        $result->thirdparty = max(count($writers), $named);
        return $result;
    }

    /**
     * Output fields.
     *
     * @param string $profile Profile of the token.
     * @return array
     */
    public static function output_fields(string $profile): array {
        return ['conversation_id', 'name', 'type', 'total', 'messages' => ['*' => ['message_id', 'mine', 'writer', 'text',
            'time']]];
    }
}
