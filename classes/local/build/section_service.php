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

use core_courseformat\formatactions;
use local_pluginiaconnect\local\guardrail\text_sanitizer;
use local_pluginiaconnect\local\tool\tool_exception;

/**
 * Course sections of the course-building connection (amendment 4): B7 create_section, B8 update_section and the
 * sections of a plan.
 *
 * It uses the section actions of core_courseformat (formatactions::section()), which exist in Moodle 4.5 and 5.x; a
 * move uses sectionactions::move_at() where it exists (5.0+) and move_section_to() in 4.5, where move_at() does not
 * exist yet. Sections delegated to a component (subsections, Moodle 5.0+) are not touched here.
 *
 * It never opens a transaction of its own. Capabilities are checked with require_capability() on the course context:
 * moodle/course:update always, moodle/course:sectionvisibility to hide or show, moodle/course:movesections to move.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class section_service {
    /** @var int Characters of a section name (the column holds 255 in Moodle 4.5). */
    public const MAX_NAME = 255;
    /** @var string[] Members of a section object. */
    private const MEMBERS = ['name', 'summary', 'visible', 'availability', 'position'];

    /**
     * JSON schema of the fields of a section.
     *
     * @param bool $forupdate True for update_section: availability may be null (removes the restriction) and
     *                        position moves the section instead of placing a new one.
     * @return array Object schema.
     */
    public static function schema(bool $forupdate): array {
        $availability = availability::schema();
        if ($forupdate) {
            $availability['type'] = ['object', 'null'];
            $availability['description'] .= ' null removes the restriction.';
        }
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'name' => [
                    'type' => 'string', 'maxLength' => self::MAX_NAME,
                    'description' => $forupdate
                        ? "New name of the section, plain text; '' restores the default name of the course format."
                        : 'Name of the section, plain text. Without it the course format names it (Topic 3, a week...).',
                ],
                'summary' => [
                    'type' => 'string', 'maxLength' => limits::MAX_HTML_CHARS,
                    'description' => "Summary shown at the top of the section, as HTML (cleaned by the site); '' empties it. "
                        . 'Images only from https addresses.',
                ],
                'visible' => [
                    'type' => 'boolean',
                    'description' => $forupdate
                        ? 'Whether students see the section; hiding it also hides its activities.'
                        : 'Whether students see the section; true by default.',
                ],
                'availability' => $availability,
                'position' => [
                    'type' => 'integer', 'minimum' => 1,
                    'description' => $forupdate
                        ? 'Moves the section to this position (1 is the first section after the general one).'
                        : 'Position of the new section (1 is the first after the general one); at the end by default.',
                ],
            ],
        ];
    }

    /**
     * Checks a new section, or the changes to a section, without resolving the refs of the plan. Positions are checked
     * as for a new section: update_section also calls validate_update().
     *
     * @param array $section Section fields (schema()).
     * @param \stdClass $course Course; with no id when the plan creates it, then no capability nor position is checked.
     * @param array $knownrefs Refs of the plan that will exist when the restriction is applied.
     * @param string $path Path of the section, e.g. 'sections[2]'.
     * @return void
     * @throws tool_exception validation_error, or required_capability_exception.
     */
    public static function validate(array $section, \stdClass $course, array $knownrefs, string $path): void {
        self::check_fields($section, $course, $knownrefs, $path);
        if (empty($course->id)) {
            return;
        }
        $context = \context_course::instance((int) $course->id);
        require_capability('moodle/course:update', $context);
        if (array_key_exists('visible', $section) && $section['visible'] === false) {
            require_capability('moodle/course:sectionvisibility', $context);
        }
        if (isset($section['position']) && $section['position'] > self::count_listed((int) $course->id) + 1) {
            throw self::error(self::join($path, 'position'), 'must be at most ' . (self::count_listed((int) $course->id) + 1)
                . ', the position after the last section.');
        }
    }

    /**
     * Checks the changes to an existing section: what validate() checks plus the rules of the section itself (the
     * general section cannot be hidden, restricted nor moved; a section of a subsection is changed through its
     * activity) and the capabilities of the change.
     *
     * @param \stdClass $course Course.
     * @param \section_info $target Section to change.
     * @param array $changes Changes (schema(true)); at least one.
     * @param array $knownrefs Refs of the plan that will exist.
     * @param string $path Path of the changes; '' at the top level of a tool.
     * @return void
     */
    public static function validate_update(
        \stdClass $course,
        \section_info $target,
        array $changes,
        array $knownrefs,
        string $path
    ): void {
        if (!$changes) {
            throw self::error($path, 'nothing to change: send at least one of ' . implode(', ', self::MEMBERS) . '.');
        }
        if ((int) $target->course !== (int) $course->id) {
            throw new tool_exception('not_found', 'The section was not found in this course.');
        }
        if ($target->is_delegated()) {
            throw new tool_exception('conflict', 'This section belongs to a subsection activity; change that activity '
                . 'instead.');
        }
        self::check_fields($changes, $course, $knownrefs, $path);
        if ((int) $target->section === 0) {
            foreach (['visible' => 'hidden or shown', 'availability' => 'restricted', 'position' => 'moved'] as $key => $what) {
                if (array_key_exists($key, $changes)) {
                    throw self::error(self::join($path, $key), "the general section cannot be {$what}.");
                }
            }
        }
        $context = \context_course::instance((int) $course->id);
        require_capability('moodle/course:update', $context);
        if (array_key_exists('visible', $changes) && (bool) $changes['visible'] !== (bool) $target->visible) {
            require_capability('moodle/course:sectionvisibility', $context);
        }
        if (array_key_exists('position', $changes)) {
            $count = self::count_listed((int) $course->id);
            if ($changes['position'] > $count) {
                throw self::error(self::join($path, 'position'), "must be at most {$count}, the number of sections.");
            }
            if ((int) $changes['position'] !== (int) $target->section) {
                require_capability('moodle/course:movesections', $context);
            }
        }
    }

    /**
     * Plain-text lines describing a new section or the changes to one.
     *
     * @param array $section Section fields (validated).
     * @return string[]
     */
    public static function describe(array $section): array {
        $lines = [];
        if (array_key_exists('name', $section)) {
            $name = self::name((string) $section['name']);
            $lines[] = $name === '' ? 'Name: the default of the course format.' : "Name: '{$name}'.";
        }
        if (array_key_exists('summary', $section)) {
            $text = text_sanitizer::to_plain((string) $section['summary']);
            $lines[] = $text === '' ? 'Summary: empty.' : 'Summary: ' . \core_text::strlen($text) . ' characters of text.';
        }
        if (array_key_exists('visible', $section)) {
            $lines[] = 'Visible to students: ' . ($section['visible'] ? 'yes' : 'no, hidden with its activities') . '.';
        }
        if (array_key_exists('position', $section)) {
            $lines[] = 'Position: ' . (int) $section['position'] . '.';
        }
        if (array_key_exists('availability', $section)) {
            if ($section['availability'] === null || $section['availability'] === []) {
                $lines[] = 'Restriction of access: none.';
            } else if (is_array($section['availability'])) {
                foreach (availability::describe($section['availability']) as $line) {
                    $lines[] = 'Restriction: ' . $line;
                }
            }
        }
        return $lines;
    }

    /**
     * Creates a section at the end of the course (or at 'position') and records that the connector created it.
     *
     * @param \stdClass $course Course record.
     * @param array $section Section fields (validated).
     * @param array $refs Plan ref => cmid of activities that already exist.
     * @param int $userid User the assistant acts for.
     * @param int|null $actionid Confirmed or approved action, if any.
     * @param string $tool Name of the tool.
     * @return \section_info The new section.
     */
    public static function create(
        \stdClass $course,
        array $section,
        array $refs,
        int $userid,
        ?int $actionid,
        string $tool
    ): \section_info {
        self::validate($section, $course, array_keys($refs), '');
        $fields = self::fields($section, $course, $refs, '');
        $position = isset($section['position']) ? (int) $section['position'] : 0;
        if ($position > self::count_listed((int) $course->id)) {
            // One past the last section is the end.
            $position = 0;
        }
        $record = formatactions::section($course)->create($position);
        $info = self::section_by_id($course, (int) $record->id);
        if ($fields) {
            formatactions::section($course)->update($info, $fields);
            $info = self::section_by_id($course, (int) $record->id);
        }
        provenance::record(provenance::SECTION, (int) $info->id, (int) $course->id, $userid, $actionid, $tool);
        return $info;
    }

    /**
     * Reuses an existing blank section (a new course comes with empty unnamed sections) for a section of a plan. It is
     * not recorded as created by the connector: the section existed before.
     *
     * @param \stdClass $course Course record.
     * @param \section_info $existing A section for which is_blank() is true.
     * @param array $section Section fields (validated); 'position' is ignored.
     * @param array $refs Plan ref => cmid of activities that already exist.
     * @return \section_info The section, refreshed.
     */
    public static function fill(\stdClass $course, \section_info $existing, array $section, array $refs): \section_info {
        if (!self::is_blank($existing) || (int) $existing->course !== (int) $course->id) {
            throw new tool_exception('conflict', 'The section to reuse is not empty.');
        }
        unset($section['position']);
        self::validate($section, $course, array_keys($refs), '');
        $fields = self::fields($section, $course, $refs, '');
        if ($fields) {
            formatactions::section($course)->update($existing, $fields);
        }
        return self::section_by_id($course, (int) $existing->id);
    }

    /**
     * Changes a section: name, summary, visibility, restriction and position.
     *
     * @param \stdClass $course Course record.
     * @param \section_info $section Section to change.
     * @param array $changes Changes (validated, schema(true)).
     * @param array $refs Plan ref => cmid of activities that already exist.
     * @return \section_info The section, refreshed.
     */
    public static function update(\stdClass $course, \section_info $section, array $changes, array $refs): \section_info {
        global $CFG, $DB;
        self::validate_update($course, $section, $changes, array_keys($refs), '');
        $fields = self::fields($changes, $course, $refs, '');
        $sectionid = (int) $section->id;
        if ($fields) {
            formatactions::section($course)->update($section, $fields);
        }
        if (array_key_exists('position', $changes)) {
            $info = self::section_by_id($course, $sectionid);
            $target = (int) $changes['position'];
            if ((int) $info->section !== $target) {
                $actions = formatactions::section($course);
                if (method_exists($actions, 'move_at')) {
                    $moved = $actions->move_at($info, $target);
                } else {
                    // Moodle 4.5: move_section_to() needs the course record (marker) and moves by section number.
                    require_once($CFG->dirroot . '/course/lib.php');
                    $record = $DB->get_record('course', ['id' => $course->id], '*', MUST_EXIST);
                    $moved = move_section_to($record, (int) $info->section, $target, true);
                }
                if (!$moved) {
                    throw self::error('position', 'the section cannot be moved there in this course format.');
                }
            }
        }
        return self::section_by_id($course, $sectionid);
    }

    /**
     * Whether a section is blank: not delegated, no name, no summary, no restriction and no activity.
     *
     * @param \section_info $section Section.
     * @return bool
     */
    public static function is_blank(\section_info $section): bool {
        if ($section->is_delegated()) {
            return false;
        }
        if ((string) $section->name !== '') {
            return false;
        }
        if (trim((string) $section->summary) !== '') {
            return false;
        }
        if (!empty($section->availability)) {
            return false;
        }
        return trim((string) $section->sequence) === '';
    }

    /**
     * Checks the fields of a section.
     *
     * @param array $section Fields.
     * @param \stdClass $course Course.
     * @param array $knownrefs Refs of the plan.
     * @param string $path Path of the section.
     * @return void
     */
    private static function check_fields(array $section, \stdClass $course, array $knownrefs, string $path): void {
        foreach (array_keys($section) as $key) {
            if (!in_array($key, self::MEMBERS, true)) {
                throw self::error($path, 'has an unknown member; the members are ' . implode(', ', self::MEMBERS) . '.');
            }
        }
        if (array_key_exists('name', $section)) {
            if (!is_string($section['name']) || \core_text::strlen($section['name']) > self::MAX_NAME) {
                throw self::error(self::join($path, 'name'), 'must be a text of at most ' . self::MAX_NAME . ' characters.');
            }
        }
        if (array_key_exists('summary', $section)) {
            if (!is_string($section['summary'])) {
                throw self::error(self::join($path, 'summary'), 'must be a string.');
            }
            html::clean($section['summary'], self::join($path, 'summary'));
        }
        if (array_key_exists('visible', $section) && !is_bool($section['visible'])) {
            throw self::error(self::join($path, 'visible'), 'must be true or false.');
        }
        if (array_key_exists('position', $section) && (!is_int($section['position']) || $section['position'] < 1)) {
            throw self::error(self::join($path, 'position'), 'must be an integer of at least 1.');
        }
        if (array_key_exists('availability', $section) && $section['availability'] !== null) {
            if (!is_array($section['availability'])) {
                throw self::error(self::join($path, 'availability'), 'must be an object.');
            }
            availability::validate($section['availability'], $course, $knownrefs, self::join($path, 'availability'));
        }
    }

    /**
     * Fields of the course_sections table for validated section fields.
     *
     * @param array $section Fields.
     * @param \stdClass $course Course.
     * @param array $refs Plan ref => cmid.
     * @param string $path Path of the section.
     * @return array
     */
    private static function fields(array $section, \stdClass $course, array $refs, string $path): array {
        $fields = [];
        if (array_key_exists('name', $section)) {
            $name = self::name((string) $section['name']);
            $fields['name'] = $name === '' ? null : $name;
        }
        if (array_key_exists('summary', $section)) {
            $fields['summary'] = html::clean((string) $section['summary'], self::join($path, 'summary'));
            $fields['summaryformat'] = FORMAT_HTML;
        }
        if (array_key_exists('visible', $section)) {
            $fields['visible'] = $section['visible'] ? 1 : 0;
        }
        if (array_key_exists('availability', $section)) {
            $fields['availability'] = is_array($section['availability'])
                ? availability::to_json($section['availability'], $course, $refs, self::join($path, 'availability'))
                : null;
        }
        return $fields;
    }

    /**
     * A section name as it will be stored: plain text without markup or invisible characters.
     *
     * @param string $name Name sent by the caller.
     * @return string
     */
    private static function name(string $name): string {
        return trim(clean_param(text_sanitizer::clean_plain($name, self::MAX_NAME), PARAM_TEXT));
    }

    /**
     * Number of sections listed on the course page after the general one (not delegated).
     *
     * @param int $courseid Course id.
     * @return int
     */
    private static function count_listed(int $courseid): int {
        global $DB;
        return $DB->count_records_select('course_sections', 'course = ? AND section > 0 AND component IS NULL', [$courseid]);
    }

    /**
     * A section of the course by id, from fresh course information.
     *
     * @param \stdClass $course Course.
     * @param int $sectionid Section id.
     * @return \section_info
     */
    private static function section_by_id(\stdClass $course, int $sectionid): \section_info {
        $info = get_fast_modinfo((int) $course->id)->get_section_info_by_id($sectionid);
        if (!$info) {
            throw new tool_exception('not_found', 'The section was not found in this course.');
        }
        return $info;
    }

    /**
     * Path of a member.
     *
     * @param string $path Path of the object.
     * @param string $key Member.
     * @return string
     */
    private static function join(string $path, string $key): string {
        return $path === '' ? $key : "{$path}.{$key}";
    }

    /**
     * A validation error naming a path.
     *
     * @param string $path Path.
     * @param string $message Message.
     * @return tool_exception
     */
    private static function error(string $path, string $message): tool_exception {
        return new tool_exception('validation_error', ($path === '' ? '' : $path . ': ') . $message);
    }
}
