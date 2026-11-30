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
use local_pluginiaconnect\local\tool\tool_definition;
use local_pluginiaconnect\local\tool\tool_exception;
use local_pluginiaconnect\local\tool\tool_requirement;
use local_pluginiaconnect\local\tool\tool_result;
use local_pluginiaconnect\local\tool\write_tool;

/**
 * Amendment 3, C.5: adds one group to one grouping of the same course.
 *
 * Extended connection (D31), scope groups.write. Always with approval on the site. Needs moodle/course:managegroups in
 * the course, checked when it is requested and again when it is applied. The group and the grouping must belong to
 * the same course, which groups_assign_grouping() of the core does not check. A group already in the grouping is
 * refused as nothing to change. Additive: it never removes a group.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class assign_group_to_grouping extends write_tool {
    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'assign_group_to_grouping';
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
            'Assign group to grouping',
            'Requests adding one group to one grouping of the same course, both as returned by '
                . "'list_course_groups'. Refused when the group is already in it. It never removes a group from a "
                . 'grouping.'
                . self::approval_text(),
            [
                'group_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Group.'],
                'grouping_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Grouping of the same course.'],
            ] + self::control_properties(false),
            ['group_id', 'grouping_id'],
            self::result_schema([
                'group_id' => ['type' => 'integer'],
                'grouping_id' => ['type' => 'integer'],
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
        [, , $course] = self::plan($args);
        return \context_course::instance((int) $course->id);
    }

    /**
     * Loads the group, the grouping and their course; both must be of the same course.
     *
     * @param array $args Validated arguments.
     * @return array [group, grouping, course]
     */
    private static function plan(array $args): array {
        $group = groups_get_group((int) $args['group_id']);
        $grouping = groups_get_grouping((int) $args['grouping_id']);
        if (!$group || !$grouping || (int) $group->courseid !== (int) $grouping->courseid) {
            throw new tool_exception('not_found', self::ITEM_NOT_FOUND);
        }
        return [$group, $grouping, self::course((int) $group->courseid)];
    }

    /**
     * Whether the group is already in the grouping.
     *
     * @param \stdClass $group Group.
     * @param \stdClass $grouping Grouping.
     * @return bool
     */
    private static function assigned(\stdClass $group, \stdClass $grouping): bool {
        global $DB;
        return $DB->record_exists('groupings_groups', ['groupingid' => $grouping->id, 'groupid' => $group->id]);
    }

    /**
     * Fails with 'conflict' when the group is already in the grouping: a request that changes nothing is not made
     * (review 3).
     *
     * @param \stdClass $group Group.
     * @param \stdClass $grouping Grouping.
     * @return void
     */
    private static function require_change(\stdClass $group, \stdClass $grouping): void {
        if (self::assigned($group, $grouping)) {
            throw new tool_exception('conflict', 'This group is already in the grouping: nothing to change.');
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
        [$group, $grouping, $course] = self::plan($args);
        self::require_change($group, $grouping);
        $context = \context_course::instance($course->id);
        return "Add the group '" . self::label(format_string($group->name, true, ['context' => $context]))
            . "' to the grouping '" . self::label(format_string($grouping->name, true, ['context' => $context]))
            . "' of the course '" . self::label(format_string($course->fullname, true, ['context' => $context])) . "'. "
            . 'Currently not in it.'
            . ' Activities restricted to the grouping will be open to the members of the group.';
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
        [$group, $grouping, $course] = self::plan($args);
        require_capability('moodle/course:managegroups', \context_course::instance($course->id));
        self::require_change($group, $grouping);
        groups_assign_grouping((int) $grouping->id, (int) $group->id);
        return new tool_result([
            'group_id' => (int) $group->id,
            'grouping_id' => (int) $grouping->id,
            'changed' => true,
            'url' => (new \moodle_url('/group/assign.php', ['id' => $grouping->id]))->out(false),
        ], 1, null, 'grouping', (int) $grouping->id);
    }

    /**
     * Output fields.
     *
     * @param string $profile Profile.
     * @return array
     */
    public static function output_fields(string $profile): array {
        return ['group_id', 'grouping_id', 'changed', 'url'];
    }
}
