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
use local_pluginiaconnect\local\tool\tool_definition;
use local_pluginiaconnect\local\tool\tool_requirement;
use local_pluginiaconnect\local\tool\tool_result;

/**
 * Tool 62: forums of a course.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class list_course_forums extends base_tool {
    /** @var string[] Forum types as stored. */
    public const TYPES = ['news', 'social', 'general', 'eachuser', 'single', 'qanda', 'blog'];

    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'list_course_forums';
    }

    /**
     * Tool definition.
     *
     * @return tool_definition
     */
    public static function definition(): tool_definition {
        return new tool_definition(
            self::name(),
            'List course forums',
            'Returns the forums of one course of the signed-in user that they can read: name, type, number of '
                . 'discussions they can see, date of the last post and whether the user may start a discussion there. '
                . 'Use it to find the forum to read or post in; the forum identifier is the one the other forum tools take.',
            [
                'course_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Identifier of the course.'],
            ],
            ['course_id'],
            [
                'type' => 'object',
                'properties' => [
                    'course_id' => ['type' => 'integer'],
                    'forums' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'forum_id' => ['type' => 'integer'],
                                'name' => ['type' => 'string'],
                                'type' => ['type' => 'string', 'enum' => self::TYPES],
                                'discussions' => ['type' => 'integer'],
                                'last_post_at' => ['type' => ['string', 'null'], 'format' => 'date-time'],
                                'can_start_discussion' => ['type' => 'boolean'],
                                'url' => ['type' => 'string', 'format' => 'uri'],
                            ],
                        ],
                    ],
                ],
            ]
        );
    }

    /**
     * Requirements. Reading each forum is checked forum by forum.
     *
     * @return tool_requirement
     */
    public static function requirement(): tool_requirement {
        return new tool_requirement(profile::STUDENT, 'forums.read');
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
     * Runs the tool.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call data.
     * @return tool_result
     */
    public function execute(array $args, call_context $call): tool_result {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/forum/lib.php');
        $course = self::course((int) $args['course_id']);
        $forums = [];
        foreach (get_fast_modinfo($course)->get_instances_of('forum') as $cm) {
            $context = \context_module::instance($cm->id);
            if (!$cm->uservisible || !has_capability('mod/forum:viewdiscussion', $context, $call->user)) {
                continue;
            }
            $forum = $DB->get_record('forum', ['id' => $cm->instance], '*', MUST_EXIST);
            // The counts follow forum_get_discussions_count() of core: separate groups without access to all groups
            // count the user's groups and "all participants", and timed discussions count only while shown.
            $where = 'forum = :forum';
            $params = ['forum' => $forum->id];
            if (
                groups_get_activity_groupmode($cm, $course) == SEPARATEGROUPS
                && !has_capability('moodle/site:accessallgroups', $context, $call->user)
            ) {
                $groups = array_keys(groups_get_all_groups($course->id, $call->user->id, $cm->groupingid, 'g.id'));
                [$in, $gparams] = $DB->get_in_or_equal(array_merge([-1], array_map('intval', $groups)), SQL_PARAMS_NAMED, 'g');
                $where .= " AND groupid {$in}";
                $params += $gparams;
            }
            if (!empty($CFG->forum_enabletimedposts) && !has_capability('mod/forum:viewhiddentimedposts', $context, $call->user)) {
                $where .= ' AND ((timestart <= :now1 AND (timeend = 0 OR timeend > :now2)) OR userid = :me)';
                $params += ['now1' => time(), 'now2' => time(), 'me' => (int) $call->user->id];
            }
            $stats = $DB->get_record_sql(
                "SELECT COUNT(1) AS discussions, MAX(timemodified) AS lastpost FROM {forum_discussions} WHERE {$where}",
                $params
            );
            $forums[] = [
                'forum_id' => (int) $cm->id,
                'name' => self::label($cm->get_formatted_name()),
                'type' => in_array($forum->type, self::TYPES, true) ? (string) $forum->type : 'general',
                'discussions' => (int) $stats->discussions,
                'last_post_at' => self::iso($stats->lastpost ? (int) $stats->lastpost : null),
                'can_start_discussion' => $forum->type !== 'single'
                    && self::can_start_discussion($forum, $cm, $course, $context, $call),
                'url' => (new \moodle_url('/mod/forum/view.php', ['id' => $cm->id]))->out(false),
            ];
        }
        return new tool_result(
            ['course_id' => (int) $course->id, 'forums' => $forums],
            count($forums),
            null,
            'course',
            (int) $course->id
        );
    }

    /**
     * Whether the user may start a discussion in a forum, without the web session.
     *
     * forum_user_can_post_discussion() called without a group reads the group chosen in the session of the browser
     * (groups_get_activity_group()), which a call of the connector does not have. The group is passed explicitly
     * instead: without groups, or with access to all groups, the answer of the core for no group; otherwise, true
     * when the user may start one in at least one of their groups of the activity.
     *
     * @param \stdClass $forum Forum record.
     * @param \cm_info $cm Course module.
     * @param \stdClass $course Course record.
     * @param \context_module $context Context of the forum.
     * @param call_context $call Call data.
     * @return bool
     */
    private static function can_start_discussion(
        \stdClass $forum,
        \cm_info $cm,
        \stdClass $course,
        \context_module $context,
        call_context $call
    ): bool {
        if (
            !groups_get_activity_groupmode($cm, $course)
            || has_capability('moodle/site:accessallgroups', $context, $call->user)
        ) {
            return forum_user_can_post_discussion($forum, 0, -1, $cm, $context);
        }
        foreach (array_keys(groups_get_all_groups($course->id, $call->user->id, $cm->groupingid, 'g.id')) as $groupid) {
            if (forum_user_can_post_discussion($forum, (int) $groupid, -1, $cm, $context)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Output fields.
     *
     * @param string $profile Profile of the token.
     * @return array
     */
    public static function output_fields(string $profile): array {
        return ['course_id', 'forums' => ['*' => [
            'forum_id', 'name', 'type', 'discussions', 'last_post_at', 'can_start_discussion', 'url',
        ]]];
    }
}
