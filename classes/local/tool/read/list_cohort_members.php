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
 * Amendment 3, C.4: members of one cohort.
 *
 * Extended connection (D31). Needs moodle/cohort:view in the context of the cohort (the decision checks it there, and
 * the site scope of the connector too). The fields every tool gives about a person (people::describe(): e-mail and
 * custom fields only when allowed), never the ID number. Deleted accounts are left out. Paginated; each member counts
 * for the exposure budget.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class list_cohort_members extends base_tool {
    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'list_cohort_members';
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
            'List cohort members',
            'Lists the members of a cohort, page by page, with the date each was added. E-mail and custom fields only '
                . 'when the site allows them.',
            [
                'cohort_id' => [
                    'type' => 'integer', 'minimum' => 1,
                    'description' => "Cohort identifier, as returned by 'list_cohorts'.",
                ],
            ] + self::paging_properties(),
            ['cohort_id'],
            [
                'type' => 'object',
                'properties' => [
                    'cohort_id' => ['type' => 'integer'],
                    'name' => ['type' => 'string'],
                    'members' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => people::schema() + [
                                'added' => ['type' => ['string', 'null'], 'format' => 'date-time'],
                            ],
                        ],
                    ],
                    'total' => ['type' => 'integer'],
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
        return new tool_requirement(profile::MANAGER, 'users.read', ['moodle/cohort:view']);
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
     * The context of the cohort.
     *
     * @param array $args Validated arguments.
     * @return \context
     */
    public function resolve_context(array $args): \context {
        global $DB;
        $contextid = $DB->get_field('cohort', 'contextid', ['id' => (int) $args['cohort_id']]);
        $context = $contextid ? \context::instance_by_id((int) $contextid, IGNORE_MISSING) : null;
        if (!$context) {
            throw new tool_exception('not_found', self::ITEM_NOT_FOUND);
        }
        return $context;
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
        $cohort = $DB->get_record('cohort', ['id' => (int) $args['cohort_id']], 'id, contextid, name', MUST_EXIST);
        $context = \context::instance_by_id((int) $cohort->contextid);
        if (!has_capability('moodle/cohort:view', $context, $call->user)) {
            throw new tool_exception('permission_denied', 'You do not have permission to do this here.');
        }
        $params = ['cohort' => (int) $cohort->id];
        $sql = "FROM {cohort_members} cm JOIN {user} u ON u.id = cm.userid
               WHERE cm.cohortid = :cohort AND u.deleted = 0";
        $total = $DB->count_records_sql("SELECT COUNT(1) {$sql}", $params);
        $limit = self::limit($args);
        $offset = self::position($args);
        $rows = $DB->get_records_sql(
            "SELECT u.*, cm.timeadded AS cohorttimeadded {$sql} ORDER BY u.lastname, u.firstname, u.id",
            $params,
            $offset,
            $limit
        );
        $emails = people::may_see_emails($call);
        $members = [];
        foreach ($rows as $user) {
            $members[] = people::describe($user, $call, null, $emails) + ['added' => self::iso((int) $user->cohorttimeadded)];
        }
        $next = $offset + $limit < $total ? self::cursor($offset + $limit) : null;
        $result = new tool_result([
            'cohort_id' => (int) $cohort->id,
            'name' => self::label(format_string($cohort->name, true, ['context' => $context])),
            'members' => $members,
            'total' => $total,
        ], count($members), $next);
        $result->thirdparty = count($members);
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
        return ['cohort_id', 'name', 'total', 'members' => ['*' => array_merge(people::fields($profile), ['added'])]];
    }
}
