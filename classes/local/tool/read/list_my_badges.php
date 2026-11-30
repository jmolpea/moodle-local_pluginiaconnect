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

use local_pluginiaconnect\local\policy\context_filter;
use local_pluginiaconnect\local\policy\profile;
use local_pluginiaconnect\local\tool\base_tool;
use local_pluginiaconnect\local\tool\call_context;
use local_pluginiaconnect\local\tool\tool_definition;
use local_pluginiaconnect\local\tool\tool_exception;
use local_pluginiaconnect\local\tool\tool_requirement;
use local_pluginiaconnect\local\tool\tool_result;

/**
 * Amendment 3, C.2.17: the badges awarded to the signed-in user.
 *
 * Needs badges switched on ($CFG->enablebadges) and moodle/badges:manageownbadges in the user's own context, the
 * capability of the "My badges" page (verified in 4.5 and 5.3: there is no moodle/badges:viewmybadges). Only the
 * user's own badges; course badges only of courses the connector may show. Name, issuer and dates.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class list_my_badges extends base_tool {
    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'list_my_badges';
    }

    /**
     * Tool definition.
     *
     * @return tool_definition
     */
    public static function definition(): tool_definition {
        return new tool_definition(
            self::name(),
            'List my badges',
            'Lists the badges awarded to the signed-in user, newest first, with the name, the issuer, the course of a '
                . 'course badge, the date awarded and the expiry date. Only the user\'s own badges are returned.',
            self::paging_properties(),
            [],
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
                                'issuer' => ['type' => 'string'],
                                'course_id' => ['type' => ['integer', 'null']],
                                'date_issued' => ['type' => ['string', 'null'], 'format' => 'date-time'],
                                'date_expires' => ['type' => ['string', 'null'], 'format' => 'date-time'],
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
        return new tool_requirement(profile::STUDENT, 'profile');
    }

    /**
     * The user's own data.
     *
     * @param array $args Validated arguments.
     * @return \context
     */
    public function resolve_context(array $args): \context {
        return \context_system::instance();
    }

    /**
     * Runs the tool.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call data.
     * @return tool_result
     */
    public function execute(array $args, call_context $call): tool_result {
        global $CFG;
        require_once($CFG->libdir . '/badgeslib.php');
        if (empty($CFG->enablebadges)) {
            throw new tool_exception('conflict', 'Badges are switched off on this site.');
        }
        if (!has_capability('moodle/badges:manageownbadges', \context_user::instance($call->user->id), $call->user)) {
            throw new tool_exception('permission_denied', 'You do not have permission to do this here.');
        }
        $badges = [];
        foreach (badges_get_user_badges((int) $call->user->id) as $badge) {
            $courseid = empty($badge->courseid) ? null : (int) $badge->courseid;
            if ($courseid !== null && !context_filter::is_course_allowed($courseid)) {
                continue;
            }
            $badges[] = [
                'badge_id' => (int) $badge->id,
                'name' => self::label(format_string($badge->name, true, ['context' => \context_system::instance()])),
                'issuer' => self::label((string) $badge->issuername),
                'course_id' => $courseid,
                'date_issued' => self::iso((int) $badge->dateissued),
                'date_expires' => self::iso((int) $badge->dateexpire),
            ];
        }
        [$page, $next] = self::page($badges, $args);
        return new tool_result([
            'badges' => $page,
            'url' => (new \moodle_url('/badges/mybadges.php'))->out(false),
        ], count($page), $next);
    }

    /**
     * Output fields.
     *
     * @param string $profile Profile of the token.
     * @return array
     */
    public static function output_fields(string $profile): array {
        return ['url', 'badges' => ['*' => ['badge_id', 'name', 'issuer', 'course_id', 'date_issued', 'date_expires']]];
    }
}
