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

/**
 * Provenance of what the connector built (amendment 4, E4-11): which sections, activities and enrolment methods it
 * created, in which course, for which user and through which confirmed or approved action.
 *
 * It is the only source of E4-2: delete_built_item only removes an object recorded here. A record is written in the
 * same transaction as the object it describes, so a plan that is rolled back leaves no record behind.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class provenance {
    /** @var string Table name. */
    public const TABLE = 'local_pluginiaconnect_built';

    /** @var string A course section (course_sections.id). */
    public const SECTION = 'section';
    /** @var string An activity or resource (course_modules.id). */
    public const ACTIVITY = 'activity';
    /** @var string An enrolment method (enrol.id). */
    public const ENROL = 'enrol';

    /** @var string[] Every object type, in a fixed order. */
    public const TYPES = [self::SECTION, self::ACTIVITY, self::ENROL];

    /**
     * Records that the connector created an object. Recording the same object again updates its record.
     *
     * @param string $type One of the TYPES.
     * @param int $objectid Id of the section, course module or enrolment instance.
     * @param int $courseid Course it belongs to.
     * @param int $userid User the assistant acted for.
     * @param int|null $actionid Confirmed or approved action that created it (call_context::$actionid), if any.
     * @param string $tool Name of the tool that created it.
     * @return void
     */
    public static function record(string $type, int $objectid, int $courseid, int $userid, ?int $actionid, string $tool): void {
        global $DB;
        self::check_type($type);
        $record = (object) [
            'objecttype' => $type,
            'objectid' => $objectid,
            'courseid' => $courseid,
            'userid' => $userid,
            'actionid' => $actionid,
            'toolname' => \core_text::substr($tool, 0, 64),
            'timecreated' => time(),
        ];
        $existing = $DB->get_field(self::TABLE, 'id', ['objecttype' => $type, 'objectid' => $objectid]);
        if ($existing) {
            $record->id = (int) $existing;
            $DB->update_record(self::TABLE, $record);
            return;
        }
        $DB->insert_record(self::TABLE, $record);
    }

    /**
     * Whether the connector created an object.
     *
     * @param string $type One of the TYPES.
     * @param int $objectid Id of the section, course module or enrolment instance.
     * @return bool
     */
    public static function is_built(string $type, int $objectid): bool {
        global $DB;
        self::check_type($type);
        return $DB->record_exists(self::TABLE, ['objecttype' => $type, 'objectid' => $objectid]);
    }

    /**
     * Forgets an object, after it was deleted.
     *
     * @param string $type One of the TYPES.
     * @param int $objectid Id of the section, course module or enrolment instance.
     * @return void
     */
    public static function forget(string $type, int $objectid): void {
        global $DB;
        self::check_type($type);
        $DB->delete_records(self::TABLE, ['objecttype' => $type, 'objectid' => $objectid]);
    }

    /**
     * What the connector created in a course. A record may name an object that was deleted on the site since:
     * callers check that the object still exists.
     *
     * @param int $courseid Course id.
     * @return array Type => [object id => record (objecttype, objectid, courseid, userid, actionid, toolname,
     *               timecreated)], always with the three TYPES as keys.
     */
    public static function for_course(int $courseid): array {
        global $DB;
        $built = array_fill_keys(self::TYPES, []);
        $records = $DB->get_records(self::TABLE, ['courseid' => $courseid], 'id ASC');
        foreach ($records as $record) {
            if (isset($built[$record->objecttype])) {
                $built[$record->objecttype][(int) $record->objectid] = $record;
            }
        }
        return $built;
    }

    /**
     * Forgets everything the connector created in a course, when the course is deleted.
     *
     * @param int $courseid Course id.
     * @return void
     */
    public static function forget_course(int $courseid): void {
        global $DB;
        $DB->delete_records(self::TABLE, ['courseid' => $courseid]);
    }

    /**
     * Removes the link between a user and what the connector created for them (privacy API). The records stay, so the
     * connector still knows what it created, but they no longer name anybody.
     *
     * @param int $userid User id.
     * @return void
     */
    public static function anonymise_user(int $userid): void {
        global $DB;
        $DB->set_field(self::TABLE, 'userid', 0, ['userid' => $userid]);
    }

    /**
     * Fails on an unknown object type: a programming error, never data from the caller.
     *
     * @param string $type Object type.
     * @return void
     */
    private static function check_type(string $type): void {
        if (!in_array($type, self::TYPES, true)) {
            throw new \coding_exception('Unknown type of built object: ' . $type);
        }
    }
}
