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
 * Amendment 3, C.4: summary of the main switches and limits of the site.
 *
 * Extended connection (D31). Needs moodle/site:config in the system context. A closed list of settings written in
 * this class, all of them switches, limits or names: no setting that is or can hold a password, a key, a token, a
 * secret, a path on the server or an address of another service is in the list, and nothing outside it is read.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class get_site_configuration_summary extends base_tool {
    /** @var string[] Core switches returned as booleans. */
    private const SWITCHES = [
        'forcelogin', 'forceloginforprofiles', 'guestloginbutton', 'enablewebservices', 'enablemobilewebservice',
        'enablebadges', 'enablecompletion', 'enablenotes', 'enableblogs', 'enablecourserequests', 'enableanalytics',
        'enablecomments', 'enableportfolios', 'enablerssfeeds', 'enableglobalsearch', 'enableoutcomes', 'usetags',
        'messaging', 'enablestats', 'debugdisplay', 'cachejs', 'themedesignermode', 'passwordpolicy',
        'allowuserthemes', 'allowcoursethemes', 'autologinguests', 'enablegravatar',
    ];

    /** @var string[] Core limits and names returned as text. */
    private const VALUES = [
        'release', 'version', 'theme', 'lang', 'timezone', 'maxbytes', 'registerauth', 'lockoutthreshold',
        'sessiontimeout', 'debug', 'minpasswordlength', 'maxeditingtime', 'defaulthomepage',
    ];

    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'get_site_configuration_summary';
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
            'Get site configuration summary',
            'Returns the main switches (forced login, web services, badges, completion, debugging display...) and '
                . 'limits (maximum upload size, session timeout, lockout threshold...) of the site, and whether it is in '
                . 'maintenance mode. A fixed list without passwords, keys or other secrets.',
            [],
            [],
            [
                'type' => 'object',
                'properties' => [
                    'switches' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => ['name' => ['type' => 'string'], 'enabled' => ['type' => 'boolean']],
                        ],
                    ],
                    'values' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => ['name' => ['type' => 'string'], 'value' => ['type' => 'string']],
                        ],
                    ],
                    'maintenance' => ['type' => 'boolean'],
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
        global $CFG;
        $switches = [];
        foreach (self::SWITCHES as $name) {
            $switches[] = ['name' => $name, 'enabled' => !empty($CFG->$name)];
        }
        $values = [];
        foreach (self::VALUES as $name) {
            $values[] = ['name' => $name, 'value' => self::label(isset($CFG->$name) ? (string) $CFG->$name : '')];
        }
        return new tool_result([
            'switches' => $switches,
            'values' => $values,
            'maintenance' => !empty($CFG->maintenance_enabled),
            'url' => (new \moodle_url('/admin/search.php'))->out(false),
        ], count($switches) + count($values));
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
        return ['maintenance', 'url', 'switches' => ['*' => ['name', 'enabled']], 'values' => ['*' => ['name', 'value']]];
    }
}
