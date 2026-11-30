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
use local_pluginiaconnect\local\policy\profile;
use local_pluginiaconnect\local\tool\base_tool;
use local_pluginiaconnect\local\tool\call_context;
use local_pluginiaconnect\local\tool\people;
use local_pluginiaconnect\local\tool\tool_definition;
use local_pluginiaconnect\local\tool\tool_exception;
use local_pluginiaconnect\local\tool\tool_requirement;
use local_pluginiaconnect\local\tool\tool_result;

/**
 * Amendment 3, C.4: the data requests of the site (export, deletion and others), for the privacy officer.
 *
 * Extended connection (D31), scope privacy.read. Needs tool/dataprivacy:managedatarequests in the system context and
 * that the caller is a privacy officer of the site (tool_dataprivacy\api::is_site_dpo()), as the page of data requests
 * does. A fixed query on the requests table, newest first, optionally filtered by state. For each request: type,
 * state, the person it is about, whether that person asked for it, dates and the comment in plain text, cut short.
 * Never the files of an export nor the DPO's own comment. Paginated; each request counts for the exposure budget.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class list_data_requests extends base_tool {
    /** @var string[] Type value => name. */
    private const TYPES = [1 => 'export', 2 => 'delete', 3 => 'other'];

    /** @var string[] State value => name. */
    private const STATES = [
        0 => 'pending', 1 => 'preprocessing', 2 => 'awaiting_approval', 3 => 'approved', 4 => 'processing',
        5 => 'complete', 6 => 'cancelled', 7 => 'rejected', 8 => 'download_ready', 9 => 'expired', 10 => 'deleted',
    ];

    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'list_data_requests';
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
            'List data requests',
            'Lists the data requests of the site (export of personal data, deletion and others) for the privacy '
                . 'officer, newest first: type, state, the person it is about, whether that person asked for it, dates '
                . 'and a short extract of the comment. It never approves, rejects nor downloads anything.',
            [
                'state' => [
                    'type' => 'string', 'enum' => array_values(self::STATES),
                    'description' => 'Optional: only the requests in this state.',
                ],
            ] + self::paging_properties(),
            [],
            [
                'type' => 'object',
                'properties' => [
                    'requests' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'request_id' => ['type' => 'integer'],
                                'type' => ['type' => 'string'],
                                'state' => ['type' => 'string'],
                                'user' => ['type' => 'object', 'properties' => people::schema()],
                                'requested_by_user' => ['type' => 'boolean'],
                                'comment' => ['type' => 'string'],
                                'created' => ['type' => ['string', 'null'], 'format' => 'date-time'],
                                'modified' => ['type' => ['string', 'null'], 'format' => 'date-time'],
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
        return new tool_requirement(profile::ADMIN, 'privacy.read', ['tool/dataprivacy:managedatarequests']);
    }

    /**
     * The requests are about other users.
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
        if (!\tool_dataprivacy\api::is_site_dpo((int) $call->user->id)) {
            throw new tool_exception('permission_denied', 'Only a privacy officer of the site can read the data requests.');
        }
        $where = '1 = 1';
        $params = [];
        if (isset($args['state'])) {
            $where = 'status = :state';
            $params['state'] = (int) array_search($args['state'], self::STATES, true);
        }
        $total = $DB->count_records_select('tool_dataprivacy_request', $where, $params);
        $limit = self::limit($args);
        $offset = self::position($args);
        $rows = $DB->get_records_select(
            'tool_dataprivacy_request',
            $where,
            $params,
            'timecreated DESC, id DESC',
            'id, type, status, userid, requestedby, comments, timecreated, timemodified',
            $offset,
            $limit
        );
        $users = $DB->get_records_list('user', 'id', array_unique(array_map(fn($row) => (int) $row->userid, $rows)));
        $emails = people::may_see_emails($call);
        $items = [];
        foreach ($rows as $row) {
            $user = $users[(int) $row->userid] ?? null;
            $items[] = [
                'request_id' => (int) $row->id,
                'type' => self::TYPES[(int) $row->type] ?? 'other',
                'state' => self::STATES[(int) $row->status] ?? 'unknown',
                'user' => $user ? people::describe($user, $call, null, $emails) : (object) [],
                'requested_by_user' => (int) $row->requestedby === (int) $row->userid,
                'comment' => text_sanitizer::clean_plain(self::plain((string) $row->comments), 300),
                'created' => self::iso((int) $row->timecreated),
                'modified' => self::iso((int) $row->timemodified),
            ];
        }
        $next = $offset + $limit < $total ? self::cursor($offset + $limit) : null;
        $result = new tool_result(['requests' => $items, 'total' => $total], count($items), $next);
        $result->thirdparty = count($items);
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
        return ['total', 'requests' => ['*' => ['request_id', 'type', 'state', 'user' => people::fields($profile),
            'requested_by_user', 'comment', 'created', 'modified']]];
    }
}
