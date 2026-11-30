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
use local_pluginiaconnect\local\tool\learner_target;
use local_pluginiaconnect\local\tool\tool_definition;
use local_pluginiaconnect\local\tool\tool_exception;
use local_pluginiaconnect\local\tool\tool_requirement;
use local_pluginiaconnect\local\tool\tool_result;
use local_pluginiaconnect\local\tool\write_tool;

/**
 * Amendment 3, C.5: adds one enrolled student to one group of the same course.
 *
 * Extended connection (D31), scope groups.write. Always with approval on the site. Needs moodle/course:managegroups in
 * the course of the group, checked when it is requested and again when it is applied. The person must be a student of
 * the course that the caller sees (groups applied), never the caller and never an administrator. Membership managed by
 * a plugin is not touched. A student who is already a member is refused as nothing to change. Additive: it never
 * removes anyone from a group.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class add_group_member extends write_tool {
    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'add_group_member';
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
            'Add group member',
            "Requests adding one enrolled student to one group of the course, as returned by 'list_course_groups'. "
                . 'Refused when the student is already a member. It never removes anyone from a group.'
                . self::approval_text(),
            [
                'group_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Group.'],
                'user_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Student enrolled in the course.'],
            ] + self::control_properties(false),
            ['group_id', 'user_id'],
            self::result_schema([
                'group_id' => ['type' => 'integer'],
                'user_id' => ['type' => 'integer'],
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
            'groups.write',
            ['moodle/course:managegroups'],
            true,
            tool_requirement::APPROVAL_APPROVAL
        );
    }

    /**
     * The course of the group.
     *
     * @param array $args Validated arguments.
     * @return \context
     */
    public function resolve_context(array $args): \context {
        [$group] = self::plan($args);
        return \context_course::instance((int) $group->courseid);
    }

    /**
     * Loads the group and its course.
     *
     * @param array $args Validated arguments.
     * @return array [group, course]
     */
    private static function plan(array $args): array {
        $group = groups_get_group((int) $args['group_id']);
        if (!$group) {
            throw new tool_exception('not_found', self::ITEM_NOT_FOUND);
        }
        return [$group, self::course((int) $group->courseid)];
    }

    /**
     * Fails with 'conflict' when the student is already a member: a request that changes nothing is not made (review 3).
     *
     * @param \stdClass $group Group.
     * @param \stdClass $user Student.
     * @return void
     */
    private static function require_change(\stdClass $group, \stdClass $user): void {
        if (groups_is_member($group->id, $user->id)) {
            throw new tool_exception('conflict', 'This student is already a member of the group: nothing to change.');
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
        [$group, $course] = self::plan($args);
        $user = learner_target::learner($course, (int) $args['user_id'], $call->user);
        self::require_change($group, $user);
        return "Add '" . self::label(learner_target::name($user, $course)) . "' to the group '"
            . self::label(format_string($group->name, true, ['context' => \context_course::instance($course->id)]))
            . "' of the course '"
            . self::label(format_string($course->fullname, true, ['context' => \context_course::instance($course->id)]))
            . "'. Currently not a member."
            . ' In separate groups, the student will see the work of this group.';
    }

    /**
     * Applies the change.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call context.
     * @return tool_result
     */
    public function execute(array $args, call_context $call): tool_result {
        global $CFG;
        require_once($CFG->dirroot . '/group/lib.php');
        [$group, $course] = self::plan($args);
        require_capability('moodle/course:managegroups', \context_course::instance($course->id));
        $user = learner_target::learner($course, (int) $args['user_id'], $call->user);
        self::require_change($group, $user);
        if (!groups_add_member($group, $user)) {
            throw new tool_exception('conflict', 'The site did not add the student to the group.');
        }
        return new tool_result([
            'group_id' => (int) $group->id,
            'user_id' => (int) $user->id,
            'changed' => true,
            'url' => (new \moodle_url('/group/members.php', ['group' => $group->id]))->out(false),
        ], 1, null, 'group', (int) $group->id);
    }

    /**
     * Output fields.
     *
     * @param string $profile Profile.
     * @return array
     */
    public static function output_fields(string $profile): array {
        return ['group_id', 'user_id', 'changed', 'url'];
    }
}
