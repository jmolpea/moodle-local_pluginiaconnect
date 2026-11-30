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
 * Amendment 3, C.4: updates of Moodle and of its plugins that the site already knows about.
 *
 * Extended connection (D31). Needs moodle/site:config in the system context. Only what the update checker of the core
 * stored on its last fetch (\core\update\checker::get_update_info() and the plugin manager, which read the stored
 * response): the tool never calls fetch(), so nothing leaves the site. Version, release and maturity; never the
 * download address.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class get_available_updates extends base_tool {
    /** @var int Most plugins listed. */
    private const MAX_PLUGINS = 100;

    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'get_available_updates';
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
            'Get available updates',
            'Returns the updates of Moodle and of its installed plugins that the site found on its last automatic '
                . 'check, and when that check ran. It never runs a new check.',
            [],
            [],
            [
                'type' => 'object',
                'properties' => [
                    'checks_enabled' => ['type' => 'boolean'],
                    'last_check' => ['type' => ['string', 'null'], 'format' => 'date-time'],
                    'core' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'version' => ['type' => 'string'],
                                'release' => ['type' => ['string', 'null']],
                                'maturity' => ['type' => ['integer', 'null']],
                            ],
                        ],
                    ],
                    'plugins' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'component' => ['type' => 'string'],
                                'installed_version' => ['type' => ['string', 'null']],
                                'version' => ['type' => 'string'],
                                'release' => ['type' => ['string', 'null']],
                            ],
                        ],
                    ],
                    'truncated' => ['type' => 'boolean'],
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
        return new tool_requirement(profile::ADMIN, 'site.read', ['moodle/site:config']);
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
        $checker = \core\update\checker::instance();
        $core = [];
        foreach ($checker->get_update_info('core') ?? [] as $info) {
            $core[] = [
                'version' => (string) $info->version,
                'release' => isset($info->release) ? self::label((string) $info->release) : null,
                'maturity' => isset($info->maturity) ? (int) $info->maturity : null,
            ];
        }
        $plugins = [];
        foreach (\core_plugin_manager::instance()->get_plugins() as $type) {
            foreach ($type as $plugin) {
                $updates = $plugin->available_updates();
                if (!$updates) {
                    continue;
                }
                $latest = end($updates);
                $plugins[] = [
                    'component' => (string) $plugin->component,
                    'installed_version' => $plugin->versiondisk === null ? null : (string) $plugin->versiondisk,
                    'version' => (string) $latest->version,
                    'release' => isset($latest->release) ? self::label((string) $latest->release) : null,
                ];
            }
        }
        $last = $checker->get_last_timefetched();
        return new tool_result([
            'checks_enabled' => (bool) $checker->enabled(),
            'last_check' => self::iso($last ? (int) $last : null),
            'core' => $core,
            'plugins' => array_slice($plugins, 0, self::MAX_PLUGINS),
            'truncated' => count($plugins) > self::MAX_PLUGINS,
            'url' => (new \moodle_url('/admin/index.php'))->out(false),
        ], count($core) + min(count($plugins), self::MAX_PLUGINS));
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
        return ['checks_enabled', 'last_check', 'truncated', 'url',
            'core' => ['*' => ['version', 'release', 'maturity']],
            'plugins' => ['*' => ['component', 'installed_version', 'version', 'release']]];
    }
}
