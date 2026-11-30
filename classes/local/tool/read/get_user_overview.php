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
use local_pluginiaconnect\local\tool\people;
use local_pluginiaconnect\local\tool\tool_definition;
use local_pluginiaconnect\local\tool\tool_exception;
use local_pluginiaconnect\local\tool\tool_requirement;
use local_pluginiaconnect\local\tool\tool_result;

/**
 * Amendment 3, C.4: overview of one user account of the site, for a manager.
 *
 * Extended connection (D31). Needs moodle/user:viewdetails in the system context. The fields every tool gives about a
 * person (people::describe(): e-mail and custom fields only when allowed), account state (suspended, confirmed),
 * creation, first and last access (unless the site hides them: $CFG->hiddenuserfields, unless
 * moodle/user:viewhiddendetails), city and country under the same rule, and the courses the user is enrolled in that
 * the connector may show. Built from the user record and core functions that are the same in 4.5 and 5.3. Never the
 * ID number, the authentication method, the last IP address, preferences, sessions nor any secret.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class get_user_overview extends base_tool {
    /** @var int Most courses listed. */
    private const MAX_COURSES = 50;

    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'get_user_overview';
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
            'Get user overview',
            'Returns an overview of one user account: name, account state (suspended, confirmed), creation and access '
                . 'dates and city and country when the site shows them, and the courses the user is enrolled in. '
                . 'E-mail only when allowed. Never the ID number, authentication method, IP address or preferences.',
            [
                'user_id' => [
                    'type' => 'integer', 'minimum' => 1,
                    'description' => "User, as returned by 'find_users'.",
                ],
            ],
            ['user_id'],
            [
                'type' => 'object',
                'properties' => people::schema() + [
                    'suspended' => ['type' => ['boolean', 'null']],
                    'confirmed' => ['type' => 'boolean'],
                    'created' => ['type' => ['string', 'null'], 'format' => 'date-time'],
                    'first_access' => ['type' => ['string', 'null'], 'format' => 'date-time'],
                    'last_access' => ['type' => ['string', 'null'], 'format' => 'date-time'],
                    'city' => ['type' => ['string', 'null']],
                    'country' => ['type' => ['string', 'null']],
                    'courses' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'course_id' => ['type' => 'integer'],
                                'full_name' => ['type' => 'string'],
                            ],
                        ],
                    ],
                    'courses_truncated' => ['type' => 'boolean'],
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
        return new tool_requirement(profile::MANAGER, 'users.read', ['moodle/user:viewdetails']);
    }

    /**
     * The user is another person.
     *
     * @return bool
     */
    public static function returns_third_party_data(): bool {
        return true;
    }

    /**
     * The site.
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
        global $CFG, $DB;
        $user = $DB->get_record('user', ['id' => (int) $args['user_id'], 'deleted' => 0]);
        if (!$user || isguestuser($user)) {
            throw new tool_exception('not_found', 'The user was not found.');
        }
        $hidden = array_map('trim', explode(',', (string) ($CFG->hiddenuserfields ?? '')));
        $seeshidden = has_capability('moodle/user:viewhiddendetails', \context_user::instance($user->id), $call->user);
        $shown = fn(string $field): bool => $seeshidden || !in_array($field, $hidden, true);
        $countries = get_string_manager()->get_list_of_countries();
        $courses = [];
        // Active enrolments only, as the profile page of the core, and only when 'mycourses' is not hidden.
        $enrolled = $shown('mycourses')
            ? enrol_get_all_users_courses((int) $user->id, true, 'id, fullname, visible', 'fullname') : [];
        foreach ($enrolled as $course) {
            // Hidden courses only to who may see them in that course, as the core does.
            $visible = !empty($course->visible)
                || has_capability('moodle/course:viewhiddencourses', \context_course::instance($course->id), $call->user);
            if ($visible && context_filter::is_course_allowed((int) $course->id)) {
                $courses[] = [
                    'course_id' => (int) $course->id,
                    'full_name' => self::label(format_string(
                        $course->fullname,
                        true,
                        ['context' => \context_course::instance($course->id)]
                    )),
                ];
            }
        }
        $data = people::describe($user, $call, null, people::may_see_emails($call)) + [
            'suspended' => $shown('suspended') ? !empty($user->suspended) : null,
            'confirmed' => !empty($user->confirmed),
            'created' => self::iso((int) $user->timecreated),
            'first_access' => $shown('firstaccess') ? self::iso((int) $user->firstaccess) : null,
            'last_access' => $shown('lastaccess') ? self::iso((int) $user->lastaccess) : null,
            'city' => $shown('city') && $user->city !== '' ? self::label($user->city) : null,
            'country' => $shown('country') && $user->country !== '' ? ($countries[$user->country] ?? null) : null,
            'courses' => array_slice($courses, 0, self::MAX_COURSES),
            'courses_truncated' => count($courses) > self::MAX_COURSES,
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
        if (!profile::at_least($profile, profile::MANAGER)) {
            return [];
        }
        return array_merge(people::fields($profile), ['suspended', 'confirmed', 'created', 'first_access', 'last_access',
            'city', 'country', 'courses_truncated', 'courses' => ['*' => ['course_id', 'full_name']]]);
    }
}
