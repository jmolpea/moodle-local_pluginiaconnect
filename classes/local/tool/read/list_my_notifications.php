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

use local_pluginiaconnect\local\guardrail\text_sanitizer;
use local_pluginiaconnect\local\policy\context_filter;
use local_pluginiaconnect\local\policy\profile;
use local_pluginiaconnect\local\tool\base_tool;
use local_pluginiaconnect\local\tool\call_context;
use local_pluginiaconnect\local\tool\tool_definition;
use local_pluginiaconnect\local\tool\tool_requirement;
use local_pluginiaconnect\local\tool\tool_result;

/**
 * Amendment 3, C.4: the notifications the site sent to the user.
 *
 * Extended connection (D31), scope notifications.read. Only the notifications addressed to the caller (a fixed query
 * on useridto), newest first: subject, a short extract in plain text, the component that sent it, whether it was
 * read and when it arrived. Never the sender, the full message, the link of the notification nor private messages,
 * which Moodle keeps in other tables. Reading does not mark anything as read.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class list_my_notifications extends base_tool {
    /** @var int Length of the extract. */
    private const EXTRACT = 200;

    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'list_my_notifications';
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
            'List my notifications',
            'Lists the notifications the site sent to the signed-in user, newest first: subject, a short extract, '
                . 'the part of the site that sent it, whether it was read and when it arrived. It does not mark '
                . 'anything as read and never returns private messages.',
            [
                'unread_only' => ['type' => 'boolean', 'description' => 'Optional: only the notifications not read yet.'],
            ] + self::paging_properties(),
            [],
            [
                'type' => 'object',
                'properties' => [
                    'notifications' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'id' => ['type' => 'integer'],
                                'subject' => ['type' => 'string'],
                                'extract' => ['type' => 'string'],
                                'component' => ['type' => 'string'],
                                'read' => ['type' => 'boolean'],
                                'created' => ['type' => ['string', 'null'], 'format' => 'date-time'],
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
        return new tool_requirement(profile::STUDENT, 'notifications.read');
    }

    /**
     * The user's own notifications.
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
        $me = (int) $call->user->id;
        $where = 'useridto = :me';
        $params = ['me' => $me];
        if (!empty($args['unread_only'])) {
            $where .= ' AND timeread IS NULL';
        }
        // The core copies the course of a notification into its custom data (core\message\message::set_customdata()).
        // A notification about a course outside the connector's scope is left out; one without a course (sent by the
        // site itself) stays. The list is filtered before it is paged, so the total and the pages agree.
        $kept = [];
        $allowed = [];
        $all = $DB->get_recordset_select(
            'notifications',
            $where,
            $params,
            'timecreated DESC, id DESC',
            'id, useridfrom, customdata'
        );
        foreach ($all as $row) {
            $courseid = self::course_of((string) $row->customdata);
            if ($courseid !== null) {
                $allowed[$courseid] ??= context_filter::is_course_allowed($courseid);
                if (!$allowed[$courseid]) {
                    continue;
                }
            }
            $kept[(int) $row->id] = (int) $row->useridfrom;
        }
        $all->close();
        [$page, $next] = self::page(array_keys($kept), $args);
        $rows = [];
        if ($page) {
            [$in, $inparams] = $DB->get_in_or_equal($page, SQL_PARAMS_NAMED, 'n');
            $rows = $DB->get_records_select(
                'notifications',
                "id {$in}",
                $inparams,
                'timecreated DESC, id DESC',
                'id, subject, smallmessage, fullmessage, component, timeread, timecreated'
            );
        }
        $items = [];
        $others = 0;
        foreach ($rows as $row) {
            // A notification sent by another person (a forum post, a message about a submission) is about them.
            $from = $kept[(int) $row->id];
            if ($from > 0 && $from !== $me) {
                $others++;
            }
            $text = trim((string) $row->smallmessage) !== '' ? (string) $row->smallmessage : (string) $row->fullmessage;
            $items[] = [
                'id' => (int) $row->id,
                // The subject is plain text in Moodle; tags a sender put in it are dropped, not rendered.
                'subject' => text_sanitizer::clean_plain(strip_tags((string) $row->subject), 255),
                'extract' => text_sanitizer::clean_plain(self::plain($text), self::EXTRACT),
                'component' => clean_param((string) $row->component, PARAM_COMPONENT),
                'read' => $row->timeread !== null,
                'created' => self::iso((int) $row->timecreated),
            ];
        }
        $result = new tool_result(['notifications' => $items, 'total' => count($kept)], count($items), $next);
        $result->thirdparty = $others;
        return $result;
    }

    /**
     * Notifications sent by other people are records about them, subject to the exposure budget.
     *
     * @return bool
     */
    public static function returns_third_party_data(): bool {
        return true;
    }

    /**
     * Course a notification is about, as the core stores it in its custom data.
     *
     * @param string $customdata JSON custom data of the notification.
     * @return int|null Null when the notification names no course.
     */
    private static function course_of(string $customdata): ?int {
        if ($customdata === '') {
            return null;
        }
        $data = json_decode($customdata);
        if (!is_object($data) || !isset($data->courseid) || !is_numeric($data->courseid)) {
            return null;
        }
        return (int) $data->courseid;
    }

    /**
     * Output fields.
     *
     * @param string $profile Profile of the token.
     * @return array
     */
    public static function output_fields(string $profile): array {
        return ['total', 'notifications' => ['*' => ['id', 'subject', 'extract', 'component', 'read', 'created']]];
    }
}
