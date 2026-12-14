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
 * Base class of a type of activity the course-building connection can create and edit (amendment 4, E4-6, section 4).
 *
 * Part of the stable contract of the extension point, version 2. The core types of the connector live in
 * classes/local/build/type/ and extend this class; a whitelisted Pluginia activity module declares its own type, named
 * like its module, in db/pluginiaconnect.php under 'activity_types', with the class in classes/pluginiaconnect/.
 *
 * A type only describes and maps fields: the connector validates the closed schema, checks the capabilities, cleans
 * every HTML field, builds the summary, runs add_moduleinfo() or update_moduleinfo() and records the provenance. A type
 * never exposes API keys, endpoints or system prompts of the site; instructions or rubrics written by the teacher may
 * be fields.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
abstract class activity_type {
    /**
     * Module name, e.g. 'airoleplay'.
     *
     * @return string
     */
    abstract public static function modname(): string;

    /**
     * Short English title shown to the assistant.
     *
     * @return string
     */
    abstract public static function title(): string;

    /**
     * English guidance: what it is for and when a designer should choose it, 1–4 sentences.
     *
     * @return string
     */
    abstract public static function purpose(): string;

    /**
     * JSON schema (object, additionalProperties false) of the fields under 'settings'.
     *
     * @return array
     */
    abstract public static function settings_schema(): array;

    /**
     * Names of the required settings.
     *
     * @return string[]
     */
    public static function required_settings(): array {
        return [];
    }

    /**
     * Whether this type takes 'questions' (only quiz).
     *
     * @return bool
     */
    public static function takes_questions(): bool {
        return false;
    }

    /**
     * Whether the type can be created on this site (version of Moodle, plugin settings).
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
     * @param \stdClass $course Course the activity is or will be in.
     * @return void
     */
    public function validate(array $settings, \stdClass $course): void {
    }

    /**
     * Writes the type's fields into the moduleinfo object passed to add_moduleinfo()/update_moduleinfo().
     * $moduleinfo already has course, section, modulename, name, intro, visible, completion and availability.
     * For an update, only the settings sent are present and $cm is the existing module.
     *
     * @param array $settings Settings sent by the caller, validated.
     * @param \stdClass $moduleinfo Module information being built.
     * @param \stdClass $course Course record.
     * @param \cm_info|null $cm Existing module on an update; null on a creation.
     * @return void
     */
    abstract public function to_moduleinfo(array $settings, \stdClass $moduleinfo, \stdClass $course, ?\cm_info $cm): void;

    /**
     * Runs after add_moduleinfo()/update_moduleinfo() for content kept outside the instance row (chapters, options…).
     *
     * @param array $settings Settings sent by the caller, validated.
     * @param \cm_info $cm The module just created or updated.
     * @param bool $created Whether it was just created.
     * @return void
     */
    public function after_save(array $settings, \cm_info $cm, bool $created): void {
    }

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
     * @param \cm_info $cm The module.
     * @return array
     */
    public function current(\cm_info $cm): array {
        return [];
    }

    /**
     * Whether the activity holds data of users (attempts, submissions, posts, grades): then it cannot be deleted.
     *
     * @param \cm_info $cm The module.
     * @return bool
     */
    abstract public function has_user_data(\cm_info $cm): bool;
}
