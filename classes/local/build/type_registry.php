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

namespace local_pluginiaconnect\local\build;

use local_pluginiaconnect\extension\activity_addon;
use local_pluginiaconnect\extension\activity_type;
use local_pluginiaconnect\extension\loader;

/**
 * The whitelist of activity types the course-building connection can create and edit (amendment 4, E4-6), and the
 * add-ons it can attach to them.
 *
 * The core types live in classes/local/build/type/, one class per type named like its module; the types and add-ons of
 * the Pluginia plugins come from the extension loader (contract 2). A type is only offered when its class exists and
 * extends activity_type, its available() says yes, and its module is installed and enabled on the site. A type not in
 * this list cannot be created. Files are never involved (E4-10): resource, folder, scorm, h5pactivity and imscp are
 * not in the list.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class type_registry {
    /** @var string Namespace of the core types. */
    private const CORE_NAMESPACE = 'local_pluginiaconnect\\local\\build\\type\\';

    /** @var string[] Core types, in the order they are listed (section 3.2). */
    public const CORE_TYPES = ['page', 'url', 'label', 'book', 'assign', 'quiz', 'forum', 'choice', 'feedback', 'glossary',
        'lesson', 'workshop', 'subsection'];

    /**
     * Every type that can be created on this site: core types first, then those of the Pluginia plugins.
     *
     * @return string[] Type (module name) => class extending activity_type.
     */
    public static function all(): array {
        $candidates = [];
        foreach (self::CORE_TYPES as $type) {
            $candidates[$type] = self::CORE_NAMESPACE . $type;
        }
        // A Pluginia type never replaces a core one.
        $candidates += loader::activity_types();
        $enabled = self::enabled_modules();
        $types = [];
        foreach ($candidates as $type => $class) {
            if (
                isset($enabled[$type]) && class_exists($class) && is_subclass_of($class, activity_type::class)
                && $class::modname() === $type && $class::available()
            ) {
                $types[$type] = $class;
            }
        }
        return $types;
    }

    /**
     * Class of a type that can be created on this site.
     *
     * @param string $type Type (module name).
     * @return string|null Null when the type is not offered here.
     */
    public static function get(string $type): ?string {
        return self::all()[$type] ?? null;
    }

    /**
     * Add-ons that can be attached to an activity of a module on this site.
     *
     * @param string $modname Module name, e.g. 'forum'.
     * @return string[] Add-on name => class extending activity_addon.
     */
    public static function addons_for(string $modname): array {
        return array_filter(self::addons(), static fn(string $class): bool => $class::target() === $modname);
    }

    /**
     * Class of an add-on that can be used on this site.
     *
     * @param string $name Add-on name, e.g. 'forumia'.
     * @return string|null Null when the add-on is not offered here.
     */
    public static function addon(string $name): ?string {
        return self::addons()[$name] ?? null;
    }

    /**
     * Every add-on that can be used on this site: its class extends activity_addon, its available() says yes and the
     * module it attaches to is a type offered here.
     *
     * @return string[] Add-on name => class.
     */
    public static function addons(): array {
        $types = self::all();
        $addons = [];
        foreach (loader::activity_addons() as $name => $class) {
            if (
                class_exists($class) && is_subclass_of($class, activity_addon::class) && $class::name() === $name
                && isset($types[$class::target()]) && $class::available()
            ) {
                $addons[$name] = $class;
            }
        }
        return $addons;
    }

    /**
     * Modules installed and enabled on the site.
     *
     * @return array Module name => true.
     */
    private static function enabled_modules(): array {
        global $DB;
        $names = $DB->get_fieldset_select('modules', 'name', 'visible = 1');
        return array_fill_keys(array_map('strval', $names), true);
    }
}
