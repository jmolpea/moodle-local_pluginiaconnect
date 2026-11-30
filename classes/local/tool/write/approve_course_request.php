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

use local_pluginiaconnect\local\policy\context_filter;
use local_pluginiaconnect\local\policy\profile;
use local_pluginiaconnect\local\tool\call_context;
use local_pluginiaconnect\local\tool\people;
use local_pluginiaconnect\local\tool\tool_definition;
use local_pluginiaconnect\local\tool\tool_exception;
use local_pluginiaconnect\local\tool\tool_requirement;
use local_pluginiaconnect\local\tool\tool_result;
use local_pluginiaconnect\local\tool\write_tool;

/**
 * Amendment 3, C.5 and decision 8 of Julio: approves one course request; the new course is always hidden.
 *
 * Extended connection (D31), scope manage.write, manager profile. Always with approval on the site. Needs
 * moodle/site:approvecourse where the course will be created (course_request::can_approve() of the core, checked as
 * the user). Refused when the request is the user's own (it would give the user a role) and when the role the core
 * gives the requester in the new course ($CFG->creatornewroleid) is not a teacher or student role. The course is
 * created by course_request::approve() of the core and hidden in the same transaction, whatever the default
 * visibility of new courses. The core deletes the request when it approves it and notifies the requester: that is the
 * action of Moodle itself and the summary says so.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class approve_course_request extends write_tool {
    /** @var string[] Role archetypes the requester may get in the new course. */
    private const ARCHETYPES = ['editingteacher', 'teacher', 'student'];

    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'approve_course_request';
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
            'Approve course request',
            'Requests approving one pending course request. The new course is always created hidden, the requester is '
                . 'notified and, as the site does when it approves, the request itself is removed.'
                . self::approval_text(),
            [
                'request_id' => [
                    'type' => 'integer', 'minimum' => 1,
                    'description' => "Course request, as returned by 'list_course_requests'.",
                ],
            ] + self::control_properties(false),
            ['request_id'],
            self::result_schema([
                'request_id' => ['type' => 'integer'],
                'course_id' => ['type' => 'integer'],
                'visible' => ['type' => 'boolean'],
                'url' => ['type' => 'string', 'format' => 'uri'],
            ]),
            false,
            true,
            true
        );
    }

    /**
     * Requirements: the capability is checked in the category of the request by the tool.
     *
     * @return tool_requirement
     */
    public static function requirement(): tool_requirement {
        return new tool_requirement(profile::MANAGER, 'manage.write', [], true, tool_requirement::APPROVAL_APPROVAL);
    }

    /**
     * The summary names the requester.
     *
     * @param array $args Arguments of the change.
     * @return int
     */
    public static function preview_exposure(array $args): int {
        return 1;
    }

    /**
     * The category the course would be created in; the capability is checked there by the rule of the core.
     *
     * @param array $args Validated arguments.
     * @return \context
     */
    public function resolve_context(array $args): \context {
        $request = self::load((int) $args['request_id']);
        // Missing, out of the scope of the connector or not approvable by the user: the same answer (review 1127, M4).
        if (!$request || !context_filter::is_category_allowed((int) $request->get_category()->id) || !$request->can_approve()) {
            throw new tool_exception('not_found', 'No pending course request with this id that you can approve was found.');
        }
        return $request->get_category()->get_context();
    }

    /**
     * Loads the request as the core does.
     *
     * @param int $id Request id.
     * @return \stdClass|object|null
     */
    private static function load(int $id) {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/course/lib.php');
        if (!$DB->record_exists('course_request', ['id' => $id])) {
            return null;
        }
        return class_exists('\core_course\course_request') ? new \core_course\course_request($id) : new \course_request($id);
    }

    /**
     * Checks the request.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call context.
     * @return array [request object, request record, requester, category]
     */
    private static function plan(array $args, call_context $call): array {
        global $CFG, $DB;
        $missing = new tool_exception('not_found', 'No pending course request with this id that you can approve was found.');
        $request = self::load((int) $args['request_id']);
        if (!$request) {
            throw $missing;
        }
        $record = $DB->get_record('course_request', ['id' => (int) $args['request_id']], '*', MUST_EXIST);
        $category = $request->get_category();
        if (!$request->can_approve() || !context_filter::is_category_allowed((int) $category->id)) {
            throw $missing;
        }
        $requester = $DB->get_record('user', ['id' => (int) $record->requester, 'deleted' => 0]);
        if (!$requester || (int) $requester->id === (int) $call->user->id) {
            throw $missing;
        }
        if (!empty($CFG->creatornewroleid)) {
            $archetype = (string) $DB->get_field('role', 'archetype', ['id' => (int) $CFG->creatornewroleid]);
            if (!in_array($archetype, self::ARCHETYPES, true)) {
                throw new tool_exception('permission_denied', 'On this site the requester of a course gets a role other than '
                    . 'teacher or student in it: approve the request on the site.');
            }
        }
        return [$request, $record, $requester, $category];
    }

    /**
     * Description of the change.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call context.
     * @return string|null
     */
    public function preview(array $args, call_context $call): ?string {
        global $CFG, $DB;
        [, $record, $requester, $category] = self::plan($args, $call);
        $text = "Approve the request of " . people::name($requester, \context_system::instance()) . " for the course '"
            . self::caller_text((string) $record->fullname, 254) . "' (proposed short name '"
            . self::caller_text((string) $record->shortname, 255) . "') in the category '"
            . self::label($category->get_formatted_name()) . "'. The course will be created hidden, whatever the "
            . 'default of the site.';
        if (!empty($CFG->creatornewroleid)) {
            $role = $DB->get_record('role', ['id' => (int) $CFG->creatornewroleid]);
            if ($role) {
                $text .= " The requester will be enrolled in it with the role '"
                    . self::label(role_get_name($role, \context_system::instance())) . "'.";
            }
        }
        return $text . ' The requester is notified, and Moodle deletes the request once it is approved (that is how '
            . 'the site approves requests; nothing else is removed).';
    }

    /**
     * Approves the request through the core and hides the new course in the same transaction.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call context.
     * @return tool_result
     */
    public function execute(array $args, call_context $call): tool_result {
        global $DB;
        [$request, $record] = self::plan($args, $call);
        $transaction = $DB->start_delegated_transaction();
        $courseid = (int) $request->approve();
        course_change_visibility($courseid, false);
        $transaction->allow_commit();
        return new tool_result([
            'request_id' => (int) $record->id,
            'course_id' => $courseid,
            'visible' => (bool) $DB->get_field('course', 'visible', ['id' => $courseid]),
            'url' => (new \moodle_url('/course/view.php', ['id' => $courseid]))->out(false),
        ], 1, null, 'course', $courseid);
    }

    /**
     * Output fields.
     *
     * @param string $profile Profile.
     * @return array
     */
    public static function output_fields(string $profile): array {
        return ['request_id', 'course_id', 'visible', 'url'];
    }
}
