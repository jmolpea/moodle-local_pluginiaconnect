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

use local_pluginiaconnect\local\policy\context_filter;
use local_pluginiaconnect\local\policy\profile;
use local_pluginiaconnect\local\tool\base_tool;
use local_pluginiaconnect\local\tool\call_context;
use local_pluginiaconnect\local\tool\people;
use local_pluginiaconnect\local\tool\report_helper;
use local_pluginiaconnect\local\tool\tool_definition;
use local_pluginiaconnect\local\tool\tool_requirement;
use local_pluginiaconnect\local\tool\tool_result;

/**
 * Amendment 3, C.4: course requests waiting for approval.
 *
 * Extended connection (D31). Needs moodle/site:approvecourse in the system context, the capability of the core
 * page of pending requests. Requested names, category, requester and reason. The reason and the summary are text
 * written by the requester: they leave in plain text and cut short, and the tool says so (possible prompt
 * injection). Read only: nothing is approved nor rejected. Paginated; each requester counts for the exposure budget.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class list_course_requests extends base_tool {
    /** @var int Longest reason or summary returned, in characters. */
    private const MAX_TEXT = 1000;

    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'list_course_requests';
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
            'List course requests',
            'Lists the course requests waiting for approval, oldest first: requested full and short name, category, '
                . 'who asked and their reason. The reason and summary are texts written by the requester, returned '
                . 'as plain text.',
            self::paging_properties(),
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
                                'full_name' => ['type' => 'string'],
                                'short_name' => ['type' => 'string'],
                                'category' => ['type' => ['string', 'null']],
                                'requester_id' => ['type' => 'integer'],
                                'requester_name' => ['type' => 'string'],
                                'reason' => ['type' => 'string'],
                                'summary' => ['type' => 'string'],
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
        return new tool_requirement(profile::MANAGER, 'manage.read', ['moodle/site:approvecourse']);
    }

    /**
     * Requesters are other users.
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
        require_once($CFG->dirroot . '/course/lib.php');
        // Only the requests whose course would be created inside the connector's scope, as approve_course_request
        // decides it: the category the core would use (course_request::get_category()). Filtered before paging.
        $inscope = [];
        $categories = [];
        $allowed = [];
        foreach ($DB->get_records('course_request', null, 'id', 'id, category, requester') as $row) {
            $request = class_exists('\core_course\course_request') ? new \core_course\course_request($row)
                : new \course_request($row);
            $category = $request->get_category();
            $categoryid = (int) $category->id;
            $allowed[$categoryid] ??= context_filter::is_category_allowed($categoryid);
            if ($allowed[$categoryid]) {
                $inscope[] = (int) $row->id;
                $categories[(int) $row->id] = $category;
            }
        }
        $total = count($inscope);
        [$page, $next] = self::page($inscope, $args);
        $rows = [];
        if ($page) {
            [$in, $inparams] = $DB->get_in_or_equal($page, SQL_PARAMS_NAMED, 'r');
            $rows = $DB->get_records_select('course_request', "id {$in}", $inparams, 'id', 'id, fullname, shortname, '
                . 'summary, summaryformat, category, reason, requester');
        }
        $users = report_helper::users(array_column($rows, 'requester'));
        $context = \context_system::instance();
        $list = [];
        foreach ($rows as $row) {
            $category = $categories[(int) $row->id];
            $requester = $users[(int) $row->requester] ?? null;
            $list[] = [
                'request_id' => (int) $row->id,
                'full_name' => self::label($row->fullname),
                'short_name' => self::label($row->shortname),
                'category' => $category ? self::label($category->get_formatted_name()) : null,
                'requester_id' => (int) $row->requester,
                'requester_name' => $requester ? people::name($requester, $context) : '',
                'reason' => \core_text::substr(self::plain((string) $row->reason), 0, self::MAX_TEXT),
                'summary' => \core_text::substr(
                    self::plain_stored((string) $row->summary, $row->summaryformat, $context),
                    0,
                    self::MAX_TEXT
                ),
            ];
        }
        $result = new tool_result([
            'requests' => $list,
            'total' => $total,
            'url' => (new \moodle_url('/course/pending.php'))->out(false),
        ], count($list), $next);
        $result->thirdparty = count($list);
        return $result;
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
        return ['total', 'url', 'requests' => ['*' => ['request_id', 'full_name', 'short_name', 'category',
            'requester_id', 'requester_name', 'reason', 'summary']]];
    }
}
