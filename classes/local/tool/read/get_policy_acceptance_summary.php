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
 * Amendment 3, C.4: how many users accepted or declined each policy of the site.
 *
 * Extended connection (D31), scope privacy.read. Needs tool/policy:viewacceptances in the system context. Only the
 * current version of each policy of tool_policy, with fixed queries: name, revision, type, audience, whether it is
 * optional and the number of acceptances and refusals. Only totals: never who accepted.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class get_policy_acceptance_summary extends base_tool {
    /** @var string[] Type value => name. */
    private const TYPES = [0 => 'site', 1 => 'privacy', 2 => 'third_party', 99 => 'other'];

    /** @var string[] Audience value => name. */
    private const AUDIENCES = [0 => 'all', 1 => 'logged_in', 2 => 'guests'];

    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'get_policy_acceptance_summary';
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
            'Get policy acceptance summary',
            'Returns, for the current version of each policy of the site, its name, revision, type, audience, whether '
                . 'it is optional, and how many users accepted and declined it. Only totals, never who.',
            [],
            [],
            [
                'type' => 'object',
                'properties' => [
                    'site_policy_handler' => ['type' => 'string'],
                    'policies' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'policy_id' => ['type' => 'integer'],
                                'name' => ['type' => 'string'],
                                'revision' => ['type' => 'string'],
                                'type' => ['type' => 'string'],
                                'audience' => ['type' => 'string'],
                                'optional' => ['type' => 'boolean'],
                                'accepted' => ['type' => 'integer'],
                                'declined' => ['type' => 'integer'],
                            ],
                        ],
                    ],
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
        return new tool_requirement(profile::ADMIN, 'privacy.read', ['tool/policy:viewacceptances']);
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
        $sql = 'SELECT v.id, v.policyid, v.name, v.revision, v.type, v.audience, v.optional, p.sortorder
                  FROM {tool_policy} p
                  JOIN {tool_policy_versions} v ON v.id = p.currentversionid
              ORDER BY p.sortorder, p.id';
        $versions = $DB->get_records_sql($sql);
        $counts = [];
        if ($versions) {
            [$in, $params] = $DB->get_in_or_equal(array_keys($versions), SQL_PARAMS_NAMED);
            $rows = $DB->get_recordset_sql("SELECT policyversionid, status, COUNT(1) AS total
                                              FROM {tool_policy_acceptances}
                                             WHERE policyversionid {$in}
                                          GROUP BY policyversionid, status", $params);
            foreach ($rows as $row) {
                $counts[(int) $row->policyversionid][(int) $row->status] = (int) $row->total;
            }
            $rows->close();
        }
        $policies = [];
        foreach ($versions as $version) {
            $policies[] = [
                'policy_id' => (int) $version->policyid,
                'name' => self::label(format_string($version->name, true, ['context' => \context_system::instance()])),
                'revision' => self::label((string) $version->revision),
                'type' => self::TYPES[(int) $version->type] ?? 'other',
                'audience' => self::AUDIENCES[(int) $version->audience] ?? 'all',
                'optional' => (bool) $version->optional,
                'accepted' => $counts[(int) $version->id][1] ?? 0,
                'declined' => $counts[(int) $version->id][0] ?? 0,
            ];
        }
        return new tool_result([
            'site_policy_handler' => (string) ($CFG->sitepolicyhandler ?? ''),
            'policies' => $policies,
        ], count($policies));
    }

    /**
     * Output fields.
     *
     * @param string $profile Profile of the token.
     * @return array
     */
    public static function output_fields(string $profile): array {
        if (!profile::at_least($profile, profile::ADMIN)) {
            return [];
        }
        return ['site_policy_handler', 'policies' => ['*' => ['policy_id', 'name', 'revision', 'type', 'audience',
            'optional', 'accepted', 'declined']]];
    }
}
