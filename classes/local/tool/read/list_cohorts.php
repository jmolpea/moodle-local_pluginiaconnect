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
use local_pluginiaconnect\local\tool\tool_requirement;
use local_pluginiaconnect\local\tool\tool_result;

/**
 * Amendment 3, C.4: cohorts the manager may view.
 *
 * Extended connection (D31). Each cohort is listed only when the caller holds moodle/cohort:view in its context
 * (site or category) and the connector may show that context (context_filter). Name, where it lives, visibility,
 * number of members and whether a plugin manages it. No member is named here (see list_cohort_members). Paginated.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class list_cohorts extends base_tool {
    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'list_cohorts';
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
            'List cohorts',
            'Lists the cohorts of the site and of its categories that the manager may view: name, where it lives '
                . '(site or category), visibility, number of members and whether a plugin manages it. Members are '
                . "listed with 'list_cohort_members'.",
            self::paging_properties(),
            [],
            [
                'type' => 'object',
                'properties' => [
                    'cohorts' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'cohort_id' => ['type' => 'integer'],
                                'name' => ['type' => 'string'],
                                'context' => ['type' => 'string'],
                                'visible' => ['type' => 'boolean'],
                                'members' => ['type' => 'integer'],
                                'managed_by' => ['type' => ['string', 'null']],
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
        return new tool_requirement(profile::MANAGER, 'manage.read');
    }

    /**
     * The site; each cohort is checked in its own context.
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
        global $DB;
        $cohorts = [];
        foreach ($DB->get_records('cohort', null, 'name, id', 'id, contextid, name, visible, component') as $cohort) {
            $context = \context::instance_by_id((int) $cohort->contextid, IGNORE_MISSING);
            if (
                $context && has_capability('moodle/cohort:view', $context, $call->user)
                && context_filter::is_context_allowed($context)
            ) {
                $cohort->context = $context;
                $cohorts[] = $cohort;
            }
        }
        [$page, $next] = self::page($cohorts, $args);
        $list = [];
        foreach ($page as $cohort) {
            $list[] = [
                'cohort_id' => (int) $cohort->id,
                'name' => self::label(format_string($cohort->name, true, ['context' => $cohort->context])),
                'context' => self::label($cohort->context->get_context_name(false)),
                'visible' => (bool) $cohort->visible,
                'members' => $DB->count_records('cohort_members', ['cohortid' => $cohort->id]),
                'managed_by' => (string) $cohort->component !== '' ? (string) $cohort->component : null,
            ];
        }
        return new tool_result(['cohorts' => $list, 'total' => count($cohorts)], count($list), $next);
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
        return ['total', 'cohorts' => ['*' => ['cohort_id', 'name', 'context', 'visible', 'members', 'managed_by']]];
    }
}
