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

use local_pluginiaconnect\local\policy\profile;
use local_pluginiaconnect\local\tool\call_context;
use local_pluginiaconnect\local\tool\people;
use local_pluginiaconnect\local\tool\tool_definition;
use local_pluginiaconnect\local\tool\tool_exception;
use local_pluginiaconnect\local\tool\tool_requirement;
use local_pluginiaconnect\local\tool\tool_result;
use local_pluginiaconnect\local\tool\write_tool;

/**
 * Amendment 3, part E: approves one data export request that is awaiting approval.
 *
 * Extended connection (D31), scope privacy.write, always with approval on the site. Only export requests, never a
 * deletion; only a privacy officer of the site. The export itself is prepared by the task of the core and goes to the
 * person, never to the connection. Never a request about or made by the caller.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class approve_data_export_request extends write_tool {
    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'approve_data_export_request';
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
            'Approve data export request',
            'Requests approving one data export request that is awaiting approval; deletion requests are refused. The '
                . 'site prepares the export and gives it to the person, not to this connection.' . self::approval_text(),
            ['request_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Export request awaiting approval.']]
                + self::control_properties(false),
            ['request_id'],
            self::result_schema(['request_id' => ['type' => 'integer'], 'status' => ['type' => 'string']]),
            false,
            true,
            true
        );
    }

    /**
     * Requirements.
     *
     * @return tool_requirement
     */
    public static function requirement(): tool_requirement {
        return new tool_requirement(
            profile::ADMIN,
            'privacy.write',
            ['tool/dataprivacy:managedatarequests'],
            true,
            tool_requirement::APPROVAL_APPROVAL
        );
    }

    /**
     * Data requests are managed at site level.
     *
     * @param array $args Validated arguments.
     * @return \context
     */
    public function resolve_context(array $args): \context {
        return \context_system::instance();
    }

    /**
     * The request, which must be an export awaiting approval.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call context.
     * @return \tool_dataprivacy\data_request
     */
    private static function plan(array $args, call_context $call): \tool_dataprivacy\data_request {
        $request = deny_data_request::load_request($args, $call);
        if ((int) $request->get('type') !== \tool_dataprivacy\api::DATAREQUEST_TYPE_EXPORT) {
            throw new tool_exception('conflict', 'Only export requests can be approved through the connector.');
        }
        return $request;
    }

    /**
     * Description of the change.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call context.
     * @return string|null
     */
    public function preview(array $args, call_context $call): ?string {
        global $DB;
        $request = self::plan($args, $call);
        $text = 'Approve ' . deny_data_request::describe_request($request) . '. Currently awaiting approval; afterwards '
            . 'approved, and the site prepares the export of all the data of that person and makes it available to them.';
        $by = (int) $request->get('requestedby');
        if ($by && $by !== (int) $request->get('userid')) {
            $requester = $DB->get_record('user', ['id' => $by]);
            $name = $requester ? people::name($requester, \context_system::instance()) : 'a deleted user';
            $text .= " It was requested by {$name}, who will also receive the download.";
        }
        return $text;
    }

    /**
     * The summary names the person of the request.
     *
     * @param array $args Arguments of the change.
     * @return int
     */
    public static function preview_exposure(array $args): int {
        return 1;
    }

    /**
     * Applies the change with the privacy API of the core.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call context.
     * @return tool_result
     */
    public function execute(array $args, call_context $call): tool_result {
        $request = self::plan($args, $call);
        require_capability('tool/dataprivacy:managedatarequests', \context_system::instance());
        \tool_dataprivacy\api::approve_data_request((int) $request->get('id'));
        return new tool_result(
            ['request_id' => (int) $request->get('id'), 'status' => 'approved'],
            1,
            null,
            'data_request',
            (int) $request->get('id')
        );
    }

    /**
     * Output fields.
     *
     * @param string $profile Profile.
     * @return array
     */
    public static function output_fields(string $profile): array {
        return ['request_id', 'status'];
    }
}
