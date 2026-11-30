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
use local_pluginiaconnect\local\tool\report_helper;
use local_pluginiaconnect\local\tool\tool_definition;
use local_pluginiaconnect\local\tool\tool_requirement;
use local_pluginiaconnect\local\tool\tool_result;

/**
 * Amendment 3, C.4: who holds which role in a course.
 *
 * Extended connection (D31). Needs moodle/role:review in the course, the capability of the core page that checks
 * permissions and roles. Only the roles assigned in the course itself (not those inherited from a category or the
 * site), with whether they come from an enrolment plugin (the component). Limited identity: identifier and name,
 * never e-mail nor ID number. Paginated; each assignment counts for the exposure budget.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class list_course_role_assignments extends base_tool {
    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'list_course_role_assignments';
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
            'List course role assignments',
            'Lists who holds which role in a course (roles assigned in the course itself), with the number of holders '
                . 'per role and, page by page, each assignment: role, person and whether an enrolment plugin '
                . 'manages it. Name only, never e-mail.',
            [
                'course_id' => [
                    'type' => 'integer', 'minimum' => 1,
                    'description' => "Course identifier, as returned by 'search_courses'.",
                ],
            ] + self::paging_properties(),
            ['course_id'],
            [
                'type' => 'object',
                'properties' => [
                    'roles' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'role' => ['type' => 'string'],
                                'holders' => ['type' => 'integer'],
                            ],
                        ],
                    ],
                    'assignments' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'role' => ['type' => 'string'],
                                'user_id' => ['type' => 'integer'],
                                'full_name' => ['type' => 'string'],
                                'managed_by' => ['type' => ['string', 'null']],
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
        return new tool_requirement(profile::MANAGER, 'manage.read', ['moodle/role:review']);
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
        global $DB;
        $course = self::course((int) $args['course_id']);
        $context = \context_course::instance($course->id);
        $names = role_get_names($context, ROLENAME_ALIAS, true);
        // Deleted users are left out before counting and paging, so the total, the counts per role and the pages agree.
        $rows = $DB->get_records_sql(
            'SELECT ra.id, ra.roleid, ra.userid, ra.component
               FROM {role_assignments} ra
               JOIN {user} u ON u.id = ra.userid
              WHERE ra.contextid = :contextid AND u.deleted = 0
           ORDER BY ra.roleid, ra.userid, ra.id',
            ['contextid' => $context->id]
        );
        $counts = [];
        foreach ($rows as $row) {
            $counts[(int) $row->roleid] = ($counts[(int) $row->roleid] ?? 0) + 1;
        }
        $roles = [];
        foreach ($counts as $roleid => $count) {
            $roles[] = ['role' => self::label($names[$roleid] ?? (string) $roleid), 'holders' => $count];
        }
        [$page, $next] = self::page($rows, $args);
        $users = report_helper::users(array_column($page, 'userid'));
        $list = [];
        foreach ($page as $row) {
            $user = $users[(int) $row->userid] ?? null;
            if ($user === null || !empty($user->deleted)) {
                continue;
            }
            $list[] = [
                'role' => self::label($names[(int) $row->roleid] ?? (string) $row->roleid),
                'user_id' => (int) $row->userid,
                'full_name' => people::name($user, $context),
                'managed_by' => (string) $row->component !== '' ? (string) $row->component : null,
            ];
        }
        $result = new tool_result([
            'roles' => $roles,
            'assignments' => $list,
            'total' => count($rows),
            'url' => (new \moodle_url('/admin/roles/assign.php', ['contextid' => $context->id]))->out(false),
        ], count($list), $next);
        $result->thirdparty = count($list);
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
        return ['total', 'url', 'roles' => ['*' => ['role', 'holders']],
            'assignments' => ['*' => ['role', 'user_id', 'full_name', 'managed_by']]];
    }
}
