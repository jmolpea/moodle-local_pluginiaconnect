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

/**
 * Base class of an add-on that a Pluginia plugin attaches to an activity of another module (amendment 4, E4-4,
 * section 4): Forumia on forums, AI Tutor on assignments.
 *
 * Part of the stable contract of the extension point, version 2. Only local_forumia ('forumia', on 'forum') and
 * local_rsmaxtutor ('aitutor', on 'assign') may declare one, in db/pluginiaconnect.php under 'activity_addons', named
 * like their reserved infix, with the class in classes/pluginiaconnect/. The connector validates the closed schema,
 * checks the capabilities, builds the summary and calls apply() in the same transaction as the activity.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
abstract class activity_addon {
    /**
     * Add-on name, e.g. 'forumia' (the reserved infix of the component).
     *
     * @return string
     */
    abstract public static function name(): string;

    /**
     * Module name it attaches to, e.g. 'forum'.
     *
     * @return string
     */
    abstract public static function target(): string;

    /**
     * Short English title shown to the assistant.
     *
     * @return string
     */
    abstract public static function title(): string;

    /**
     * English guidance: what it adds to the activity and when a designer should use it, 1–4 sentences.
     *
     * @return string
     */
    abstract public static function purpose(): string;

    /**
     * JSON schema (object, additionalProperties false) of the settings of the add-on.
     *
     * @return array
     */
    abstract public static function settings_schema(): array;

    /**
     * Whether the add-on can be used on this site (plugin settings, licence).
     *
     * @return bool
     */
    public static function available(): bool {
        return true;
    }

    /**
     * Extra validation beyond the schema; throws \local_pluginiaconnect\local\tool\tool_exception('validation_error', …).
     *
     * @param array $settings Settings sent by the caller, already checked against settings_schema().
     * @param \cm_info $cm The activity it attaches to.
     * @return void
     */
    public function validate(array $settings, \cm_info $cm): void {
    }

    /**
     * Applies the settings to the activity (creates or updates the add-on's own records).
     *
     * @param array $settings Settings sent by the caller, validated.
     * @param \cm_info $cm The activity it attaches to.
     * @return void
     */
    abstract public function apply(array $settings, \cm_info $cm): void;

    /**
     * Plain-text lines for the summary shown before confirming or approving (no HTML, no secrets).
     *
     * @param array $settings Settings sent by the caller, validated.
     * @return string[]
     */
    public function describe(array $settings): array {
        return [];
    }

    /**
     * Current values of the settings, with the keys of settings_schema(), for get_course_structure.
     *
     * @param \cm_info $cm The activity it attaches to.
     * @return array
     */
    public function current(\cm_info $cm): array {
        return [];
    }
}
