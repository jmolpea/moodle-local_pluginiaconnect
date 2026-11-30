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

use core_competency\api;
use core_competency\plan;
use local_pluginiaconnect\local\policy\profile;
use local_pluginiaconnect\local\tool\base_tool;
use local_pluginiaconnect\local\tool\call_context;
use local_pluginiaconnect\local\tool\tool_definition;
use local_pluginiaconnect\local\tool\tool_exception;
use local_pluginiaconnect\local\tool\tool_requirement;
use local_pluginiaconnect\local\tool\tool_result;

/**
 * Amendment 3, C.2.18: the learning plans of the signed-in user and the competencies of each.
 *
 * Needs competencies switched on and moodle/competency:planviewown in the user's own context (verified in 4.5 and
 * 5.3); the core API (api::list_user_plans(), api::list_plan_competencies()) applies its own checks, including which
 * draft plans the user may see. Only the user's own plans.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class list_my_learning_plans extends base_tool {
    /** @var array Plan status => word. */
    private const STATUSES = [
        plan::STATUS_DRAFT => 'draft',
        plan::STATUS_ACTIVE => 'active',
        plan::STATUS_COMPLETE => 'complete',
        plan::STATUS_WAITING_FOR_REVIEW => 'waiting_for_review',
        plan::STATUS_IN_REVIEW => 'in_review',
    ];

    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'list_my_learning_plans';
    }

    /**
     * Tool definition.
     *
     * @return tool_definition
     */
    public static function definition(): tool_definition {
        return new tool_definition(
            self::name(),
            'List my learning plans',
            'Lists the learning plans of the signed-in user with their status and due date, and for each plan its '
                . 'competencies and whether the user is already proficient in each. Only the user\'s own plans are '
                . 'returned.',
            [],
            [],
            [
                'type' => 'object',
                'properties' => [
                    'plans' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'plan_id' => ['type' => 'integer'],
                                'name' => ['type' => 'string'],
                                'status' => ['type' => 'string'],
                                'due_date' => ['type' => ['string', 'null'], 'format' => 'date-time'],
                                'competencies' => [
                                    'type' => 'array',
                                    'items' => [
                                        'type' => 'object',
                                        'properties' => [
                                            'competency_id' => ['type' => 'integer'],
                                            'name' => ['type' => 'string'],
                                            'proficient' => ['type' => ['boolean', 'null']],
                                        ],
                                    ],
                                ],
                                'url' => ['type' => 'string', 'format' => 'uri'],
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
        if (!api::is_enabled()) {
            throw new tool_exception('conflict', 'Competencies are switched off on this site.');
        }
        $userid = (int) $call->user->id;
        $usercontext = \context_user::instance($userid);
        if (!has_capability('moodle/competency:planviewown', $usercontext, $call->user)) {
            throw new tool_exception('permission_denied', 'You do not have permission to do this here.');
        }
        $plans = [];
        foreach (api::list_user_plans($userid) as $plan) {
            $competencies = [];
            foreach (api::list_plan_competencies($plan) as $item) {
                $uc = $item->usercompetencyplan ?? $item->usercompetency ?? null;
                $proficiency = $uc ? $uc->get('proficiency') : null;
                $competencies[] = [
                    'competency_id' => (int) $item->competency->get('id'),
                    'name' => self::label(format_string(
                        $item->competency->get('shortname'),
                        true,
                        ['context' => \context_system::instance()]
                    )),
                    'proficient' => $proficiency === null ? null : (bool) $proficiency,
                ];
            }
            $plans[] = [
                'plan_id' => (int) $plan->get('id'),
                'name' => self::label(format_string($plan->get('name'), true, ['context' => $usercontext])),
                'status' => self::STATUSES[(int) $plan->get('status')] ?? 'unknown',
                'due_date' => self::iso((int) $plan->get('duedate')),
                'competencies' => $competencies,
                'url' => (new \moodle_url('/admin/tool/lp/plan.php', ['id' => $plan->get('id')]))->out(false),
            ];
        }
        return new tool_result(['plans' => $plans], count($plans));
    }

    /**
     * Output fields.
     *
     * @param string $profile Profile of the token.
     * @return array
     */
    public static function output_fields(string $profile): array {
        return ['plans' => ['*' => ['plan_id', 'name', 'status', 'due_date', 'url',
            'competencies' => ['*' => ['competency_id', 'name', 'proficient']]]]];
    }
}
