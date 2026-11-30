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
 * Amendment 3, C.4: badges of a course and who holds them.
 *
 * Extended connection (D31). Needs moodle/badges:viewawarded in the course and badges switched on for the site and for
 * courses. Without a badge: the active badges of the course with how many of the participants the caller sees hold
 * each. With a badge: its holders, page by page, only among the participants the caller sees (separate groups apply);
 * each holder counts for the exposure budget. Descriptions in plain text.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class list_course_badges extends base_tool {
    /** @var int[] Badge statuses that can be awarded (BADGE_STATUS_ACTIVE and BADGE_STATUS_ACTIVE_LOCKED). */
    private const ACTIVE = [1, 3];

    /** @var int Badge type of a course badge (BADGE_TYPE_COURSE). */
    private const TYPE_COURSE = 2;

    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'list_course_badges';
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
            'List course badges',
            'Lists the active badges of a course with how many participants hold each. With badge_id, lists who holds '
                . 'that badge and when it was issued, page by page. For a teacher who may see awarded badges; separate '
                . 'groups apply.',
            [
                'course_id' => [
                    'type' => 'integer', 'minimum' => 1,
                    'description' => "Course identifier, as returned by 'list_my_courses'.",
                ],
                'badge_id' => [
                    'type' => 'integer', 'minimum' => 1,
                    'description' => 'Optional: list the holders of this badge of the course.',
                ],
            ] + self::paging_properties(),
            ['course_id'],
            [
                'type' => 'object',
                'properties' => [
                    'badges' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'badge_id' => ['type' => 'integer'],
                                'name' => ['type' => 'string'],
                                'description' => ['type' => 'string'],
                                'holders' => ['type' => 'integer'],
                            ],
                        ],
                    ],
                    'holders' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'user_id' => ['type' => 'integer'],
                                'full_name' => ['type' => 'string'],
                                'issued' => ['type' => ['string', 'null'], 'format' => 'date-time'],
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
        return new tool_requirement(profile::TEACHER, 'reports.read', ['moodle/badges:viewawarded']);
    }

    /**
     * Holders are other users.
     *
     * @return bool
     */
    public static function returns_third_party_data(): bool {
        return true;
    }

    /**
     * The course the call is about.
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
        $course = self::course((int) $args['course_id']);
        $context = \context_course::instance($course->id);
        if (empty($CFG->enablebadges) || empty($CFG->badges_allowcoursebadges)) {
            throw new tool_exception('conflict', 'Course badges are switched off on this site.');
        }
        if (!has_capability('moodle/badges:viewawarded', $context, $call->user)) {
            throw new tool_exception('permission_denied', 'You do not have permission to do this here.');
        }
        [$in, $params] = $DB->get_in_or_equal(self::ACTIVE, SQL_PARAMS_NAMED, 's');
        $badges = $DB->get_records_select(
            'badge',
            "courseid = :course AND type = :type AND status {$in}",
            $params + ['course' => (int) $course->id, 'type' => self::TYPE_COURSE],
            'name, id',
            'id, name, description'
        );
        $visible = people::visible_enrolled($course, $context, $call->user);
        $url = (new \moodle_url('/badges/index.php', ['type' => self::TYPE_COURSE, 'id' => $course->id]))->out(false);
        if (isset($args['badge_id'])) {
            $badge = $badges[(int) $args['badge_id']] ?? null;
            if ($badge === null) {
                throw new tool_exception('not_found', self::ITEM_NOT_FOUND);
            }
            $issued = $DB->get_records_menu('badge_issued', ['badgeid' => $badge->id], '', 'userid, dateissued');
            $holders = array_intersect_key($visible, $issued);
            [$page, $next] = self::page($holders, $args);
            $rows = [];
            foreach ($page as $user) {
                $rows[] = [
                    'user_id' => (int) $user->id,
                    'full_name' => people::name($user, $context),
                    'issued' => self::iso((int) $issued[$user->id]),
                ];
            }
            $result = new tool_result(['holders' => $rows, 'total' => count($holders), 'url' => $url], count($rows), $next);
            $result->thirdparty = count($rows);
            return $result;
        }
        $counts = [];
        if ($badges && $visible) {
            [$bin, $bparams] = $DB->get_in_or_equal(array_keys($badges), SQL_PARAMS_NAMED, 'b');
            $rows = $DB->get_recordset_select('badge_issued', "badgeid {$bin}", $bparams, '', 'id, badgeid, userid');
            foreach ($rows as $row) {
                if (isset($visible[(int) $row->userid])) {
                    $counts[(int) $row->badgeid] = ($counts[(int) $row->badgeid] ?? 0) + 1;
                }
            }
            $rows->close();
        }
        [$page, $next] = self::page($badges, $args);
        $list = [];
        foreach ($page as $badge) {
            $list[] = [
                'badge_id' => (int) $badge->id,
                'name' => self::label(format_string($badge->name, true, ['context' => $context])),
                'description' => self::plain((string) $badge->description),
                'holders' => $counts[(int) $badge->id] ?? 0,
            ];
        }
        return new tool_result(['badges' => $list, 'total' => count($badges), 'url' => $url], count($list), $next);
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
        return ['total', 'url', 'badges' => ['*' => ['badge_id', 'name', 'description', 'holders']],
            'holders' => ['*' => ['user_id', 'full_name', 'issued']]];
    }
}
