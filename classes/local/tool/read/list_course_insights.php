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
 * Amendment 3, C.1.7: insights (analytics predictions) of a course, as the insights report lists them.
 *
 * Only enabled and trained models with predictions in the course whose target links to the insights report, and
 * only the predictions the caller has not dismissed, with the latest time range of each sample (core
 * model::get_predictions()). Never any action on a prediction. Every person flagged counts for the exposure budget.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class list_course_insights extends base_tool {
    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'list_course_insights';
    }

    /**
     * Tool definition.
     *
     * @return tool_definition
     */
    public static function definition(): tool_definition {
        return new tool_definition(
            self::name(),
            'List course insights',
            'Lists the insights of a course, the predictions of the analytics models of the site such as students at '
                . 'risk of dropping out, as the insights report of the course shows them to the signed-in teacher. '
                . 'Each item gives the model, the person or element flagged, the predicted outcome and when it was '
                . 'calculated; predictions the teacher already dismissed are left out. It never acts on a prediction.',
            ['course_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Course id.']] + self::paging_properties(),
            ['course_id'],
            [
                'type' => 'object',
                'properties' => [
                    'course_id' => ['type' => 'integer'],
                    'insights' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'model_id' => ['type' => 'integer'],
                                'model_name' => ['type' => 'string'],
                                'user_id' => ['type' => ['integer', 'null']],
                                'full_name' => ['type' => ['string', 'null']],
                                'prediction' => ['type' => 'string'],
                                'time_created' => ['type' => ['string', 'null'], 'format' => 'date-time'],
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
        return new tool_requirement(profile::TEACHER, 'reports.read', ['moodle/analytics:listinsights']);
    }

    /**
     * Flagged people are other users.
     *
     * @return bool
     */
    public static function returns_third_party_data(): bool {
        return true;
    }

    /**
     * The tool acts on one course.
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
        $course = self::course((int) $args['course_id']);
        $context = \context_course::instance($course->id);
        if (!\core_analytics\manager::is_analytics_enabled()) {
            throw new tool_exception('conflict', 'Analytics is switched off on this site.');
        }
        \core_analytics\manager::check_can_list_insights($context);
        $items = [];
        foreach (\core_analytics\manager::get_all_models(true, true, $context) as $model) {
            $target = $model->get_target();
            if (!$target->link_insights_report()) {
                continue;
            }
            $predictions = $model->get_predictions($context, true, false);
            if (!$predictions) {
                continue;
            }
            [, $list] = $predictions;
            $modelname = self::label((string) $model->get_name());
            foreach ($list as $prediction) {
                $sample = $prediction->get_sample_data();
                $data = $prediction->get_prediction_data();
                $user = isset($sample['user']) && $sample['user'] instanceof \stdClass ? $sample['user'] : null;
                $items[] = [
                    'model_id' => (int) $model->get_id(),
                    'model_name' => $modelname,
                    'user_id' => $user ? (int) $user->id : null,
                    'full_name' => $user ? people::name($user, $context) : null,
                    'prediction' => self::label((string) $target->get_display_value((float) $data->prediction)),
                    'time_created' => self::iso((int) $data->timecreated),
                ];
            }
        }
        [$page, $next] = self::page($items, $args);
        $result = new tool_result([
            'course_id' => (int) $course->id,
            'insights' => $page,
            'total' => count($items),
            'url' => (new \moodle_url('/report/insights/insights.php', ['contextid' => $context->id]))->out(false),
        ], count($page), $next);
        $result->thirdparty = count(array_filter($page, static fn($item) => $item['user_id'] !== null
            && $item['user_id'] !== (int) $call->user->id));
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
        return ['course_id', 'total', 'url',
            'insights' => ['*' => ['model_id', 'model_name', 'user_id', 'full_name', 'prediction', 'time_created']]];
    }
}
