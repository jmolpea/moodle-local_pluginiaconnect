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

namespace local_pluginiaconnect\local\build\type;

use local_pluginiaconnect\local\build\activity_service;

/**
 * Subsection (mod_subsection) as a type of the course-building connection (amendment 4, section 3.2).
 *
 * A subsection is a module that owns a section delegated to it (course_sections.component = 'mod_subsection', itemid =
 * the instance): subsection_add_instance() creates that section with the name, visibility and restrictions of the
 * module. Its only own fields are the common 'name' and 'visible'; the activities inside it go under 'activities' of
 * the activity (activity_service creates them in the delegated section) or are created later in the number of that
 * section. Offered from Moodle 5.0 (D27): the module of 4.5 is an early version that the site may not even enable, and
 * it is not listed there.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class subsection extends \local_pluginiaconnect\extension\activity_type {
    /**
     * Module name.
     *
     * @return string
     */
    public static function modname(): string {
        return 'subsection';
    }

    /**
     * Short English title.
     *
     * @return string
     */
    public static function title(): string {
        return 'Subsection';
    }

    /**
     * English guidance for an instructional designer.
     *
     * @return string
     */
    public static function purpose(): string {
        return 'A collapsible group of activities inside a section, with its own name, visibility and access '
            . "restrictions. Choose it to split a long unit into lessons or steps; put its activities under 'activities'. "
            . 'A subsection cannot hold another subsection.';
    }

    /**
     * Only the common fields: there are no settings.
     *
     * @return array
     */
    public static function settings_schema(): array {
        return ['type' => 'object', 'additionalProperties' => false, 'properties' => []];
    }

    /**
     * Only from Moodle 5.0, where the module exists in its stable form.
     *
     * @return bool
     */
    public static function available(): bool {
        global $CFG;
        return (int) $CFG->branch >= 500 && file_exists($CFG->dirroot . '/mod/subsection/lib.php');
    }

    /**
     * Nothing to add: subsection_add_instance() takes the name and visibility of the module.
     *
     * @param array $settings Settings sent (none).
     * @param \stdClass $moduleinfo Module data.
     * @param \stdClass $course Course.
     * @param \cm_info|null $cm Existing module on an update.
     * @return void
     */
    public function to_moduleinfo(array $settings, \stdClass $moduleinfo, \stdClass $course, ?\cm_info $cm): void {
    }

    /**
     * Nothing of its own to read.
     *
     * @param \cm_info $cm Course module.
     * @return array
     */
    public function current(\cm_info $cm): array {
        return [];
    }

    /**
     * Whether an activity inside it holds data of users. An activity of a type outside the whitelist cannot be checked
     * and counts as holding data.
     *
     * @param \cm_info $cm Course module.
     * @return bool
     */
    public function has_user_data(\cm_info $cm): bool {
        $section = activity_service::subsection_section($cm);
        if ($section === null) {
            return false;
        }
        $modinfo = get_fast_modinfo($cm->course);
        foreach ($modinfo->sections[$section->section] ?? [] as $cmid) {
            $child = $modinfo->get_cm((int) $cmid);
            $type = activity_service::type_for($child->modname);
            if ($type === null || $type->has_user_data($child)) {
                return true;
            }
        }
        return false;
    }
}
