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

namespace local_pluginiaconnect\local\tool;

use core_message\api;
use local_pluginiaconnect\local\guardrail\text_sanitizer;
use local_pluginiaconnect\local\policy\context_filter;

/**
 * The private conversations of the signed-in user (amendment 3, part E, decision of Julio of 26-11-2026): only
 * conversations the user is a member of, enabled, and with at least one message the user has not deleted (a group
 * conversation counts even without messages). Every query is fixed, with bound parameters.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class conversation_helper {
    /** @var string Answer for a conversation that does not exist or is not the user's. */
    public const NOT_FOUND = 'No conversation of yours with this id was found.';

    /** @var string[] Conversation type => name in results. */
    public const TYPES = [
        api::MESSAGE_CONVERSATION_TYPE_INDIVIDUAL => 'individual',
        api::MESSAGE_CONVERSATION_TYPE_GROUP => 'group',
        api::MESSAGE_CONVERSATION_TYPE_SELF => 'self',
    ];

    /**
     * Fails when private messaging is switched off on the site.
     *
     * @return void
     */
    public static function require_messaging(): void {
        global $CFG;
        if (empty($CFG->messaging)) {
            throw new tool_exception('tool_disabled', 'Messaging is switched off on this site.');
        }
    }

    /**
     * SQL condition: message m is not deleted for the user. Fixed text; only the suffix of the names changes.
     *
     * @param string $suffix Suffix of the alias and of the parameter names, a literal of this class.
     * @return string
     */
    private static function not_deleted(string $suffix = ''): string {
        return "NOT EXISTS (SELECT 1 FROM {message_user_actions} mua{$suffix}
                             WHERE mua{$suffix}.messageid = m.id AND mua{$suffix}.userid = :meact{$suffix}
                                   AND mua{$suffix}.action = :deleted{$suffix})";
    }

    /**
     * Parameters of the condition of not_deleted().
     *
     * @param int $userid User.
     * @param string $suffix Suffix used in not_deleted().
     * @return array
     */
    private static function not_deleted_params(int $userid, string $suffix = ''): array {
        return ["meact{$suffix}" => $userid, "deleted{$suffix}" => api::MESSAGE_ACTION_DELETED];
    }

    /**
     * Query of the user's conversations, with the time of the last message and the unread count.
     *
     * @param int $userid User.
     * @return array [SQL of the inner select, parameters]
     */
    private static function base_query(int $userid): array {
        global $DB;
        $notdeleted = self::not_deleted();
        $notdeleted2 = self::not_deleted('2');
        $sql = "SELECT mc.id, mc.type, mc.name, mc.contextid,
                       (SELECT COALESCE(MAX(m.timecreated), 0) FROM {messages} m
                         WHERE m.conversationid = mc.id AND {$notdeleted}) AS lasttime,
                       (SELECT COUNT(1) FROM {messages} m
                         WHERE m.conversationid = mc.id AND m.useridfrom <> :mefrom AND {$notdeleted2}
                               AND NOT EXISTS (SELECT 1 FROM {message_user_actions} mur
                                                WHERE mur.messageid = m.id AND mur.userid = :meread
                                                      AND mur.action = :read)) AS unread,
                       (SELECT COUNT(1) FROM {message_conversation_members} mcx
                         WHERE mcx.conversationid = mc.id) AS members
                  FROM {message_conversations} mc
                  JOIN {message_conversation_members} mcm ON mcm.conversationid = mc.id AND mcm.userid = :me
                 WHERE mc.enabled = 1 AND (mc.type <> :gtype";
        $params = self::not_deleted_params($userid) + self::not_deleted_params($userid, '2') + [
            'mefrom' => $userid, 'meread' => $userid, 'read' => api::MESSAGE_ACTION_READ, 'me' => $userid,
            'gtype' => api::MESSAGE_CONVERSATION_TYPE_GROUP,
        ];
        // A group conversation belongs to a course: only those of courses in the scope of the connector that the user
        // can enter (review 1127, I1). The others answer as if they did not exist.
        $allowed = self::allowed_group_contexts($userid);
        if ($allowed) {
            [$in, $inparams] = $DB->get_in_or_equal($allowed, SQL_PARAMS_NAMED, 'gctx');
            $sql .= " OR mc.contextid {$in}";
            $params += $inparams;
        }
        return [$sql . ')', $params];
    }

    /**
     * Contexts of the group conversations of the user whose course is in the scope of the connector and open to them.
     *
     * @param int $userid User.
     * @return int[]
     */
    private static function allowed_group_contexts(int $userid): array {
        global $DB;
        $contextids = $DB->get_fieldset_sql(
            "SELECT DISTINCT mc.contextid
               FROM {message_conversations} mc
               JOIN {message_conversation_members} mcm ON mcm.conversationid = mc.id AND mcm.userid = :me
              WHERE mc.type = :gtype AND mc.contextid IS NOT NULL",
            ['me' => $userid, 'gtype' => api::MESSAGE_CONVERSATION_TYPE_GROUP]
        );
        $allowed = [];
        foreach ($contextids as $contextid) {
            $context = \context::instance_by_id((int) $contextid, IGNORE_MISSING);
            $coursecontext = $context ? $context->get_course_context(false) : null;
            if (!$coursecontext || (int) $coursecontext->instanceid === SITEID) {
                continue;
            }
            $course = $DB->get_record('course', ['id' => $coursecontext->instanceid]);
            if ($course && context_filter::is_context_allowed($context) && can_access_course($course, $userid, '', true)) {
                $allowed[] = (int) $contextid;
            }
        }
        return $allowed;
    }

    /**
     * One page of the user's conversations, newest activity first, and the total.
     *
     * @param int $userid User.
     * @param int $offset Offset.
     * @param int $limit Page size.
     * @return array [rows, total]
     */
    public static function page(int $userid, int $offset, int $limit): array {
        global $DB;
        [$inner, $params] = self::base_query($userid);
        $visible = '(c.type = :grouptype OR c.lasttime > 0)';
        $params['grouptype'] = api::MESSAGE_CONVERSATION_TYPE_GROUP;
        $total = (int) $DB->count_records_sql("SELECT COUNT(1) FROM ({$inner}) c WHERE {$visible}", $params);
        $rows = $DB->get_records_sql(
            "SELECT c.* FROM ({$inner}) c WHERE {$visible} ORDER BY c.lasttime DESC, c.id DESC",
            $params,
            $offset,
            $limit
        );
        return [array_values($rows), $total];
    }

    /**
     * One conversation of the user, or 'not_found' for one that does not exist, is not the user's, is disabled or
     * holds only messages the user deleted.
     *
     * @param int $conversationid Conversation id sent by the caller.
     * @param int $userid User.
     * @return \stdClass
     */
    public static function conversation(int $conversationid, int $userid): \stdClass {
        global $DB;
        [$inner, $params] = self::base_query($userid);
        $params['grouptype'] = api::MESSAGE_CONVERSATION_TYPE_GROUP;
        $params['conv'] = $conversationid;
        $row = $DB->get_record_sql(
            "SELECT c.* FROM ({$inner}) c WHERE c.id = :conv AND (c.type = :grouptype OR c.lasttime > 0)",
            $params
        );
        if (!$row || !isset(self::TYPES[(int) $row->type])) {
            throw new tool_exception('not_found', self::NOT_FOUND);
        }
        return $row;
    }

    /**
     * The other members of a conversation, real accounts only.
     *
     * @param int $conversationid Conversation.
     * @param int $userid User.
     * @return \stdClass[] User records by id.
     */
    public static function others(int $conversationid, int $userid): array {
        global $DB;
        $fields = \core_user\fields::for_name()->get_sql('u', false, '', '', false)->selects;
        return $DB->get_records_sql(
            "SELECT u.id, u.deleted, {$fields}
               FROM {message_conversation_members} mcm
               JOIN {user} u ON u.id = mcm.userid
              WHERE mcm.conversationid = :conv AND mcm.userid <> :me AND u.deleted = 0
           ORDER BY u.id",
            ['conv' => $conversationid, 'me' => $userid]
        );
    }

    /**
     * Name of a conversation as the user sees it.
     *
     * @param \stdClass $conversation Row of page() or conversation().
     * @param int $userid User.
     * @return string
     */
    public static function name(\stdClass $conversation, int $userid): string {
        $type = (int) $conversation->type;
        if ($type === api::MESSAGE_CONVERSATION_TYPE_SELF) {
            return 'Personal space';
        }
        if ($type === api::MESSAGE_CONVERSATION_TYPE_GROUP) {
            $context = $conversation->contextid ? \context::instance_by_id((int) $conversation->contextid, IGNORE_MISSING) : null;
            $name = format_string((string) $conversation->name, true, ['context' => $context ?: \context_system::instance()]);
            return text_sanitizer::clean_plain(html_entity_decode(strip_tags($name), ENT_QUOTES | ENT_HTML5, 'UTF-8'), 255);
        }
        $names = array_map(
            fn(\stdClass $user): string => people::name($user, \context_system::instance()),
            self::others((int) $conversation->id, $userid)
        );
        return $names ? implode(', ', $names) : 'Deleted user';
    }

    /**
     * One page of the messages of a conversation the user has not deleted, newest first.
     *
     * @param int $conversationid Conversation.
     * @param int $userid User.
     * @param int $offset Offset.
     * @param int $limit Page size.
     * @return array [rows, total]
     */
    public static function messages(int $conversationid, int $userid, int $offset, int $limit): array {
        global $DB;
        $where = 'm.conversationid = :conv AND ' . self::not_deleted();
        $params = ['conv' => $conversationid] + self::not_deleted_params($userid);
        $total = (int) $DB->count_records_sql("SELECT COUNT(1) FROM {messages} m WHERE {$where}", $params);
        $rows = $DB->get_records_sql(
            "SELECT m.id, m.useridfrom, m.fullmessage, m.fullmessageformat, m.fullmessagehtml, m.smallmessage, m.timecreated
               FROM {messages} m
              WHERE {$where}
           ORDER BY m.timecreated DESC, m.id DESC",
            $params,
            $offset,
            $limit
        );
        return [array_values($rows), $total];
    }

    /**
     * Plain text of one message.
     *
     * @param \stdClass $message Row of messages().
     * @return string
     */
    public static function text(\stdClass $message): string {
        if ((int) $message->fullmessageformat === FORMAT_HTML && trim((string) $message->fullmessagehtml) !== '') {
            return text_sanitizer::clean_plain(text_sanitizer::to_plain((string) $message->fullmessagehtml), 4000);
        }
        $text = trim((string) $message->fullmessage) !== '' ? (string) $message->fullmessage : (string) $message->smallmessage;
        if ((int) $message->fullmessageformat === FORMAT_HTML || (int) $message->fullmessageformat === FORMAT_MOODLE) {
            $text = text_sanitizer::to_plain($text);
        }
        return text_sanitizer::clean_plain($text, 4000);
    }
}
