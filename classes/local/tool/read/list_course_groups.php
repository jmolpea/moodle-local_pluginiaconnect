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

use local_pluginiaconnect\local\policy\profile;
use local_pluginiaconnect\local\tool\base_tool;
use local_pluginiaconnect\local\tool\call_context;
use local_pluginiaconnect\local\tool\people;
use local_pluginiaconnect\local\tool\tool_definition;
use local_pluginiaconnect\local\tool\tool_exception;
use local_pluginiaconnect\local\tool\tool_requirement;
use local_pluginiaconnect\local\tool\tool_result;

/**
 * Amendment 3, C.3.19: groups and groupings of a course, and the members of one group on request.
 *
 * With moodle/course:managegroups or moodle/site:accessallgroups the teacher sees every group; without them, only
 * the groups they belong to. The visibility of each group applies as in core (groups_get_all_groups()); members are
 * listed only where the group shows them to the caller (visibility "all" or "members", or the right to see hidden
 * groups). Only enrolled members are listed or counted; suspended ones only with moodle/course:viewsuspendedusers.
 * Members count for the exposure budget.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class list_course_groups extends base_tool {
    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'list_course_groups';
    }

    /**
     * Tool definition.
     *
     * @return tool_definition
     */
    public static function definition(): tool_definition {
        return new tool_definition(
            self::name(),
            'List course groups',
            'Lists the groups and groupings of a course with the number of members of each group, as the signed-in '
                . 'teacher may see them: every group for those who manage groups or see all groups, otherwise only '
                . 'their own groups. With group_id it returns instead the members of that group, page by page, when '
                . 'the group shows its members to the teacher.',
            [
                'course_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Course id.'],
                'group_id' => [
                    'type' => 'integer', 'minimum' => 1,
                    'description' => 'Identifier of one group of the course, to list its members.',
                ],
            ] + self::paging_properties(),
            ['course_id'],
            [
                'type' => 'object',
                'properties' => [
                    'course_id' => ['type' => 'integer'],
                    'group_mode' => ['type' => 'string', 'enum' => ['none', 'separate', 'visible']],
                    'groups' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'group_id' => ['type' => 'integer'],
                                'name' => ['type' => 'string'],
                                'member_count' => ['type' => ['integer', 'null']],
                                'grouping_ids' => ['type' => 'array', 'items' => ['type' => 'integer']],
                            ],
                        ],
                    ],
                    'groupings' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'grouping_id' => ['type' => 'integer'],
                                'name' => ['type' => 'string'],
                            ],
                        ],
                    ],
                    'members' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'user_id' => ['type' => 'integer'],
                                'full_name' => ['type' => 'string'],
                            ],
                        ],
                    ],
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
        return new tool_requirement(profile::TEACHER, 'participants.read');
    }

    /**
     * Members are other users.
     *
     * @return bool
     */
    public static function returns_third_party_data(): bool {
        return true;
    }

    /**
     * The tool acts on one course.
     *
     * @param array $args Validated arguments.
     * @return \context
     */
    public function resolve_context(array $args): \context {
        return \context_course::instance(self::course((int) $args['course_id'])->id);
    }

    /**
     * Whether the members of a group are shown to the caller.
     *
     * @param \stdClass $group Group record.
     * @param \context $context Course context.
     * @param \stdClass $caller User the call runs as.
     * @return bool
     */
    private static function members_visible(\stdClass $group, \context $context, \stdClass $caller): bool {
        $visibility = (int) ($group->visibility ?? GROUPS_VISIBILITY_ALL);
        if ($visibility === GROUPS_VISIBILITY_ALL || has_capability('moodle/course:viewhiddengroups', $context, $caller)) {
            return true;
        }
        return $visibility === GROUPS_VISIBILITY_MEMBERS && groups_is_member($group->id, $caller->id);
    }

    /**
     * Runs the tool.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call data.
     * @return tool_result
     */
    public function execute(array $args, call_context $call): tool_result {
        $course = self::course((int) $args['course_id']);
        $context = \context_course::instance($course->id);
        $all = has_any_capability(['moodle/course:managegroups', 'moodle/site:accessallgroups'], $context, $call->user);
        if (!$all && !has_capability('moodle/course:viewparticipants', $context, $call->user)) {
            throw new tool_exception('permission_denied', 'You do not have permission to do this here.');
        }
        $groups = groups_get_all_groups($course->id, $all ? 0 : $call->user->id);
        $modes = [NOGROUPS => 'none', SEPARATEGROUPS => 'separate', VISIBLEGROUPS => 'visible'];
        $data = [
            'course_id' => (int) $course->id,
            'group_mode' => $modes[(int) $course->groupmode] ?? 'none',
            'url' => (new \moodle_url('/group/index.php', ['id' => $course->id]))->out(false),
        ];
        // Core's groups_get_members() does not look at enrolments: members count only while enrolled, and suspended ones only
        // for who sees suspended users (the rule of people::visible_enrolled()). Groups are not narrowed here: which
        // groups the caller sees is decided above.
        $onlyactive = !has_capability('moodle/course:viewsuspendedusers', $context, $call->user);
        $enrolled = get_enrolled_users($context, '', 0, 'u.id', null, 0, 0, $onlyactive);
        if (isset($args['group_id'])) {
            $group = $groups[(int) $args['group_id']] ?? null;
            if (!$group || !self::members_visible($group, $context, $call->user)) {
                throw new tool_exception('not_found', self::ITEM_NOT_FOUND);
            }
            $members = [];
            $users = array_intersect_key(groups_get_members($group->id, 'u.*', 'u.lastname, u.firstname, u.id'), $enrolled);
            foreach ($users as $user) {
                $members[] = ['user_id' => (int) $user->id, 'full_name' => people::name($user, $context)];
            }
            [$page, $next] = self::page($members, $args);
            $result = new tool_result($data + ['members' => $page], count($page), $next);
            $result->thirdparty = count(array_filter($page, static fn($m) => $m['user_id'] !== (int) $call->user->id));
            return $result;
        }
        $groupings = $all ? groups_get_all_groupings($course->id) : [];
        $ingrouping = [];
        foreach ($groupings as $grouping) {
            foreach (groups_get_all_groups($course->id, 0, $grouping->id, 'g.id') as $member) {
                $ingrouping[(int) $member->id][] = (int) $grouping->id;
            }
        }
        $list = [];
        foreach ($groups as $group) {
            $list[] = [
                'group_id' => (int) $group->id,
                'name' => self::label(format_string($group->name, true, ['context' => $context])),
                'member_count' => self::members_visible($group, $context, $call->user)
                    ? count(array_intersect_key(groups_get_members($group->id, 'u.id'), $enrolled)) : null,
                'grouping_ids' => $ingrouping[(int) $group->id] ?? [],
            ];
        }
        [$page, $next] = self::page($list, $args);
        $data['groups'] = $page;
        $data['groupings'] = array_values(array_map(fn($g) => [
            'grouping_id' => (int) $g->id,
            'name' => self::label(format_string($g->name, true, ['context' => $context])),
        ], $groupings));
        return new tool_result($data, count($page), $next);
    }

    /**
     * Output fields.
     *
     * @param string $profile Profile of the token.
     * @return array
     */
    public static function output_fields(string $profile): array {
        if (!profile::at_least($profile, profile::TEACHER)) {
            return [];
        }
        return ['course_id', 'group_mode', 'url',
            'groups' => ['*' => ['group_id', 'name', 'member_count', 'grouping_ids']],
            'groupings' => ['*' => ['grouping_id', 'name']],
            'members' => ['*' => ['user_id', 'full_name']]];
    }
}
