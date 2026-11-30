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
 * Amendment 3, C.4: prediction models of the analytics of the site.
 *
 * Named list_prediction_models, not list_analytics_models as amendment 3 proposed: the infix 'analytics' is
 * reserved for the Pluginia Analytics extension (amendment 2, D19).
 *
 * Extended connection (D31). Needs moodle/analytics:managemodels in the system context. Read only (no model is
 * trained, enabled or evaluated): name, target, whether it is enabled and trained, and its number of predictions.
 * Never a prediction nor who it is about.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class list_prediction_models extends base_tool {
    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'list_prediction_models';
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
            'List prediction models',
            'Lists the prediction models of the site analytics: name, what they predict, whether they are enabled and '
                . 'trained, and how many predictions they hold. Read only; never the predictions themselves.',
            [],
            [],
            [
                'type' => 'object',
                'properties' => [
                    'analytics_enabled' => ['type' => 'boolean'],
                    'models' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'model_id' => ['type' => 'integer'],
                                'name' => ['type' => 'string'],
                                'target' => ['type' => 'string'],
                                'enabled' => ['type' => 'boolean'],
                                'trained' => ['type' => 'boolean'],
                                'predictions' => ['type' => 'integer'],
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
        return new tool_requirement(profile::ADMIN, 'site.read', ['moodle/analytics:managemodels']);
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
        global $DB;
        $models = [];
        foreach ($DB->get_records('analytics_models', null, 'id', 'id, enabled, trained, target, name') as $row) {
            $target = (string) $row->target;
            $name = (string) $row->name;
            if ($name === '' && class_exists($target) && method_exists($target, 'get_name')) {
                $name = (string) $target::get_name();
            }
            $models[] = [
                'model_id' => (int) $row->id,
                'name' => self::label($name),
                'target' => self::label($target),
                'enabled' => (bool) $row->enabled,
                'trained' => (bool) $row->trained,
                'predictions' => $DB->count_records('analytics_predictions', ['modelid' => $row->id]),
            ];
        }
        return new tool_result([
            'analytics_enabled' => \core_analytics\manager::is_analytics_enabled(),
            'models' => $models,
            'url' => (new \moodle_url('/admin/tool/analytics/index.php'))->out(false),
        ], count($models));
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
        return ['analytics_enabled', 'url', 'models' => ['*' => ['model_id', 'name', 'target', 'enabled', 'trained',
            'predictions']]];
    }
}
