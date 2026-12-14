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

namespace local_pluginiaconnect\extension;

use local_pluginiaconnect\local\mcp\tool_registry;

/**
 * Loads the tools that Pluginia plugins declare (amendment 2, section 10B), and the activity types and add-ons of
 * contract 2 (amendment 4, section 4).
 *
 * Only the components of a fixed list in this class are looked at; no other plugin can add a tool. For
 * each one that is installed, at or above its minimum version, the declarative file db/pluginiaconnect.php
 * is read (it only holds data) and every entry is checked against the contract and the permanent
 * prohibitions. An entry that fails is left out and its reason kept for the diagnostics page; it never
 * affects the base catalogue or the other entries. A site without the plugin lists exactly what it listed
 * before.
 *
 * Contract 2 adds two optional keys, 'activity_types' (type => class) and 'activity_addons' (name => class), with a
 * minimum version of their own per component (ACTIVITY_MINIMUMS; tools keep theirs). A mod_ component may only declare
 * the type named like its module; only local_forumia ('forumia', on forum) and local_rsmaxtutor ('aitutor', on assign)
 * may declare an add-on, named like their reserved infix. The class must live in \COMPONENT\pluginiaconnect\ and extend
 * activity_type or activity_addon. The settings schema of a type or an add-on is not held to the rules of tool inputs:
 * teacher-written free text (instructions, rubrics, scenarios, grading criteria) is allowed; it must be an object with
 * additionalProperties false, every string must have maxLength (or an enum), every list maxItems, and no property name
 * may contain apikey, api_key, secret, password, token, endpoint, licen or prompt (rules::settings_schema_problems()).
 * A refused entry goes to the report under 'type:NAME' or 'addon:NAME', like a refused tool.
 *
 * The result is kept for the request, keyed by the installed version of each listed plugin.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class loader {
    /** @var int[] Versions of the extension contract this connector understands. */
    public const CONTRACTS = [1, 2];

    /** @var string Format of the catalogue file of a component (pluginiaconnect/tools.json). */
    public const CATALOG_FORMAT = '1';

    /**
     * @var array The whitelist: component => [reserved infix, minimum plugin version]. A null minimum means the
     *      batch of that plugin is not open yet: its infix is reserved, but none of its tools is accepted.
     */
    private const COMPONENTS = [
        'block_openaiagent' => ['smarttutor', null],
        'local_forumia' => ['forumia', null],
        'local_rsmaxtutor' => ['aitutor', null],
        'mod_ailivesession' => ['ailivesession', null],
        'local_pluginia_analytics' => ['analytics', 2026112500],
        'mod_peerreviewstudio' => ['peerreviewstudio', null],
        'mod_airoleplay' => ['airoleplay', null],
        'mod_aiviva' => ['aiviva', null],
        'mod_decisionarena' => ['decisionarena', null],
        'block_aicourserecommender' => ['aicourserecommender', null],
        'local_coursehead' => ['coursehead', null],
    ];

    /**
     * @var array Contract 2 (amendment 4): component => minimum plugin version for its activity types and add-ons. A
     *      null minimum means not open yet; a component not listed here can declare neither.
     */
    private const ACTIVITY_MINIMUMS = [
        'mod_airoleplay' => 2026121400,
        'mod_aiviva' => 2026121400,
        'mod_peerreviewstudio' => 2026121400,
        'mod_ailivesession' => 2026121400,
        'mod_decisionarena' => 2026121400,
        'local_forumia' => 2026121400,
        'local_rsmaxtutor' => 2026121400,
    ];

    /** @var array Contract 2: add-on name (the reserved infix of its component) => module it attaches to. */
    public const ADDON_TARGETS = ['forumia' => 'forum', 'aitutor' => 'assign'];

    /** @var array|null Result of the last load: ['key' => ..., 'tools' => ..., 'report' => ...]. */
    private static ?array $loaded = null;

    /**
     * @var array Components added by unit tests: component => [infix, minimum, declaration file, installed version,
     *      minimum for activity types and add-ons (optional, null when absent)].
     */
    private static array $testcomponents = [];

    /**
     * The whitelist, with the components added by unit tests.
     *
     * @return array Component => [infix, minimum version or null].
     */
    public static function components(): array {
        $components = self::COMPONENTS;
        foreach (self::$testcomponents as $component => $entry) {
            $components[$component] = [$entry[0], $entry[1]];
        }
        return $components;
    }

    /**
     * Reserved infixes, one per whitelisted component.
     *
     * @return string[] Component => infix.
     */
    public static function infixes(): array {
        return array_map(static fn(array $entry): string => $entry[0], self::components());
    }

    /**
     * Accepted extension tools.
     *
     * @return string[] Tool name => class.
     */
    public static function tools(): array {
        return self::load()['tools'];
    }

    /**
     * Accepted activity types of contract 2 (amendment 4). The type registry adds the core types and filters by
     * availability and by the module being enabled.
     *
     * @return string[] Type (module name) => class extending activity_type.
     */
    public static function activity_types(): array {
        return self::load()['types'];
    }

    /**
     * Accepted activity add-ons of contract 2 (amendment 4).
     *
     * @return string[] Add-on name => class extending activity_addon.
     */
    public static function activity_addons(): array {
        return self::load()['addons'];
    }

    /**
     * Minimum version of a component for its activity types and add-ons, or null when not open.
     *
     * @param string $component Component name.
     * @return int|null
     */
    private static function activity_minimum(string $component): ?int {
        if (isset(self::$testcomponents[$component])) {
            return self::$testcomponents[$component][4] ?? null;
        }
        return self::ACTIVITY_MINIMUMS[$component] ?? null;
    }

    /**
     * Component that declared an accepted tool, or null.
     *
     * @param string $name Tool name.
     * @return string|null
     */
    public static function component_of(string $name): ?string {
        return self::load()['owners'][$name] ?? null;
    }

    /**
     * What was found for every whitelisted component, for the diagnostics page.
     *
     * @return array Component => ['status' => string, 'version' => int|null, 'catalog' => int|null,
     *               'tools' => string[], 'activity_types' => string[], 'activity_addons' => string[],
     *               'rejected' => [name => reason]]. Refused types and add-ons are keyed 'type:NAME' and 'addon:NAME'.
     */
    public static function report(): array {
        return self::load()['report'];
    }

    /**
     * The catalogue of one component, as written to its pluginiaconnect/tools.json.
     *
     * @param string $component Component name.
     * @return array|null Null when the component declares nothing that was accepted.
     */
    public static function catalog(string $component): ?array {
        $report = self::report()[$component] ?? null;
        if ($report === null || $report['status'] !== 'loaded') {
            return null;
        }
        $tools = [];
        foreach ($report['tools'] as $name) {
            $tools[] = tool_registry::catalog_entry(self::tools()[$name]);
        }
        return [
            'format' => self::CATALOG_FORMAT,
            'component' => $component,
            'catalog' => $report['catalog'],
            'tools' => $tools,
        ];
    }

    /**
     * The catalogue of one component as the exact text of its file.
     *
     * @param string $component Component name.
     * @return string|null
     */
    public static function catalog_json(string $component): ?string {
        $catalog = self::catalog($component);
        return $catalog === null ? null
            : json_encode($catalog, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    }

    /**
     * Adds components for unit tests of the loader. Refused outside PHPUnit.
     *
     * @param array $components Component => [infix, minimum version, absolute path of its declaration file,
     *                          installed version (default 1), minimum version for activity types and add-ons
     *                          (contract 2; default null, not open)].
     * @return void
     */
    public static function set_test_components(array $components): void {
        if (!defined('PHPUNIT_TEST') || !PHPUNIT_TEST) {
            throw new \coding_exception('Test components can only be added by unit tests.');
        }
        self::$testcomponents = $components;
        self::$loaded = null;
    }

    /**
     * Forgets the result of the last load.
     *
     * @return void
     */
    public static function reset(): void {
        self::$loaded = null;
    }

    /**
     * Loads every whitelisted component, once per request and set of installed versions.
     *
     * @return array
     */
    private static function load(): array {
        $versions = [];
        foreach (array_keys(self::components()) as $component) {
            $versions[$component] = self::installed_version($component);
        }
        $key = sha1(json_encode([$versions, array_keys(self::$testcomponents)]));
        if (self::$loaded !== null && self::$loaded['key'] === $key) {
            return self::$loaded;
        }
        $base = tool_registry::base();
        $tools = [];
        $owners = [];
        $types = [];
        $addons = [];
        $report = [];
        foreach (self::components() as $component => [$infix, $minimum]) {
            $entry = ['status' => 'not_installed', 'version' => $versions[$component], 'catalog' => null, 'tools' => [],
                'activity_types' => [], 'activity_addons' => [], 'rejected' => []];
            if ($versions[$component] !== null) {
                $entry = self::load_component($component, $infix, $minimum, $versions[$component], $base + $tools, $entry);
                foreach ($entry['accepted'] ?? [] as $name => $class) {
                    $tools[$name] = $class;
                    $owners[$name] = $component;
                }
                $types += $entry['acceptedtypes'] ?? [];
                $addons += $entry['acceptedaddons'] ?? [];
                unset($entry['accepted'], $entry['acceptedtypes'], $entry['acceptedaddons']);
            }
            $report[$component] = $entry;
        }
        self::$loaded = ['key' => $key, 'tools' => $tools, 'owners' => $owners, 'types' => $types, 'addons' => $addons,
            'report' => $report];
        return self::$loaded;
    }

    /**
     * Installed version of a component, or null when it is not installed.
     *
     * @param string $component Component name.
     * @return int|null
     */
    private static function installed_version(string $component): ?int {
        if (isset(self::$testcomponents[$component])) {
            return (int) (self::$testcomponents[$component][3] ?? 1);
        }
        if (\core_component::get_component_directory($component) === null) {
            return null;
        }
        $version = get_config($component, 'version');
        return $version === false || $version === null ? null : (int) $version;
    }

    /**
     * Path of the declaration file of a component.
     *
     * @param string $component Component name.
     * @return string|null
     */
    private static function declaration_file(string $component): ?string {
        if (isset(self::$testcomponents[$component])) {
            return self::$testcomponents[$component][2];
        }
        $dir = \core_component::get_component_directory($component);
        return $dir === null ? null : $dir . '/db/pluginiaconnect.php';
    }

    /**
     * Validates the declaration of one installed component.
     *
     * @param string $component Component name.
     * @param string $infix Reserved infix.
     * @param int|null $minimum Minimum version, null when its batch is not open.
     * @param int $version Installed version.
     * @param array $taken Names already in use: base catalogue and earlier extensions.
     * @param array $entry Report entry to complete.
     * @return array Report entry, with 'accepted' => [name => class].
     */
    private static function load_component(
        string $component,
        string $infix,
        ?int $minimum,
        int $version,
        array $taken,
        array $entry
    ): array {
        $file = self::declaration_file($component);
        if ($file === null || !is_readable($file)) {
            $entry['status'] = 'no_declaration';
            return $entry;
        }
        // Tools and, from contract 2, activity types and add-ons open separately, each from its own minimum version.
        $activityminimum = self::activity_minimum($component);
        $toolsopen = $minimum !== null && $version >= $minimum;
        $activityopen = $activityminimum !== null && $version >= $activityminimum;
        if (!$toolsopen && !$activityopen) {
            $entry['status'] = $minimum === null && $activityminimum === null ? 'not_accepted_yet' : 'version_too_old';
            return $entry;
        }
        try {
            $declaration = self::read_declaration($file);
        } catch (\Throwable $e) {
            $declaration = null;
        }
        $contract = is_array($declaration) ? ($declaration['contract'] ?? null) : null;
        if (
            !is_array($declaration) || !in_array($contract, self::CONTRACTS, true)
            || !is_int($declaration['catalog'] ?? null) || !is_array($declaration['tools'] ?? null)
            || !is_array($declaration['activity_types'] ?? []) || !is_array($declaration['activity_addons'] ?? [])
        ) {
            $entry['status'] = 'invalid_declaration';
            return $entry;
        }
        $entry['status'] = 'loaded';
        $entry['catalog'] = $declaration['catalog'];
        $accepted = [];
        foreach ($declaration['tools'] as $name => $class) {
            $name = (string) $name;
            try {
                $problems = $toolsopen ? self::check_entry($component, $infix, $name, $class, $taken + $accepted)
                    : ['the tools of this component are not accepted yet'];
            } catch (\Throwable $e) {
                $problems = ['the definition could not be read'];
            }
            if ($problems) {
                // Kept for the diagnostics page of the connector, which lists every refusal with its reason.
                $entry['rejected'][substr($name, 0, 64)] = implode('; ', $problems);
                continue;
            }
            $accepted[$name] = ltrim($class, '\\');
            $entry['tools'][] = $name;
        }
        $entry['accepted'] = $accepted;

        // Contract 2 (amendment 4): activity types and add-ons.
        $entry['acceptedtypes'] = [];
        $entry['acceptedaddons'] = [];
        foreach (['activity_types' => 'type', 'activity_addons' => 'addon'] as $key => $kind) {
            foreach ($declaration[$key] ?? [] as $name => $class) {
                $name = (string) $name;
                try {
                    if ($contract < 2) {
                        $problems = ['activity types and add-ons need contract 2'];
                    } else if (!$activityopen) {
                        $problems = ['the activity types and add-ons of this component are not accepted yet'];
                    } else if ($kind === 'type') {
                        $problems = self::check_activity_type($component, $name, $class);
                    } else {
                        $problems = self::check_activity_addon($component, $infix, $name, $class);
                    }
                } catch (\Throwable $e) {
                    $problems = ['the definition could not be read'];
                }
                if ($problems) {
                    $entry['rejected'][$kind . ':' . substr($name, 0, 64)] = implode('; ', $problems);
                    continue;
                }
                $entry[$kind === 'type' ? 'acceptedtypes' : 'acceptedaddons'][$name] = ltrim($class, '\\');
                $entry[$key][] = $name;
            }
        }
        return $entry;
    }

    /**
     * Reasons why one declared activity type is refused (contract 2).
     *
     * @param string $component Component that declares it.
     * @param string $type Declared type.
     * @param mixed $class Declared class.
     * @return string[] Empty when the type is accepted.
     */
    public static function check_activity_type(string $component, string $type, $class): array {
        $problems = [];
        if (!str_starts_with($component, 'mod_') || $type !== substr($component, 4)) {
            $problems[] = 'a component may only declare the activity type named like its own module';
        }
        $problems = array_merge($problems, self::class_problems($component, $class, activity_type::class));
        if ($problems) {
            return $problems;
        }
        $class = ltrim($class, '\\');
        if ($class::modname() !== $type) {
            $problems[] = 'modname() does not match the declared type';
        }
        return array_merge($problems, rules::settings_schema_problems($class::settings_schema()));
    }

    /**
     * Reasons why one declared activity add-on is refused (contract 2).
     *
     * @param string $component Component that declares it.
     * @param string $infix Reserved infix of the component.
     * @param string $name Declared add-on name.
     * @param mixed $class Declared class.
     * @return string[] Empty when the add-on is accepted.
     */
    public static function check_activity_addon(string $component, string $infix, string $name, $class): array {
        $problems = [];
        if ($name !== $infix || !isset(self::ADDON_TARGETS[$name])) {
            $problems[] = 'only local_forumia (forumia) and local_rsmaxtutor (aitutor) may declare an add-on, named like '
                . 'their reserved infix';
        }
        $problems = array_merge($problems, self::class_problems($component, $class, activity_addon::class));
        if ($problems) {
            return $problems;
        }
        $class = ltrim($class, '\\');
        if ($class::name() !== $name) {
            $problems[] = 'name() does not match the declared name';
        }
        if ($class::target() !== self::ADDON_TARGETS[$name]) {
            $problems[] = "target() must be '" . self::ADDON_TARGETS[$name] . "'";
        }
        return array_merge($problems, rules::settings_schema_problems($class::settings_schema()));
    }

    /**
     * Reasons why a declared class of contract 2 is refused: outside the namespace of its component, missing, or not
     * extending the base class.
     *
     * @param string $component Component that declares it.
     * @param mixed $class Declared class.
     * @param string $base Base class it must extend.
     * @return string[]
     */
    private static function class_problems(string $component, $class, string $base): array {
        if (!is_string($class) || !str_starts_with(ltrim($class, '\\'), $component . '\\pluginiaconnect\\')) {
            return ["the class is not in the namespace {$component}\\pluginiaconnect"];
        }
        $class = ltrim($class, '\\');
        if (!class_exists($class)) {
            return ['the class does not exist'];
        }
        if (!is_subclass_of($class, $base)) {
            return ['the class does not extend a base class of the extension point'];
        }
        return [];
    }

    /**
     * Reads a declaration file in its own scope. The file only sets $extension.
     *
     * @param string $file Absolute path.
     * @return mixed
     */
    private static function read_declaration(string $file) {
        $extension = null;
        require($file);
        return $extension;
    }

    /**
     * Reasons why one declared tool is refused.
     *
     * @param string $component Component that declares it.
     * @param string $infix Reserved infix of the component.
     * @param string $name Declared name.
     * @param mixed $class Declared class.
     * @param array $taken Names already in use.
     * @return string[] Empty when the tool is accepted.
     */
    public static function check_entry(string $component, string $infix, string $name, $class, array $taken): array {
        $problems = rules::name_problems($name);
        if (!rules::has_segment($name, $infix)) {
            $problems[] = "the name does not carry the reserved infix '{$infix}'";
        }
        foreach (self::infixes() as $owner => $other) {
            if ($owner !== $component && rules::has_segment($name, $other)) {
                $problems[] = "the name carries the infix of {$owner}";
            }
        }
        if (isset($taken[$name])) {
            $problems[] = 'the name is already in use';
        }
        if (!is_string($class) || !str_starts_with(ltrim($class, '\\'), $component . '\\pluginiaconnect\\')) {
            $problems[] = "the class is not in the namespace {$component}\\pluginiaconnect";
            return $problems;
        }
        $class = ltrim($class, '\\');
        if (!class_exists($class)) {
            $problems[] = 'the class does not exist';
            return $problems;
        }
        $isread = is_subclass_of($class, read_tool::class);
        $iswrite = is_subclass_of($class, write_tool::class);
        if (!$isread && !$iswrite) {
            $problems[] = 'the class does not extend a base class of the extension point';
            return $problems;
        }
        if ($class::name() !== $name) {
            $problems[] = 'name() does not match the declared name';
        }
        $requirement = $class::requirement();
        $problems = array_merge($problems, rules::requirement_problems($requirement, $isread));
        $definition = tool_registry::describe($class);
        $problems = array_merge($problems, rules::schema_problems($definition, true, $requirement->write));
        if (($definition['annotations']['readOnlyHint'] ?? null) === $requirement->write) {
            $problems[] = 'readOnlyHint does not match the kind of tool';
        }
        return array_values(array_unique($problems));
    }
}
