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
use local_pluginiaconnect\local\tool\report_helper;
use local_pluginiaconnect\local\tool\tool_definition;
use local_pluginiaconnect\local\tool\tool_exception;
use local_pluginiaconnect\local\tool\tool_requirement;
use local_pluginiaconnect\local\tool\tool_result;
use local_pluginiaconnect\local\tool\write_tool;

/**
 * Amendment 3, C.5: approves one database record, or withdraws its approval (which hides it; nothing is deleted).
 *
 * Extended connection (D31). Always with approval on the site (encargo 1126-04: every new write). Needs
 * mod/data:approve in the activity, checked when the change is requested and again when it is applied, and only for
 * records of participants the caller sees (separate groups apply, as in list_pending_entries). Refused while the
 * database is closed for the caller (data_require_time_available() of the core: not open yet or already closed, unless
 * the caller holds mod/data:manageentries) and when the record is already in the requested state. The summary names
 * the author and the date of the record. Applied through the core external function mod_data_approve_entry, which also
 * checks that the database is open.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class approve_database_entry extends write_tool {
    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'approve_database_entry';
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
            'Approve database entry',
            'Requests the approval of one database record waiting for approval, or the withdrawal of its approval, '
                . "which hides it again without deleting it. Records come from 'list_pending_entries'. Refused while "
                . 'the database is closed for the signed-in user and when the record is already in that state.'
                . self::approval_text(),
            [
                'entry_id' => [
                    'type' => 'integer', 'minimum' => 1,
                    'description' => "Database record, as returned by 'list_pending_entries'.",
                ],
                'approved' => ['type' => 'boolean', 'description' => 'True to approve the record, false to withdraw approval.'],
            ] + self::control_properties(false),
            ['entry_id', 'approved'],
            self::result_schema([
                'entry_id' => ['type' => 'integer'],
                'approved' => ['type' => 'boolean'],
                'changed' => ['type' => 'boolean'],
                'url' => ['type' => 'string', 'format' => 'uri'],
            ]),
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
            profile::TEACHER,
            'content.write',
            ['mod/data:approve'],
            true,
            tool_requirement::APPROVAL_APPROVAL
        );
    }

    /**
     * The summary names the author of the record.
     *
     * @param array $args Arguments of the change.
     * @return int
     */
    public static function preview_exposure(array $args): int {
        return 1;
    }

    /**
     * The database of the record.
     *
     * @param array $args Validated arguments.
     * @return \context
     */
    public function resolve_context(array $args): \context {
        global $DB;
        $record = $DB->get_record('data_records', ['id' => (int) $args['entry_id']], 'id, dataid');
        $cm = $record ? get_coursemodule_from_instance('data', $record->dataid) : null;
        if (!$cm) {
            throw new tool_exception('not_found', self::ITEM_NOT_FOUND);
        }
        self::course((int) $cm->course);
        return \context_module::instance($cm->id);
    }

    /**
     * Loads the record and its activity, and checks the caller sees its author, the database is open for the caller and
     * the record is not already in the requested state.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call context.
     * @return array [record, cm_info, course, author]
     */
    private static function plan(array $args, call_context $call): array {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/data/locallib.php');
        $record = $DB->get_record(
            'data_records',
            ['id' => (int) $args['entry_id']],
            'id, dataid, userid, approved, timecreated'
        );
        $cm = $record ? get_coursemodule_from_instance('data', $record->dataid) : null;
        if (!$cm) {
            throw new tool_exception('not_found', self::ITEM_NOT_FOUND);
        }
        $course = self::course((int) $cm->course);
        $info = self::visible_activity($course, (int) $cm->id, 'Database');
        $authors = report_helper::activity_participants($info, $call->user, 'mod/data:writeentry');
        if (!isset($authors[(int) $record->userid])) {
            throw new tool_exception('not_found', self::ITEM_NOT_FOUND);
        }
        // The check of mod_data_approve_entry (data_require_time_available()), made before the request (review 3).
        $context = \context_module::instance($info->id);
        $database = $DB->get_record('data', ['id' => $record->dataid], '*', MUST_EXIST);
        [$available] = data_get_time_availability_status(
            $database,
            has_capability('mod/data:manageentries', $context, $call->user),
            $context
        );
        if (!$available) {
            throw new tool_exception('conflict', 'This database is closed: its records cannot be approved now.');
        }
        if ((bool) $record->approved === (bool) $args['approved']) {
            throw new tool_exception('conflict', 'This record is already '
                . ($record->approved ? 'approved' : 'waiting for approval') . ': nothing to change.');
        }
        return [$record, $info, $course, $authors[(int) $record->userid]];
    }

    /**
     * Description of the change.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call context.
     * @return string|null
     */
    public function preview(array $args, call_context $call): ?string {
        [$record, $info, $course, $author] = self::plan($args, $call);
        return ($args['approved'] ? 'Approve' : 'Withdraw the approval of') . " the record of '"
            . self::label(people::name($author, \context_module::instance($info->id))) . "' added on "
            . self::shown_date((int) $record->timecreated) . " (record {$record->id}) in the database '"
            . self::label($info->get_formatted_name()) . "' (Course: "
            . self::label(format_string($course->fullname, true, ['context' => \context_course::instance($course->id)]))
            . '). Currently ' . ($record->approved ? 'approved' : 'waiting for approval') . '.'
            . ($args['approved'] ? '' : ' Students will no longer see it; nothing is deleted.');
    }

    /**
     * Applies the change.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call context.
     * @return tool_result
     */
    public function execute(array $args, call_context $call): tool_result {
        [$record, $info] = self::plan($args, $call);
        require_capability('mod/data:approve', \context_module::instance($info->id));
        $newstate = (bool) $args['approved'];
        self::call_core_function('mod_data_approve_entry', ['entryid' => (int) $record->id, 'approve' => $newstate]);
        return new tool_result([
            'entry_id' => (int) $record->id,
            'approved' => $newstate,
            'changed' => true,
            'url' => (new \moodle_url('/mod/data/view.php', ['d' => $info->instance, 'rid' => $record->id]))->out(false),
        ], 1, null, 'data_record', (int) $record->id);
    }

    /**
     * Output fields.
     *
     * @param string $profile Profile.
     * @return array
     */
    public static function output_fields(string $profile): array {
        return ['entry_id', 'approved', 'changed', 'url'];
    }
}
