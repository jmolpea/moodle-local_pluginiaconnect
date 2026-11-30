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
 * Amendment 3, C.5: rejects one data request (export or deletion) that is awaiting approval.
 *
 * Extended connection (D31), scope privacy.write, always with approval on the site. Only a privacy officer of the
 * site (tool_dataprivacy\api::is_site_dpo()), with tool/dataprivacy:managedatarequests. Approving a deletion is out
 * of the catalogue. Never a request about or made by the caller.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class deny_data_request extends write_tool {
    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'deny_data_request';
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
            'Reject data request',
            'Requests rejecting one data request of the privacy page of the site that is awaiting approval. Only the '
                . 'privacy officer of the site can do it.' . self::approval_text(),
            ['request_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Data request awaiting approval.']]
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
     * The request, which must be awaiting approval.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call context.
     * @return \tool_dataprivacy\data_request
     */
    public static function load_request(array $args, call_context $call): \tool_dataprivacy\data_request {
        global $DB;
        if (!\tool_dataprivacy\api::is_site_dpo((int) $call->user->id)) {
            throw new tool_exception('permission_denied', 'Only a privacy officer of the site can decide on data requests.');
        }
        $id = (int) $args['request_id'];
        $record = $DB->get_record('tool_dataprivacy_request', ['id' => $id]);
        $caller = (int) $call->user->id;
        if (!$record || (int) $record->userid === $caller || (int) $record->requestedby === $caller) {
            throw new tool_exception('not_found', 'No data request with this id that you can decide on was found.');
        }
        $request = new \tool_dataprivacy\data_request(0, $record);
        if ((int) $request->get('status') !== \tool_dataprivacy\api::DATAREQUEST_STATUS_AWAITING_APPROVAL) {
            throw new tool_exception('conflict', 'This data request is not awaiting approval.');
        }
        return $request;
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
     * Description of a request for a summary.
     *
     * @param \tool_dataprivacy\data_request $request Request.
     * @return string
     */
    public static function describe_request(\tool_dataprivacy\data_request $request): string {
        global $DB;
        $types = [
            \tool_dataprivacy\api::DATAREQUEST_TYPE_EXPORT => 'export of data',
            \tool_dataprivacy\api::DATAREQUEST_TYPE_DELETE => 'deletion of data',
        ];
        $user = $DB->get_record('user', ['id' => $request->get('userid')]);
        $name = $user ? people::name($user, \context_system::instance()) : 'a deleted user';
        return 'data request ' . (int) $request->get('id') . ' (' . ($types[(int) $request->get('type')] ?? 'other') . ' about '
            . $name . ', made on ' . userdate((int) $request->get('timecreated'), get_string('strftimedatetimeshort', 'langconfig'))
            . ')';
    }

    /**
     * Description of the change.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call context.
     * @return string|null
     */
    public function preview(array $args, call_context $call): ?string {
        $request = self::load_request($args, $call);
        return 'Reject ' . self::describe_request($request) . '. Currently awaiting approval; afterwards rejected, and the '
            . 'person is told by the site.';
    }

    /**
     * Applies the change with the privacy API of the core.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call context.
     * @return tool_result
     */
    public function execute(array $args, call_context $call): tool_result {
        $request = self::load_request($args, $call);
        require_capability('tool/dataprivacy:managedatarequests', \context_system::instance());
        \tool_dataprivacy\api::deny_data_request((int) $request->get('id'));
        return new tool_result(
            ['request_id' => (int) $request->get('id'), 'status' => 'rejected'],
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
