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

use core_message\api;
use local_pluginiaconnect\local\policy\profile;
use local_pluginiaconnect\local\tool\call_context;
use local_pluginiaconnect\local\tool\conversation_helper;
use local_pluginiaconnect\local\tool\people;
use local_pluginiaconnect\local\tool\tool_definition;
use local_pluginiaconnect\local\tool\tool_exception;
use local_pluginiaconnect\local\tool\tool_requirement;
use local_pluginiaconnect\local\tool\tool_result;
use local_pluginiaconnect\local\tool\write_tool;

/**
 * Amendment 3, part E (decision of Julio of 26-11-2026): sends one plain text message, as the signed-in user, to one
 * existing conversation of the user.
 *
 * Extended connection (D31), scope conversations.write, teacher profile and above. Always with approval on the site.
 * Never creates a conversation: only an enabled individual (one-to-one) conversation the user is a member of and has
 * not deleted. A group conversation is refused: one approved reply would reach every member, against the rule of one
 * recipient per call of amendment 3, C.5 (review 3, conservative reading). Refused when the other person has blocked
 * the user, when the site rules of the core refuse it (api::can_send_message_to_conversation(): moodle/site:sendmessage
 * and the privacy preference of the other person) and when the daily number of message recipients of the connection
 * would be passed (shared with the other messaging tools). Sent with api::send_message_to_conversation(); a sent
 * message cannot be withdrawn.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class reply_my_conversation extends write_tool {
    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'reply_my_conversation';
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
            'Reply in my conversation',
            'Requests sending one plain text message to one existing one-to-one conversation of the signed-in user. '
                . 'Group conversations are refused: a reply there would reach every member, so it is written on the '
                . 'site. It never starts a new conversation, is refused when the other person has blocked the user, '
                . 'and a sent message cannot be withdrawn.' . self::approval_text(),
            [
                'conversation_id' => [
                    'type' => 'integer', 'minimum' => 1,
                    'description' => "Conversation, as returned by 'list_my_conversations'.",
                ],
                'message' => [
                    'type' => 'string', 'minLength' => 1, 'maxLength' => 4000,
                    'description' => 'Text of the message, as plain text.',
                ],
            ] + self::control_properties(false),
            ['conversation_id', 'message'],
            self::result_schema([
                'conversation_id' => ['type' => 'integer'],
                'message_id' => ['type' => 'integer'],
                'recipients' => ['type' => 'integer'],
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
        return new tool_requirement(profile::TEACHER, 'conversations.write', [], true, tool_requirement::APPROVAL_APPROVAL);
    }

    /**
     * The summary names the other member of the conversation (review 1127, M6): only one-to-one conversations are
     * accepted (review 3).
     *
     * @param array $args Arguments of the change.
     * @return int
     */
    public static function preview_exposure(array $args): int {
        return 1;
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
     * Checks the conversation, the members and the text.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call context.
     * @return array [conversation, other members, text]
     */
    private static function plan(array $args, call_context $call): array {
        conversation_helper::require_messaging();
        $userid = (int) $call->user->id;
        $conversation = conversation_helper::conversation((int) $args['conversation_id'], $userid);
        if ((int) $conversation->type === api::MESSAGE_CONVERSATION_TYPE_SELF) {
            throw new tool_exception('conflict', 'This is your personal space, not a conversation with other people.');
        }
        // One recipient per call (amendment 3, C.5; review 3): a reply in a group conversation reaches every member.
        if ((int) $conversation->type !== api::MESSAGE_CONVERSATION_TYPE_INDIVIDUAL) {
            throw new tool_exception('conflict', 'This is a group conversation: a reply would reach every member, and '
                . 'this tool only replies to one person. Write in it on the site.');
        }
        $others = conversation_helper::others((int) $conversation->id, $userid);
        if (!$others) {
            throw new tool_exception('conflict', 'Nobody else is left in this conversation.');
        }
        if (count($others) > 1) {
            throw new tool_exception('conflict', 'This conversation has more than one other member: write in it on the site.');
        }
        foreach ($others as $other) {
            if (api::is_blocked((int) $other->id, $userid)) {
                throw new tool_exception('conflict', 'A member of this conversation does not accept your messages.');
            }
        }
        if (!api::can_send_message_to_conversation($userid, (int) $conversation->id)) {
            throw new tool_exception('permission_denied', 'The messaging settings of the site do not let you write here.');
        }
        send_message_to_participants::require_recipient_budget($call, count($others));
        $text = self::caller_text((string) $args['message'], 4000);
        if ($text === '') {
            throw new tool_exception('validation_error', "'message' must contain visible text.");
        }
        return [$conversation, $others, $text];
    }

    /**
     * Description of the change, with the members and the full text.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call context.
     * @return string|null
     */
    public function preview(array $args, call_context $call): ?string {
        [$conversation, $others, $text] = self::plan($args, $call);
        $names = array_map(fn($user) => people::name($user, \context_system::instance()), $others);
        return "Send a message, as yourself, to the conversation '"
            . conversation_helper::name($conversation, (int) $call->user->id) . "' with " . count($others)
            . ' other member(s): ' . implode(', ', $names) . ". It cannot be withdrawn. Text: {$text}";
    }

    /**
     * Sends the message through the messaging API of the core.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call context.
     * @return tool_result
     */
    public function execute(array $args, call_context $call): tool_result {
        [$conversation, $others, $text] = self::plan($args, $call);
        send_message_to_participants::charge_recipient_budget($call, count($others));
        $message = api::send_message_to_conversation((int) $call->user->id, (int) $conversation->id, $text, FORMAT_PLAIN);
        return new tool_result([
            'conversation_id' => (int) $conversation->id,
            'message_id' => (int) $message->id,
            'recipients' => count($others),
        ], 1, null, 'message_conversations', (int) $conversation->id);
    }

    /**
     * Output fields.
     *
     * @param string $profile Profile.
     * @return array
     */
    public static function output_fields(string $profile): array {
        return ['conversation_id', 'message_id', 'recipients'];
    }
}
