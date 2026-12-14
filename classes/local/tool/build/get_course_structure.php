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

namespace local_pluginiaconnect\local\tool\build;

use local_pluginiaconnect\extension\rules;
use local_pluginiaconnect\local\build\activity_service;
use local_pluginiaconnect\local\build\availability;
use local_pluginiaconnect\local\build\dates;
use local_pluginiaconnect\local\build\deletion;
use local_pluginiaconnect\local\build\enrolment_service;
use local_pluginiaconnect\local\build\provenance;
use local_pluginiaconnect\local\build\type_registry;
use local_pluginiaconnect\local\config;
use local_pluginiaconnect\local\guardrail\text_sanitizer;
use local_pluginiaconnect\local\policy\profile;
use local_pluginiaconnect\local\tool\base_tool;
use local_pluginiaconnect\local\tool\call_context;
use local_pluginiaconnect\local\tool\tool_definition;
use local_pluginiaconnect\local\tool\tool_exception;
use local_pluginiaconnect\local\tool\tool_requirement;
use local_pluginiaconnect\local\tool\tool_result;

/**
 * Amendment 4, B2: a course as it is, for editing it through the course-building connection: its settings, its
 * sections with their activities and its enrolment methods.
 *
 * Course-building connection (E4-5), scope build.read, teacher profile; the user also needs moodle/course:update or
 * moodle/course:manageactivities in the course (somebody who builds it). It changes nothing.
 *
 * Size. The output filter cuts every text at 4000 characters and every answer at the size limit of the site, and only
 * lets through declared members. So:
 * - sections come in pages ('section_from' and 'section_count', or the cursor): a page ends before the section that
 *   would take the answer over a share of the size limit, and 'next_section_from' says where to continue; a single
 *   section that does not fit loses its last activities, counted in 'activities_omitted';
 * - summaries come as a short plain-text excerpt with a 'summary_truncated' flag; HTML ('summary_html', 'intro_html')
 *   only with 'include_settings' or for one activity ('course_module_id'), and a text longer than fits in one field
 *   comes as null with a '_too_long' flag, never cut, so it is never sent back cut;
 * - the current values of the fields of a type (activity_type::current()) and of its add-ons have members chosen by
 *   each type, so they are returned as a list of fields with fixed members (name, value, values, fields, items), down
 *   to a fixed depth, like the schemas of list_activity_types. Only the members the type declares in its settings
 *   schema are returned, and never one whose name looks like a key, a secret or a prompt.
 *
 * Enrolment methods never carry keys or passwords: only whether one is set.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class get_course_structure extends base_tool {
    /** @var int Sections per page by default. */
    private const DEFAULT_SECTIONS = 10;
    /** @var int Most sections per page. */
    private const MAX_SECTIONS = 50;
    /** @var int Characters of the plain-text excerpt of a summary. */
    private const SUMMARY_CHARS = 300;
    /** @var int Longest text returned whole; a longer one is replaced by null and a flag (the filter cuts at 4000). */
    private const TEXT_MAX = 3900;
    /** @var int Depth of nested fields in the current values of a type. */
    private const DEPTH = 3;
    /** @var float Share of the response size limit the sections of one page may take. */
    private const BUDGET_SHARE = 0.8;
    /** @var int Longest chunk of a long text. */
    private const CHUNK_CHARS = 3800;
    /** @var string Pattern of a text field: intro_html, summary_html or a path under settings. */
    private const TEXT_FIELD_PATTERN = '^(intro_html|summary_html|settings(\.[a-z_][a-z0-9_]*(\[[0-9]{1,4}\])?){1,6})$';

    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'get_course_structure';
    }

    /**
     * Endpoint of the tool (amendment 4, E4-5).
     *
     * @return string
     */
    public static function endpoint(): string {
        return 'build';
    }

    /**
     * Tool definition.
     *
     * @return tool_definition
     */
    public static function definition(): tool_definition {
        return new tool_definition(
            self::name(),
            'Get course structure',
            'Returns a course as it is, for editing it: its settings, its sections (id, number, name, summary, '
                . 'visibility, access restriction) with their activities (cmid, type, name, visibility, completion, '
                . 'restriction, whether this connection created it and whether it holds data of students), and its '
                . "enrolment methods. Sections come in pages that fit in one answer; 'next_section_from' or "
                . "'next_cursor' continues. With 'include_settings' each activity also carries the current values of "
                . "the fields of its type and add-ons, and the summaries and descriptions come as HTML; with "
                . "'course_module_id' only that activity is returned, in full. A text too long for one answer comes "
                . "as null with a 'too_long' flag and is read in chunks with 'text_field' and 'text_offset'.",
            [
                'course_id' => [
                    'type' => 'integer', 'minimum' => 1,
                    'description' => "Course, as returned by 'search_courses' or 'list_my_courses'.",
                ],
                'section_from' => [
                    'type' => 'integer', 'minimum' => 0, 'maximum' => 10000,
                    'description' => 'Number of the first section to return (0 is the general section). Default 0.',
                ],
                'section_count' => [
                    'type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_SECTIONS,
                    'description' => 'Most sections to return; fewer when they would not fit in one answer. Default '
                        . self::DEFAULT_SECTIONS . '.',
                ],
                'cursor' => [
                    'type' => 'string', 'maxLength' => 200,
                    'description' => "Value of 'next_cursor' from a previous call, to continue from there; it replaces "
                        . "'section_from'.",
                ],
                'include_settings' => [
                    'type' => 'boolean',
                    'description' => 'Also return the current values of the fields of each activity and of its add-ons, '
                        . 'and the summaries and descriptions as HTML. Default false.',
                ],
                'course_module_id' => [
                    'type' => 'integer', 'minimum' => 1,
                    'description' => 'Return only this activity of the course (cmid), in full, instead of the sections.',
                ],
                'section_id' => [
                    'type' => 'integer', 'minimum' => 1,
                    'description' => "With text_field 'summary_html': the section (id, not number) whose summary to read.",
                ],
                'text_field' => [
                    'type' => 'string', 'maxLength' => 200, 'pattern' => self::TEXT_FIELD_PATTERN,
                    'description' => "A text that came with 'too_long', to read it in chunks: 'intro_html' or a path "
                        . "under 'settings' such as 'settings.content' or 'settings.chapters[3].content' (with "
                        . "'course_module_id'), or 'summary_html' (with 'section_id', or alone for the course summary).",
                ],
                'text_offset' => [
                    'type' => 'integer', 'minimum' => 0, 'maximum' => 10000000,
                    'description' => "Character where the chunk starts: 0, then the 'next_text_offset' of the previous "
                        . 'chunk. Default 0.',
                ],
            ],
            ['course_id'],
            [
                'type' => 'object',
                'properties' => [
                    'course' => ['type' => 'object', 'properties' => self::course_properties()],
                    'sections' => ['type' => 'array', 'items' => self::section_schema()],
                    'activity' => self::activity_schema(true),
                    'enrolment_methods' => ['type' => 'array', 'items' => self::enrolment_schema()],
                    'text' => [
                        'type' => 'object',
                        'description' => "With 'text_field': one chunk of that text.",
                        'properties' => [
                            'field' => ['type' => 'string'],
                            'text_chunk' => ['type' => 'string'],
                            'text_offset' => ['type' => 'integer'],
                            'next_text_offset' => ['type' => ['integer', 'null']],
                            'total_length' => ['type' => 'integer'],
                        ],
                    ],
                    'next_section_from' => [
                        'type' => ['integer', 'null'],
                        'description' => "Value of 'section_from' for the next page; null on the last one.",
                    ],
                ],
            ]
        );
    }

    /**
     * Requirements: the teacher profile and the read scope of the course-building connection (E4-8, E4-9). The
     * capability to edit the course is checked in execute(): either of two capabilities is enough.
     *
     * @return tool_requirement
     */
    public static function requirement(): tool_requirement {
        return new tool_requirement(profile::TEACHER, 'build.read');
    }

    /**
     * The course.
     *
     * @param array $args Validated arguments.
     * @return \context
     */
    public function resolve_context(array $args): \context {
        return \context_course::instance((int) self::course((int) $args['course_id'])->id);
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
        require_once($CFG->dirroot . '/course/lib.php');
        require_once($CFG->libdir . '/completionlib.php');
        require_once($CFG->libdir . '/enrollib.php');
        $course = self::course((int) $args['course_id']);
        $context = \context_course::instance((int) $course->id);
        if (!has_any_capability(['moodle/course:update', 'moodle/course:manageactivities'], $context)) {
            throw new tool_exception('permission_denied', 'You do not have permission to do this here.');
        }
        $modinfo = get_fast_modinfo($course);
        $built = provenance::for_course((int) $course->id);
        $full = !empty($args['include_settings']);
        $data = ['course' => self::course_data($course, $modinfo, $full)];

        if (isset($args['text_field'])) {
            $data['text'] = self::text_chunk($course, $modinfo, $args);
            return new tool_result($data, 1, null, 'course', (int) $course->id);
        }
        if (isset($args['section_id']) || isset($args['text_offset'])) {
            throw new tool_exception('validation_error', "'section_id' and 'text_offset' are only used with 'text_field'.");
        }

        if (isset($args['course_module_id'])) {
            $cms = $modinfo->get_cms();
            $cmid = (int) $args['course_module_id'];
            if (!isset($cms[$cmid]) || !empty($cms[$cmid]->deletioninprogress)) {
                throw new tool_exception('not_found', self::ITEM_NOT_FOUND);
            }
            $data['activity'] = self::activity_data($course, $modinfo, $cms[$cmid], true, $built, false);
            return new tool_result($data, 1, null, 'course_module', $cmid);
        }

        $data['enrolment_methods'] = self::enrolment_methods($course, $built);
        $start = isset($args['cursor']) && $args['cursor'] !== '' ? self::position($args) : (int) ($args['section_from'] ?? 0);
        $count = (int) ($args['section_count'] ?? self::DEFAULT_SECTIONS);
        $budget = (int) (config::int('maxresponsechars') * self::BUDGET_SHARE) - self::size($data);
        [$sections, $next] = self::sections_page($course, $modinfo, $built, $start, $count, $full, max(1000, $budget));
        $data['sections'] = $sections;
        $data['next_section_from'] = $next;
        return new tool_result(
            $data,
            count($sections),
            $next === null ? null : self::cursor($next),
            'course',
            (int) $course->id
        );
    }

    /**
     * Output fields: the closed list of the answer.
     *
     * @param string $profile Profile of the token.
     * @return array
     */
    public static function output_fields(string $profile): array {
        $activity = self::activity_spec(true);
        return [
            'course' => array_keys(self::course_properties()),
            'sections' => ['*' => ['id', 'number', 'name', 'summary', 'summary_truncated', 'summary_html',
                'summary_html_too_long', 'visible', 'restricted', 'availability' => self::availability_spec(),
                'built_by_connector', 'activity_count', 'activities_omitted', 'activities' => ['*' => $activity]]],
            'activity' => $activity,
            'enrolment_methods' => ['*' => array_keys(self::enrolment_schema()['properties'])],
            'text' => ['field', 'text_chunk', 'text_offset', 'next_text_offset', 'total_length'],
            'next_section_from',
        ];
    }

    /**
     * One chunk of a long text: the description or a setting of an activity, the summary of a section or of the
     * course. The whole text is built exactly as the field that came with 'too_long', so offsets are stable.
     *
     * @param \stdClass $course Course record.
     * @param \course_modinfo $modinfo Course information.
     * @param array $args Validated arguments.
     * @return array field, text_chunk, text_offset, next_text_offset, total_length.
     */
    private static function text_chunk(\stdClass $course, \course_modinfo $modinfo, array $args): array {
        $field = (string) $args['text_field'];
        if (!preg_match('/' . self::TEXT_FIELD_PATTERN . '/', $field)) {
            throw new tool_exception('validation_error', "'text_field' must be 'intro_html', 'summary_html' or a path under "
                . "'settings'.");
        }
        $context = \context_course::instance((int) $course->id);
        if ($field === 'summary_html') {
            if (isset($args['course_module_id'])) {
                throw new tool_exception('validation_error', "'summary_html' is read with 'section_id', or alone for the "
                    . "course; not with 'course_module_id'.");
            }
            if (isset($args['section_id'])) {
                $section = $modinfo->get_section_info_by_id((int) $args['section_id']);
                if (!$section) {
                    throw new tool_exception('not_found', self::ITEM_NOT_FOUND);
                }
                $text = self::full_html(file_rewrite_pluginfile_urls(
                    (string) $section->summary,
                    'pluginfile.php',
                    $context->id,
                    'course',
                    'section',
                    (int) $section->id
                ), $section->summaryformat, $context);
            } else {
                $text = self::full_html(file_rewrite_pluginfile_urls(
                    (string) $course->summary,
                    'pluginfile.php',
                    $context->id,
                    'course',
                    'summary',
                    null
                ), $course->summaryformat, $context);
            }
        } else {
            if (!isset($args['course_module_id']) || isset($args['section_id'])) {
                throw new tool_exception('validation_error', "'{$field}' is read with 'course_module_id'.");
            }
            $cms = $modinfo->get_cms();
            $cmid = (int) $args['course_module_id'];
            if (!isset($cms[$cmid]) || !empty($cms[$cmid]->deletioninprogress)) {
                throw new tool_exception('not_found', self::ITEM_NOT_FOUND);
            }
            $cm = $cms[$cmid];
            if ($field === 'intro_html') {
                $text = self::intro_text($cm);
            } else {
                $type = activity_service::type_for($cm->modname);
                if ($type === null) {
                    throw new tool_exception('not_found', "'{$field}': this activity has no such field.");
                }
                $text = self::setting_text(self::declared($type->current($cm), $type::settings_schema()), $field);
            }
            if ($text === null) {
                throw new tool_exception('not_found', "'{$field}': this activity has no such text.");
            }
        }
        $total = \core_text::strlen($text);
        $offset = (int) ($args['text_offset'] ?? 0);
        if ($offset > $total || ($offset === $total && $total > 0)) {
            throw new tool_exception('validation_error', "'text_offset' is past the end of the text ({$total} characters).");
        }
        $chunk = self::safe_chunk($text, $offset);
        $next = $offset + \core_text::strlen($chunk);
        return [
            'field' => $field,
            'text_chunk' => $chunk,
            'text_offset' => $offset,
            'next_text_offset' => $next < $total ? $next : null,
            'total_length' => $total,
        ];
    }

    /**
     * Up to CHUNK_CHARS characters of a text from an offset, ending outside a tag and outside an entity. Characters
     * are counted, not bytes, so a multibyte character is never split. When a tag alone is longer than a chunk, the
     * chunk ends where the size does.
     *
     * @param string $text Whole text.
     * @param int $offset Offset in characters.
     * @return string
     */
    private static function safe_chunk(string $text, int $offset): string {
        $chunk = \core_text::substr($text, $offset, self::CHUNK_CHARS);
        if ($offset + \core_text::strlen($chunk) >= \core_text::strlen($text)) {
            return $chunk;
        }
        $cut = $chunk;
        // Inside a tag: the last '<' has no '>' after it.
        $lt = strrpos($cut, '<');
        if ($lt !== false && strpos($cut, '>', $lt) === false) {
            $cut = substr($cut, 0, $lt);
        }
        // Inside an entity: an '&' followed only by entity characters up to the end.
        if (preg_match('/&#?[a-zA-Z0-9]{0,32}$/', $cut, $match, PREG_OFFSET_CAPTURE)) {
            $cut = substr($cut, 0, $match[0][1]);
        }
        // Byte cuts above only happen before an ASCII '<' or '&', so the result is still valid UTF-8.
        return $cut !== '' ? $cut : $chunk;
    }

    /**
     * A text under 'settings' by its path ('settings.content', 'settings.chapters[3].content'), only through members
     * the type declares and never through a name that looks like a key, a secret or a prompt.
     *
     * @param array $values Declared current values.
     * @param string $field Path, starting with 'settings.'.
     * @return string|null Null when there is no text there.
     */
    private static function setting_text(array $values, string $field): ?string {
        $node = $values;
        foreach (explode('.', substr($field, strlen('settings.'))) as $segment) {
            if (!preg_match('/^([a-z_][a-z0-9_]*)(?:\[([0-9]+)\])?$/', $segment, $parts) || self::forbidden_name($parts[1])) {
                return null;
            }
            if (!is_array($node) || array_is_list($node) || !array_key_exists($parts[1], $node)) {
                return null;
            }
            $node = $node[$parts[1]];
            if (isset($parts[2]) && $parts[2] !== '') {
                if (!is_array($node) || !array_is_list($node) || !array_key_exists((int) $parts[2], $node)) {
                    return null;
                }
                $node = $node[(int) $parts[2]];
            }
        }
        return is_string($node) ? $node : null;
    }

    /**
     * One page of sections: listed sections (not delegated to a subsection) from a number on, at most $count, and no
     * more than fit in the budget.
     *
     * @param \stdClass $course Course record.
     * @param \course_modinfo $modinfo Course information.
     * @param array $built What the connector built in the course (provenance::for_course()).
     * @param int $start Number of the first section.
     * @param int $count Most sections.
     * @param bool $full Whether to include settings and HTML.
     * @param int $budget Characters the sections may take.
     * @return array [sections, number of the next section or null]
     */
    private static function sections_page(
        \stdClass $course,
        \course_modinfo $modinfo,
        array $built,
        int $start,
        int $count,
        bool $full,
        int $budget
    ): array {
        $listed = [];
        foreach ($modinfo->get_section_info_all() as $section) {
            if (empty($section->component) && (int) $section->section >= $start) {
                $listed[] = $section;
            }
        }
        $items = [];
        $used = 0;
        foreach ($listed as $section) {
            if (count($items) >= $count) {
                return [$items, (int) $section->section];
            }
            $item = self::section_data($course, $modinfo, $section, $full, $built);
            $size = self::size($item);
            if ($items && $used + $size > $budget) {
                return [$items, (int) $section->section];
            }
            while ($size > $budget && $item['activities']) {
                // One section alone does not fit: its last activities are left out and counted.
                array_pop($item['activities']);
                $item['activities_omitted']++;
                $size = self::size($item);
            }
            $items[] = $item;
            $used += $size;
        }
        return [$items, null];
    }

    /**
     * The course: its settings, as course_service changes them.
     *
     * @param \stdClass $course Course record.
     * @param \course_modinfo $modinfo Course information.
     * @param bool $full Whether to include the summary as HTML.
     * @return array
     */
    private static function course_data(\stdClass $course, \course_modinfo $modinfo, bool $full): array {
        $context = \context_course::instance((int) $course->id);
        [$summary, $cut] = self::excerpt(self::plain_stored((string) $course->summary, $course->summaryformat, $context));
        $listed = 0;
        foreach ($modinfo->get_section_info_all() as $section) {
            $listed += empty($section->component) && (int) $section->section > 0 ? 1 : 0;
        }
        $data = [
            'id' => (int) $course->id,
            'full_name' => self::label(format_string((string) $course->fullname, true, ['context' => $context])),
            'short_name' => self::label(format_string((string) $course->shortname, true, ['context' => $context])),
            'category_id' => (int) $course->category,
            'format' => (string) $course->format,
            'summary' => $summary,
            'summary_truncated' => $cut,
            'start_date' => dates::iso((int) $course->startdate),
            'end_date' => dates::iso((int) $course->enddate),
            'visible' => (bool) $course->visible,
            'enable_completion' => !empty($course->enablecompletion),
            'show_grades' => !empty($course->showgrades),
            'show_activity_reports' => !empty($course->showreports),
            'forced_language' => (string) $course->lang,
            'section_count' => $listed,
            'url' => (new \moodle_url('/course/view.php', ['id' => $course->id]))->out(false),
        ];
        if ($full) {
            $html = file_rewrite_pluginfile_urls(
                (string) $course->summary,
                'pluginfile.php',
                $context->id,
                'course',
                'summary',
                null
            );
            [$data['summary_html'], $data['summary_html_too_long']] = self::html($html, $course->summaryformat, $context);
        }
        return $data;
    }

    /**
     * One section with its activities.
     *
     * @param \stdClass $course Course record.
     * @param \course_modinfo $modinfo Course information.
     * @param \section_info $section Section.
     * @param bool $full Whether to include settings and HTML.
     * @param array $built What the connector built in the course.
     * @return array
     */
    private static function section_data(
        \stdClass $course,
        \course_modinfo $modinfo,
        \section_info $section,
        bool $full,
        array $built
    ): array {
        $context = \context_course::instance((int) $course->id);
        [$summary, $cut] = self::excerpt(self::plain_stored((string) $section->summary, $section->summaryformat, $context));
        $item = [
            'id' => (int) $section->id,
            'number' => (int) $section->section,
            'name' => self::label(course_get_format($course)->get_section_name($section)),
            'summary' => $summary,
            'summary_truncated' => $cut,
            'visible' => (bool) $section->visible,
            'restricted' => !empty($section->availability),
            'availability' => self::availability_data($section->availability),
            'built_by_connector' => isset($built[provenance::SECTION][(int) $section->id]),
        ];
        if ($full) {
            $html = file_rewrite_pluginfile_urls(
                (string) $section->summary,
                'pluginfile.php',
                $context->id,
                'course',
                'section',
                (int) $section->id
            );
            [$item['summary_html'], $item['summary_html_too_long']] = self::html($html, $section->summaryformat, $context);
        }
        $activities = [];
        foreach ($modinfo->sections[(int) $section->section] ?? [] as $cmid) {
            $cm = $modinfo->get_cm((int) $cmid);
            if (empty($cm->deletioninprogress)) {
                $activities[] = self::activity_data($course, $modinfo, $cm, $full, $built, false);
            }
        }
        $item['activity_count'] = count($activities);
        $item['activities_omitted'] = 0;
        $item['activities'] = $activities;
        return $item;
    }

    /**
     * One activity.
     *
     * @param \stdClass $course Course record.
     * @param \course_modinfo $modinfo Course information.
     * @param \cm_info $cm Course module.
     * @param bool $full Whether to include its settings, add-ons and description as HTML.
     * @param array $built What the connector built in the course.
     * @param bool $child Whether it is inside a subsection (then it lists no activities of its own).
     * @return array
     */
    private static function activity_data(
        \stdClass $course,
        \course_modinfo $modinfo,
        \cm_info $cm,
        bool $full,
        array $built,
        bool $child
    ): array {
        $type = activity_service::type_for($cm->modname);
        try {
            $userdata = deletion::has_user_data($cm);
        } catch (\Throwable $e) {
            $userdata = null;
        }
        $fallback = new \moodle_url('/course/view.php', ['id' => $course->id], 'section-' . (int) $cm->sectionnum);
        $item = [
            'course_module_id' => (int) $cm->id,
            'type' => (string) $cm->modname,
            'name' => self::label($cm->get_formatted_name()),
            'visible' => (bool) $cm->visible,
            'section_number' => (int) $cm->sectionnum,
            'whitelisted' => $type !== null,
            'built_by_connector' => isset($built[provenance::ACTIVITY][(int) $cm->id]),
            'has_user_data' => $userdata,
            'completion' => self::completion_data($cm),
            'restricted' => !empty($cm->availability),
            'availability' => self::availability_data($cm->availability),
            'url' => self::own_url($cm->url ? $cm->url->out(false) : null, $fallback),
        ];
        if ($full) {
            [$item['intro_html'], $item['intro_html_too_long']] = self::intro($cm);
            if ($type !== null) {
                try {
                    $item['settings'] = self::entries(
                        self::declared($type->current($cm), $type::settings_schema()),
                        self::DEPTH
                    );
                    $item['settings_error'] = false;
                } catch (\Throwable $e) {
                    $item['settings'] = [];
                    $item['settings_error'] = true;
                }
                $item['addons'] = self::addons_data($cm);
            }
        }
        if (!$child && $cm->modname === 'subsection') {
            $own = activity_service::subsection_section($cm);
            $children = [];
            foreach ($own ? ($modinfo->sections[(int) $own->section] ?? []) : [] as $childid) {
                $childcm = $modinfo->get_cm((int) $childid);
                if (empty($childcm->deletioninprogress)) {
                    $children[] = self::activity_data($course, $modinfo, $childcm, $full, $built, true);
                }
            }
            $item['subsection_section_id'] = $own ? (int) $own->id : null;
            $item['subsection_section_number'] = $own ? (int) $own->section : null;
            $item['activities'] = $children;
        }
        return $item;
    }

    /**
     * Current values of the add-ons of an activity.
     *
     * @param \cm_info $cm Course module.
     * @return array
     */
    private static function addons_data(\cm_info $cm): array {
        $addons = [];
        foreach (type_registry::addons_for($cm->modname) as $name => $class) {
            $addon = ['name' => (string) $name, 'title' => text_sanitizer::clean_plain((string) $class::title(), 255)];
            try {
                $addon['settings'] = self::entries(
                    self::declared((new $class())->current($cm), $class::settings_schema()),
                    self::DEPTH
                );
                $addon['settings_error'] = false;
            } catch (\Throwable $e) {
                $addon['settings'] = [];
                $addon['settings_error'] = true;
            }
            $addons[] = $addon;
        }
        return $addons;
    }

    /**
     * Description of an activity as HTML, for the types that have one (a label keeps its text under 'settings').
     *
     * @param \cm_info $cm Course module.
     * @return array [HTML or null, whether it was too long]
     */
    private static function intro(\cm_info $cm): array {
        $text = self::intro_text($cm);
        if ($text === null) {
            return [null, false];
        }
        return \core_text::strlen($text) > self::TEXT_MAX ? [null, true] : [$text, false];
    }

    /**
     * Whole description of an activity as HTML, or null for a type without one.
     *
     * @param \cm_info $cm Course module.
     * @return string|null
     */
    private static function intro_text(\cm_info $cm): ?string {
        global $DB;
        if ($cm->modname === 'label' || !plugin_supports('mod', $cm->modname, FEATURE_MOD_INTRO, true)) {
            return null;
        }
        try {
            $record = $DB->get_record($cm->modname, ['id' => $cm->instance], 'id, intro, introformat');
        } catch (\Throwable $e) {
            return null;
        }
        if (!$record) {
            return null;
        }
        $html = file_rewrite_pluginfile_urls(
            (string) $record->intro,
            'pluginfile.php',
            $cm->context->id,
            'mod_' . $cm->modname,
            'intro',
            null
        );
        return self::full_html($html, $record->introformat, $cm->context);
    }

    /**
     * Completion of an activity in the form of the common fields (amendment 4, section 3.1).
     *
     * @param \cm_info $cm Course module.
     * @return array
     */
    private static function completion_data(\cm_info $cm): array {
        $modes = array_flip(activity_service::COMPLETION_MODES);
        $mode = $modes[(int) $cm->completion] ?? 'none';
        $auto = $mode === 'auto';
        return [
            'mode' => $mode,
            'view' => $auto && (int) $cm->completionview === COMPLETION_VIEW_REQUIRED,
            'grade' => $auto && $cm->completiongradeitemnumber !== null,
            'pass_grade' => $auto && !empty($cm->completionpassgrade),
            'expected' => $mode !== 'none' ? dates::iso((int) $cm->completionexpected) : null,
        ];
    }

    /**
     * A stored restriction in the simple form of the connector, with every member present.
     *
     * @param string|null $json Stored availability.
     * @return array
     */
    private static function availability_data(?string $json): array {
        $simple = availability::from_json($json);
        $grade = null;
        if (isset($simple['min_grade_in']) && is_array($simple['min_grade_in'])) {
            $grade = [
                'activity' => (int) ($simple['min_grade_in']['activity'] ?? 0),
                'min' => (float) ($simple['min_grade_in']['min'] ?? 0),
            ];
        }
        return [
            'from' => isset($simple['from']) ? (string) $simple['from'] : null,
            'until' => isset($simple['until']) ? (string) $simple['until'] : null,
            'after_completion_of' => array_values(array_map('intval', (array) ($simple['after_completion_of'] ?? []))),
            'min_grade_in' => $grade,
            'group_ids' => array_values(array_map('intval', (array) ($simple['group_ids'] ?? []))),
            'other' => !empty($simple['other']),
        ];
    }

    /**
     * Enrolment methods of the course, without keys nor passwords. Empty for a user who cannot review them.
     *
     * @param \stdClass $course Course record.
     * @param array $built What the connector built in the course.
     * @return array
     */
    private static function enrolment_methods(\stdClass $course, array $built): array {
        global $DB;
        if (!has_capability('moodle/course:enrolreview', \context_course::instance((int) $course->id))) {
            return [];
        }
        $methods = [];
        foreach (enrol_get_instances((int) $course->id, false) as $instance) {
            $plugin = enrol_get_plugin((string) $instance->enrol);
            $methods[] = [
                'id' => (int) $instance->id,
                'type' => (string) $instance->enrol,
                'name' => self::label($plugin ? (string) $plugin->get_instance_name($instance) : (string) $instance->enrol),
                'enabled' => (int) $instance->status === ENROL_INSTANCE_ENABLED,
                'built_by_connector' => isset($built[provenance::ENROL][(int) $instance->id]),
                'enrolled_users' => $DB->count_records('user_enrolments', ['enrolid' => $instance->id]),
                'has_key' => in_array($instance->enrol, ['self', 'guest'], true) && (string) $instance->password !== '',
                'editable' => in_array($instance->enrol, enrolment_service::TYPES, true),
            ];
        }
        return $methods;
    }

    /**
     * The values of the members a settings schema declares, in its order; any other member is dropped.
     *
     * @param array $values Current values.
     * @param array $schema Settings schema (object).
     * @return array
     */
    private static function declared(array $values, array $schema): array {
        $declared = [];
        foreach (array_keys((array) ($schema['properties'] ?? [])) as $name) {
            if (array_key_exists($name, $values)) {
                $declared[$name] = $values[$name];
            }
        }
        return $declared;
    }

    /**
     * Values as a list of fields with fixed members: 'value' for a scalar, 'values' for a list of scalars, 'fields' for
     * an object, 'items' (each with its 'fields') for a list of objects. Below the depth, or for anything else, the
     * field says 'omitted'; a text longer than one answer field says 'too_long'. A member whose name looks like a key,
     * a secret or a prompt is never returned.
     *
     * @param array $values Values.
     * @param int $depth Levels of nesting still allowed.
     * @return array
     */
    private static function entries(array $values, int $depth): array {
        $entries = [];
        foreach ($values as $name => $value) {
            $name = (string) $name;
            if (self::forbidden_name($name)) {
                continue;
            }
            $entry = ['name' => text_sanitizer::clean_plain($name, 100)];
            if ($value === null || is_scalar($value)) {
                if (is_string($value) && \core_text::strlen($value) > self::TEXT_MAX) {
                    $entry['value'] = null;
                    $entry['too_long'] = true;
                } else {
                    $entry['value'] = is_float($value) && !is_finite($value) ? null : $value;
                }
            } else if (is_array($value) && array_is_list($value) && !array_filter($value, fn($v): bool => !is_scalar($v))) {
                $entry['values'] = $value;
            } else if (is_array($value) && array_is_list($value) && $depth > 0) {
                $entry['items'] = [];
                foreach ($value as $element) {
                    $fields = is_array($element) && !array_is_list($element) ? $element : ['value' => $element];
                    $entry['items'][] = ['fields' => self::entries($fields, $depth - 1)];
                }
            } else if (is_array($value) && $depth > 0) {
                $entry['fields'] = self::entries($value, $depth - 1);
            } else {
                $entry['omitted'] = true;
            }
            $entries[] = $entry;
        }
        return $entries;
    }

    /**
     * Whether a member name looks like a key, a secret, a password, a token, an endpoint, a licence or a prompt
     * (the same fragments contract 2 forbids in settings schemas).
     *
     * @param string $name Member name.
     * @return bool
     */
    private static function forbidden_name(string $name): bool {
        $lower = strtolower($name);
        foreach (rules::SETTINGS_FORBIDDEN_FRAGMENTS as $fragment) {
            if (str_contains($lower, $fragment)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Stored rich text as HTML, whole, or null when it is too long for one field of the answer.
     *
     * @param string $text Text with the links to its files rewritten.
     * @param int|string|null $format Format of the stored text.
     * @param \context $context Context of the text.
     * @return array [HTML or null, whether it was too long]
     */
    private static function html(string $text, $format, \context $context): array {
        $text = self::full_html($text, $format, $context);
        if (\core_text::strlen($text) > self::TEXT_MAX) {
            return [null, true];
        }
        return [$text, false];
    }

    /**
     * Stored rich text as the whole HTML returned by this tool, the same for a field and for its chunks.
     *
     * @param string $text Text with the links to its files rewritten.
     * @param int|string|null $format Format of the stored text.
     * @param \context $context Context of the text.
     * @return string
     */
    private static function full_html(string $text, $format, \context $context): string {
        if ($format !== null && (int) $format !== FORMAT_HTML) {
            $text = format_text($text, (int) $format, ['context' => $context, 'filter' => false]);
        }
        return text_sanitizer::strip_invisible_characters(fix_utf8($text));
    }

    /**
     * A plain-text excerpt.
     *
     * @param string $text Plain text.
     * @return array [excerpt, whether it was cut]
     */
    private static function excerpt(string $text): array {
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));
        if (\core_text::strlen($text) <= self::SUMMARY_CHARS) {
            return [$text, false];
        }
        return [rtrim(\core_text::substr($text, 0, self::SUMMARY_CHARS - 3)) . '...', true];
    }

    /**
     * Size of data once encoded, as the output filter measures it.
     *
     * @param array $data Data.
     * @return int Characters.
     */
    private static function size(array $data): int {
        return \core_text::strlen((string) json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /**
     * Schema properties of the course.
     *
     * @return array
     */
    private static function course_properties(): array {
        $date = ['type' => ['string', 'null'], 'format' => 'date-time'];
        return [
            'id' => ['type' => 'integer'],
            'full_name' => ['type' => 'string'],
            'short_name' => ['type' => 'string'],
            'category_id' => ['type' => 'integer'],
            'format' => ['type' => 'string'],
            'summary' => ['type' => 'string', 'description' => 'Plain-text excerpt of the summary.'],
            'summary_truncated' => ['type' => 'boolean'],
            'summary_html' => ['type' => ['string', 'null'], 'description' => "With 'include_settings': the summary as HTML."],
            'summary_html_too_long' => ['type' => 'boolean'],
            'start_date' => $date,
            'end_date' => $date,
            'visible' => ['type' => 'boolean'],
            'enable_completion' => ['type' => 'boolean'],
            'show_grades' => ['type' => 'boolean'],
            'show_activity_reports' => ['type' => 'boolean'],
            'forced_language' => ['type' => 'string'],
            'section_count' => ['type' => 'integer', 'description' => 'Sections after the general one.'],
            'url' => ['type' => 'string', 'format' => 'uri'],
        ];
    }

    /**
     * Schema of a section.
     *
     * @return array
     */
    private static function section_schema(): array {
        return [
            'type' => 'object',
            'properties' => [
                'id' => ['type' => 'integer'],
                'number' => ['type' => 'integer'],
                'name' => ['type' => 'string'],
                'summary' => ['type' => 'string', 'description' => 'Plain-text excerpt of the summary.'],
                'summary_truncated' => ['type' => 'boolean'],
                'summary_html' => ['type' => ['string', 'null']],
                'summary_html_too_long' => ['type' => 'boolean'],
                'visible' => ['type' => 'boolean'],
                'restricted' => ['type' => 'boolean'],
                'availability' => self::availability_schema(),
                'built_by_connector' => ['type' => 'boolean'],
                'activity_count' => ['type' => 'integer'],
                'activities_omitted' => [
                    'type' => 'integer',
                    'description' => "Activities left out because the answer would be too large; read them one by one "
                        . "with 'course_module_id'.",
                ],
                'activities' => ['type' => 'array', 'items' => self::activity_schema(true)],
            ],
        ];
    }

    /**
     * Schema of an activity.
     *
     * @param bool $withchildren Whether it may list the activities of a subsection.
     * @return array
     */
    private static function activity_schema(bool $withchildren): array {
        $entries = ['type' => 'array', 'items' => self::entry_schema(self::DEPTH)];
        $properties = [
            'course_module_id' => ['type' => 'integer'],
            'type' => ['type' => 'string'],
            'name' => ['type' => 'string'],
            'visible' => ['type' => 'boolean'],
            'section_number' => ['type' => 'integer'],
            'whitelisted' => [
                'type' => 'boolean',
                'description' => 'Whether its type is one list_activity_types returns, so it can be changed here.',
            ],
            'built_by_connector' => ['type' => 'boolean'],
            'has_user_data' => [
                'type' => ['boolean', 'null'],
                'description' => 'Whether it holds data of students; null when its type cannot be checked.',
            ],
            'completion' => [
                'type' => 'object',
                'properties' => [
                    'mode' => ['type' => 'string'],
                    'view' => ['type' => 'boolean'],
                    'grade' => ['type' => 'boolean'],
                    'pass_grade' => ['type' => 'boolean'],
                    'expected' => ['type' => ['string', 'null'], 'format' => 'date-time'],
                ],
            ],
            'restricted' => ['type' => 'boolean'],
            'availability' => self::availability_schema(),
            'url' => ['type' => 'string', 'format' => 'uri'],
            'intro_html' => ['type' => ['string', 'null']],
            'intro_html_too_long' => ['type' => 'boolean'],
            'settings' => $entries + ['description' => 'Current values of the fields of its type.'],
            'settings_error' => ['type' => 'boolean'],
            'addons' => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'name' => ['type' => 'string'],
                        'title' => ['type' => 'string'],
                        'settings' => $entries,
                        'settings_error' => ['type' => 'boolean'],
                    ],
                ],
            ],
        ];
        if ($withchildren) {
            $properties['subsection_section_id'] = ['type' => ['integer', 'null']];
            $properties['subsection_section_number'] = ['type' => ['integer', 'null']];
            $properties['activities'] = ['type' => 'array', 'items' => self::activity_schema(false)];
        }
        return ['type' => 'object', 'properties' => $properties];
    }

    /**
     * Output filter specification of an activity.
     *
     * @param bool $withchildren Whether it may list the activities of a subsection.
     * @return array
     */
    private static function activity_spec(bool $withchildren): array {
        $entries = ['*' => self::entry_spec(self::DEPTH)];
        $spec = ['course_module_id', 'type', 'name', 'visible', 'section_number', 'whitelisted', 'built_by_connector',
            'has_user_data', 'completion' => ['mode', 'view', 'grade', 'pass_grade', 'expected'], 'restricted',
            'availability' => self::availability_spec(), 'url', 'intro_html', 'intro_html_too_long',
            'settings' => $entries, 'settings_error',
            'addons' => ['*' => ['name', 'title', 'settings' => $entries, 'settings_error']]];
        if ($withchildren) {
            $spec[] = 'subsection_section_id';
            $spec[] = 'subsection_section_number';
            $spec['activities'] = ['*' => self::activity_spec(false)];
        }
        return $spec;
    }

    /**
     * Schema of a restriction in the simple form.
     *
     * @return array
     */
    private static function availability_schema(): array {
        $date = ['type' => ['string', 'null'], 'format' => 'date-time'];
        return [
            'type' => 'object',
            'description' => "Access restriction in the simple form of the connector; 'other' means it also has "
                . 'conditions this form cannot express, which a change through this connection would replace.',
            'properties' => [
                'from' => $date,
                'until' => $date,
                'after_completion_of' => ['type' => 'array', 'items' => ['type' => 'integer']],
                'min_grade_in' => [
                    'type' => ['object', 'null'],
                    'properties' => ['activity' => ['type' => 'integer'], 'min' => ['type' => 'number']],
                ],
                'group_ids' => ['type' => 'array', 'items' => ['type' => 'integer']],
                'other' => ['type' => 'boolean'],
            ],
        ];
    }

    /**
     * Output filter specification of a restriction.
     *
     * @return array
     */
    private static function availability_spec(): array {
        return ['from', 'until', 'after_completion_of', 'min_grade_in' => ['activity', 'min'], 'group_ids', 'other'];
    }

    /**
     * Schema of an enrolment method.
     *
     * @return array
     */
    private static function enrolment_schema(): array {
        return [
            'type' => 'object',
            'properties' => [
                'id' => ['type' => 'integer'],
                'type' => ['type' => 'string'],
                'name' => ['type' => 'string'],
                'enabled' => ['type' => 'boolean'],
                'built_by_connector' => ['type' => 'boolean'],
                'enrolled_users' => ['type' => 'integer'],
                'has_key' => ['type' => 'boolean', 'description' => 'Whether an enrolment key or a guest password is set.'],
                'editable' => [
                    'type' => 'boolean',
                    'description' => 'Whether update_enrolment_method can change it (self, cohort, guest, course invitation).',
                ],
            ],
        ];
    }

    /**
     * Schema of one field of the current values of a type.
     *
     * @param int $depth Levels of nesting still allowed.
     * @return array
     */
    private static function entry_schema(int $depth): array {
        $properties = [
            'name' => ['type' => 'string'],
            'value' => ['type' => ['string', 'number', 'boolean', 'null']],
            'values' => ['type' => 'array', 'items' => ['type' => ['string', 'number', 'boolean']]],
            'too_long' => ['type' => 'boolean'],
            'omitted' => ['type' => 'boolean'],
        ];
        if ($depth > 0) {
            $properties['fields'] = ['type' => 'array', 'items' => self::entry_schema($depth - 1)];
            $properties['items'] = [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'properties' => ['fields' => ['type' => 'array', 'items' => self::entry_schema($depth - 1)]],
                ],
            ];
        }
        return ['type' => 'object', 'properties' => $properties];
    }

    /**
     * Output filter specification of one field of the current values of a type.
     *
     * @param int $depth Levels of nesting still allowed.
     * @return array
     */
    private static function entry_spec(int $depth): array {
        $spec = ['name', 'value', 'values', 'too_long', 'omitted'];
        if ($depth > 0) {
            $spec['fields'] = ['*' => self::entry_spec($depth - 1)];
            $spec['items'] = ['*' => ['fields' => ['*' => self::entry_spec($depth - 1)]]];
        }
        return $spec;
    }
}
