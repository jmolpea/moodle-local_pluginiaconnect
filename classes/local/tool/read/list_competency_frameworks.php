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
 * Amendment 3, C.4: competency frameworks the manager may view.
 *
 * Extended connection (D31). Needs competencies switched on. Each framework is listed only when the caller holds
 * moodle/competency:competencyview in its context (site or category) and the connector may show that context.
 * Short name, ID number of the framework (not of a person), visibility and number of competencies. Paginated.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class list_competency_frameworks extends base_tool {
    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'list_competency_frameworks';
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
            'List competency frameworks',
            'Lists the competency frameworks of the site and its categories that the manager may view: short name, '
                . 'identifier code, where it lives, visibility and number of competencies. Read only.',
            self::paging_properties(),
            [],
            [
                'type' => 'object',
                'properties' => [
                    'frameworks' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'framework_id' => ['type' => 'integer'],
                                'short_name' => ['type' => 'string'],
                                'code' => ['type' => 'string'],
                                'context' => ['type' => 'string'],
                                'visible' => ['type' => 'boolean'],
                                'competencies' => ['type' => 'integer'],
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
     * The site; each framework is checked in its own context.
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
        if (!\core_competency\api::is_enabled()) {
            throw new tool_exception('conflict', 'Competencies are switched off on this site.');
        }
        $frameworks = [];
        $rows = $DB->get_records('competency_framework', null, 'shortname, id', 'id, shortname, idnumber, contextid, visible');
        foreach ($rows as $row) {
            $context = \context::instance_by_id((int) $row->contextid, IGNORE_MISSING);
            if (
                $context && has_capability('moodle/competency:competencyview', $context, $call->user)
                && context_filter::is_context_allowed($context)
            ) {
                $row->context = $context;
                $frameworks[] = $row;
            }
        }
        [$page, $next] = self::page($frameworks, $args);
        $list = [];
        foreach ($page as $row) {
            $list[] = [
                'framework_id' => (int) $row->id,
                'short_name' => self::label(format_string($row->shortname, true, ['context' => $row->context])),
                'code' => self::label((string) $row->idnumber),
                'context' => self::label($row->context->get_context_name(false)),
                'visible' => (bool) $row->visible,
                'competencies' => $DB->count_records('competency', ['competencyframeworkid' => $row->id]),
            ];
        }
        return new tool_result(['frameworks' => $list, 'total' => count($frameworks)], count($list), $next);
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
        return ['total', 'frameworks' => ['*' => ['framework_id', 'short_name', 'code', 'context', 'visible',
            'competencies']]];
    }
}
