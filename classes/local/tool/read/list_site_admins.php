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
use local_pluginiaconnect\local\tool\tool_requirement;
use local_pluginiaconnect\local\tool\tool_result;

/**
 * Amendment 3, C.4: the administrators of the site.
 *
 * Extended connection (D31). Needs moodle/site:config in the system context. The users of $CFG->siteadmins
 * (get_admins()), with limited identity: identifier, name, whether it is the main administrator, whether the
 * account is suspended and the last access. Never e-mail, ID number, IP address nor authentication method. Each one
 * counts for the exposure budget.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class list_site_admins extends base_tool {
    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'list_site_admins';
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
            'List site administrators',
            'Lists the administrators of the site: name, whether it is the main administrator, whether the account is '
                . 'suspended and the last access. Name only, never e-mail.',
            [],
            [],
            [
                'type' => 'object',
                'properties' => [
                    'admins' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'user_id' => ['type' => 'integer'],
                                'full_name' => ['type' => 'string'],
                                'main_admin' => ['type' => 'boolean'],
                                'suspended' => ['type' => 'boolean'],
                                'last_access' => ['type' => ['string', 'null'], 'format' => 'date-time'],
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
        return new tool_requirement(profile::ADMIN, 'users.read', ['moodle/site:config']);
    }

    /**
     * Administrators are other users.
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
        $main = get_admin();
        $context = \context_system::instance();
        $admins = [];
        foreach (get_admins() as $user) {
            $admins[] = [
                'user_id' => (int) $user->id,
                'full_name' => people::name($user, $context),
                'main_admin' => $main && (int) $main->id === (int) $user->id,
                'suspended' => !empty($user->suspended),
                'last_access' => self::iso((int) $user->lastaccess),
            ];
        }
        $result = new tool_result([
            'admins' => $admins,
            'url' => (new \moodle_url('/admin/roles/admins.php'))->out(false),
        ], count($admins));
        $result->thirdparty = count($admins);
        return $result;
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
        return ['url', 'admins' => ['*' => ['user_id', 'full_name', 'main_admin', 'suspended', 'last_access']]];
    }
}
