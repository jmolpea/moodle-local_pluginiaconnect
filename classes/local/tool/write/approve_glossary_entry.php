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
use local_pluginiaconnect\local\tool\report_helper;
use local_pluginiaconnect\local\tool\tool_definition;
use local_pluginiaconnect\local\tool\tool_exception;
use local_pluginiaconnect\local\tool\tool_requirement;
use local_pluginiaconnect\local\tool\tool_result;
use local_pluginiaconnect\local\tool\write_tool;

/**
 * Amendment 3, C.5: approves one glossary entry, or withdraws its approval (which hides it; nothing is deleted).
 *
 * Extended connection (D31). Always with approval on the site (encargo 1126-04: every new write). Needs
 * mod/glossary:approve in the activity, checked when the change is requested and again when it is applied. Does
 * what the approval page of the core does (mod/glossary/approve.php, the same in 4.5 and 5.3): the approved flag and
 * its date, the entry_approved or entry_disapproved event, the completion of the author and the concept cache. An entry
 * already in the requested state is refused as nothing to change.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class approve_glossary_entry extends write_tool {
    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'approve_glossary_entry';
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
            'Approve glossary entry',
            'Requests the approval of one glossary entry waiting for approval, or the withdrawal of its approval, '
                . "which hides it again without deleting it. Entries come from 'list_pending_entries'. Refused when "
                . 'the entry is already in that state.'
                . self::approval_text(),
            [
                'entry_id' => [
                    'type' => 'integer', 'minimum' => 1,
                    'description' => "Glossary entry, as returned by 'list_pending_entries'.",
                ],
                'approved' => ['type' => 'boolean', 'description' => 'True to approve the entry, false to withdraw approval.'],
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
            ['mod/glossary:approve'],
            true,
            tool_requirement::APPROVAL_APPROVAL
        );
    }

    /**
     * The glossary of the entry.
     *
     * @param array $args Validated arguments.
     * @return \context
     */
    public function resolve_context(array $args): \context {
        [, $cm] = self::plan($args);
        return \context_module::instance($cm->id);
    }

    /**
     * Loads the entry, its glossary and its activity.
     *
     * @param array $args Validated arguments.
     * @return array [entry, cm_info, course, glossary]
     */
    private static function plan(array $args): array {
        global $DB;
        $entry = $DB->get_record('glossary_entries', ['id' => (int) $args['entry_id']]);
        $glossary = $entry ? $DB->get_record('glossary', ['id' => $entry->glossaryid]) : null;
        $cm = $glossary ? get_coursemodule_from_instance('glossary', $glossary->id) : null;
        if (!$cm) {
            throw new tool_exception('not_found', self::ITEM_NOT_FOUND);
        }
        $course = self::course((int) $cm->course);
        $info = self::visible_activity($course, (int) $cm->id, 'Glossary');
        return [$entry, $info, $course, $glossary];
    }

    /**
     * Fails with 'not_found' unless the author of the entry is a participant the caller sees, as
     * approve_database_entry does (review 1126-04), and with 'conflict' when the entry is already in the requested
     * state (review 3), checked only once the entry is known to be visible.
     *
     * @param \stdClass $entry Glossary entry.
     * @param \cm_info $info Activity.
     * @param call_context $call Call context.
     * @param bool $approved Requested state.
     * @return void
     */
    private static function require_visible_author(\stdClass $entry, \cm_info $info, call_context $call, bool $approved): void {
        $authors = report_helper::activity_participants($info, $call->user, 'mod/glossary:write');
        if (!isset($authors[(int) $entry->userid])) {
            throw new tool_exception('not_found', self::ITEM_NOT_FOUND);
        }
        if ((bool) $entry->approved === $approved) {
            throw new tool_exception('conflict', 'This entry is already '
                . ($entry->approved ? 'approved' : 'waiting for approval') . ': nothing to change.');
        }
    }

    /**
     * Description of the change.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call context.
     * @return string|null
     */
    public function preview(array $args, call_context $call): ?string {
        [$entry, $info, $course] = self::plan($args);
        self::require_visible_author($entry, $info, $call, (bool) $args['approved']);
        return ($args['approved'] ? 'Approve' : 'Withdraw the approval of') . " the entry '" . self::label($entry->concept)
            . "' of the glossary '" . self::label($info->get_formatted_name()) . "' (Course: "
            . self::label(format_string($course->fullname, true, ['context' => \context_course::instance($course->id)]))
            . '). Currently ' . ($entry->approved ? 'approved' : 'waiting for approval') . '.'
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
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/glossary/lib.php');
        require_once($CFG->libdir . '/completionlib.php');
        [$entry, $info, $course, $glossary] = self::plan($args);
        self::require_visible_author($entry, $info, $call, (bool) $args['approved']);
        $context = \context_module::instance($info->id);
        require_capability('mod/glossary:approve', $context);
        $newstate = $args['approved'] ? 1 : 0;
        $changed = (int) $entry->approved !== $newstate;
        if ($changed) {
            $time = time();
            $DB->update_record('glossary_entries', (object) ['id' => $entry->id, 'approved' => $newstate,
                'timemodified' => $time]);
            $params = ['context' => $context, 'objectid' => $entry->id];
            $event = $newstate
                ? \mod_glossary\event\entry_approved::create($params)
                : \mod_glossary\event\entry_disapproved::create($params);
            $entry->approved = $newstate;
            $entry->timemodified = $time;
            $event->add_record_snapshot('glossary_entries', $entry);
            $event->trigger();
            $completion = new \completion_info($course);
            if ($completion->is_enabled($info) == COMPLETION_TRACKING_AUTOMATIC && $glossary->completionentries) {
                $completion->update_state($info, COMPLETION_COMPLETE, $entry->userid);
            }
            if ($entry->usedynalink) {
                \mod_glossary\local\concept_cache::reset_glossary($glossary);
            }
        }
        return new tool_result([
            'entry_id' => (int) $entry->id,
            'approved' => (bool) $newstate,
            'changed' => $changed,
            'url' => (new \moodle_url('/mod/glossary/view.php', ['id' => $info->id, 'mode' => 'approval']))->out(false),
        ], 1, null, 'glossary_entry', (int) $entry->id);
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
