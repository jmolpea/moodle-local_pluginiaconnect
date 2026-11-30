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
 * Amendment 3, C.4: the course profile of one participant.
 *
 * Extended connection (D31). Needs moodle/course:viewparticipants and moodle/user:viewdetails in the course; the
 * participant must be one the caller sees (separate groups apply), otherwise 'not_found'. The fields every tool gives
 * about a person (people::describe(): e-mail and custom fields only when allowed), roles in the course as core shows
 * them ($CFG->profileroles unless moodle/role:assign), visible groups in the course, city and country unless the site
 * hides them ($CFG->hiddenuserfields, unless moodle/course:viewhiddenuserfields), last access to the course under the
 * same rule. Never the ID number, the description, the IP address nor any preference. One participant per call, which
 * counts for the exposure budget.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class get_participant_profile extends base_tool {
    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'get_participant_profile';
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
            'Get participant profile',
            'Returns the course profile of one participant: name, roles and groups in the course, city and country '
                . 'and last access to the course when the site shows them, and e-mail and custom fields only when '
                . 'allowed. Never the ID number. Separate groups apply.',
            [
                'course_id' => [
                    'type' => 'integer', 'minimum' => 1,
                    'description' => "Course identifier, as returned by 'list_my_courses'.",
                ],
                'user_id' => [
                    'type' => 'integer', 'minimum' => 1,
                    'description' => "Participant, as returned by 'list_course_participants'.",
                ],
            ],
            ['course_id', 'user_id'],
            [
                'type' => 'object',
                'properties' => people::schema() + [
                    'roles' => ['type' => 'array', 'items' => ['type' => 'string']],
                    'groups' => ['type' => 'array', 'items' => ['type' => 'string']],
                    'city' => ['type' => ['string', 'null']],
                    'country' => ['type' => ['string', 'null']],
                    'last_course_access' => ['type' => ['string', 'null'], 'format' => 'date-time'],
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
        return new tool_requirement(
            profile::TEACHER,
            'participants.read',
            ['moodle/course:viewparticipants', 'moodle/user:viewdetails']
        );
    }

    /**
     * The participant is another user.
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
        foreach (['moodle/course:viewparticipants', 'moodle/user:viewdetails'] as $capability) {
            if (!has_capability($capability, $context, $call->user)) {
                throw new tool_exception('permission_denied', 'You do not have permission to do this here.');
            }
        }
        $userid = (int) $args['user_id'];
        $user = people::visible_enrolled($course, $context, $call->user)[$userid] ?? null;
        if ($user === null) {
            throw new tool_exception('not_found', 'The user was not found in this course or is not visible to you.');
        }
        $hidden = array_map('trim', explode(',', (string) ($CFG->hiddenuserfields ?? '')));
        $seeshidden = has_capability('moodle/course:viewhiddenuserfields', $context, $call->user);
        $shown = fn(string $field): bool => $seeshidden || !in_array($field, $hidden, true);
        // As core (get_user_roles_in_course()): every role only for who may assign roles here, otherwise the roles
        // of $CFG->profileroles; in both cases only roles the caller may view.
        if (has_capability('moodle/role:assign', $context, $call->user)) {
            $inscope = array_map('intval', array_keys(get_all_roles($context)));
        } else {
            $inscope = array_map('intval', array_filter(array_map('trim', explode(',', (string) ($CFG->profileroles ?? '')))));
        }
        $viewable = get_viewable_roles($context, (int) $call->user->id);
        $roles = [];
        foreach (get_user_roles($context, $userid, false) as $role) {
            if (in_array((int) $role->roleid, $inscope, true) && isset($viewable[(int) $role->roleid])) {
                $roles[] = self::label(role_get_name($role, $context));
            }
        }
        $groups = [];
        $restricted = people::restricted_groups($course, $context, $call->user);
        foreach ($shown('groups') ? groups_get_all_groups($course->id, $userid) : [] as $group) {
            if ($restricted === null || in_array((int) $group->id, $restricted, true)) {
                $groups[] = self::label(format_string($group->name, true, ['context' => $context]));
            }
        }
        $countries = get_string_manager()->get_list_of_countries();
        $lastaccess = $DB->get_field('user_lastaccess', 'timeaccess', ['courseid' => $course->id, 'userid' => $userid]);
        $data = people::describe($user, $call, (int) $course->id, people::may_see_emails($call)) + [
            'roles' => array_values(array_unique($roles)),
            'groups' => $groups,
            'city' => $shown('city') && $user->city !== '' ? self::label($user->city) : null,
            'country' => $shown('country') && $user->country !== '' ? ($countries[$user->country] ?? null) : null,
            'last_course_access' => people::can_see_last_access($context, $call->user) && $lastaccess
                ? self::iso((int) $lastaccess) : null,
        ];
        $result = new tool_result($data, 1);
        $result->thirdparty = 1;
        return $result;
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
        return array_merge(people::fields($profile), ['roles', 'groups', 'city', 'country', 'last_course_access']);
    }
}
