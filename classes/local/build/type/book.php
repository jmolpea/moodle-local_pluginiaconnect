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

use local_pluginiaconnect\local\build\html;
use local_pluginiaconnect\local\build\limits;
use local_pluginiaconnect\local\guardrail\text_sanitizer;
use local_pluginiaconnect\local\tool\tool_exception;

/**
 * Book (mod_book) as a type of the course-building connection (amendment 4, section 3.2).
 *
 * The book itself goes through book_add_instance() / book_update_instance(); the chapters are written in after_save()
 * as the chapter form of mod/book/edit.php writes them (same fields, same chapter_created event, book_preload_chapters()
 * to fix the structure, a new revision). Chapters are only added, after the existing ones: an update never changes or
 * deletes a chapter. Verified against Moodle 4.5 and 5.3 (same tables and functions in both).
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class book extends \local_pluginiaconnect\extension\activity_type {
    /** @var int Most chapters in one call (section 3.2). */
    public const MAX_CHAPTERS = 100;

    /** @var int Longest chapter title. */
    private const MAX_TITLE = 255;

    /** @var int[] Numbering name => BOOK_NUM_* (none, numbers, bullets, indented). */
    private const NUMBERING = ['none' => 0, 'numbers' => 1, 'bullets' => 2, 'indented' => 3];

    /**
     * Module name.
     *
     * @return string
     */
    public static function modname(): string {
        return 'book';
    }

    /**
     * Short English title.
     *
     * @return string
     */
    public static function title(): string {
        return 'Book';
    }

    /**
     * English guidance for an instructional designer.
     *
     * @return string
     */
    public static function purpose(): string {
        return 'A multi-page resource organised in chapters and subchapters, with a table of contents. Choose it for '
            . 'longer reading material, manuals or a sequence of explanations that students go through in order; a '
            . 'single page is enough for one screen of content.';
    }

    /**
     * JSON schema of the fields under 'settings'.
     *
     * @return array
     */
    public static function settings_schema(): array {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'numbering' => [
                    'type' => 'string', 'enum' => array_keys(self::NUMBERING),
                    'description' => 'How chapters are numbered in the table of contents. Only the styles the site '
                        . 'allows. Default: the setting of the site.',
                ],
                'chapters' => [
                    'type' => 'array', 'minItems' => 1, 'maxItems' => self::MAX_CHAPTERS,
                    'description' => 'Chapters, in order. On a change of an existing book they are added after its '
                        . 'chapters; existing chapters are never changed or removed.',
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['title', 'content'],
                        'properties' => [
                            'title' => [
                                'type' => 'string', 'minLength' => 1, 'maxLength' => self::MAX_TITLE,
                                'description' => 'Title of the chapter, plain text.',
                            ],
                            'content' => [
                                'type' => 'string', 'minLength' => 1, 'maxLength' => limits::MAX_HTML_CHARS,
                                'description' => 'Content of the chapter (HTML). Images only from https addresses.',
                            ],
                            'subchapter' => [
                                'type' => 'boolean',
                                'description' => 'A subchapter of the chapter before it. The first chapter of a book '
                                    . 'is never a subchapter. Default false.',
                            ],
                        ],
                    ],
                ],
            ],
        ];
    }

    /**
     * Checks the numbering allowed on the site and the chapters.
     *
     * @param array $settings Settings sent.
     * @param \stdClass $course Course.
     * @return void
     */
    public function validate(array $settings, \stdClass $course): void {
        if (array_key_exists('numbering', $settings)) {
            $allowed = self::allowed_numbering();
            if (!in_array($settings['numbering'], $allowed, true)) {
                throw new tool_exception('validation_error', 'numbering: this site only allows ' . implode(', ', $allowed)
                    . '.');
            }
        }
        foreach (array_values((array) ($settings['chapters'] ?? [])) as $index => $chapter) {
            if (self::chapter_title((string) ($chapter['title'] ?? '')) === '') {
                throw new tool_exception('validation_error', "chapters[{$index}].title: cannot be empty.");
            }
            if (html::clean((string) ($chapter['content'] ?? ''), "chapters[{$index}].content") === '') {
                throw new tool_exception('validation_error', "chapters[{$index}].content: cannot be empty.");
            }
        }
    }

    /**
     * Writes the numbering into the data of book_add_instance() / book_update_instance().
     *
     * @param array $settings Settings sent.
     * @param \stdClass $moduleinfo Module data.
     * @param \stdClass $course Course.
     * @param \cm_info|null $cm Existing module on an update.
     * @return void
     */
    public function to_moduleinfo(array $settings, \stdClass $moduleinfo, \stdClass $course, ?\cm_info $cm): void {
        global $DB;
        if ($cm) {
            $record = $DB->get_record('book', ['id' => $cm->instance], '*', MUST_EXIST);
            foreach (['numbering', 'navstyle', 'customtitles'] as $field) {
                if (!property_exists($moduleinfo, $field)) {
                    $moduleinfo->$field = $record->$field;
                }
            }
        } else {
            $default = get_config('book', 'numbering');
            $moduleinfo->numbering = $default === false ? self::NUMBERING['numbers'] : (int) $default;
            $moduleinfo->customtitles = 0;
        }
        if (array_key_exists('numbering', $settings)) {
            $moduleinfo->numbering = self::NUMBERING[$settings['numbering']];
        }
    }

    /**
     * Adds the chapters sent after the existing ones.
     *
     * @param array $settings Settings sent.
     * @param \cm_info $cm The book.
     * @param bool $created Whether it was just created.
     * @return void
     */
    public function after_save(array $settings, \cm_info $cm, bool $created): void {
        global $CFG, $DB;
        if (empty($settings['chapters'])) {
            return;
        }
        require_once($CFG->dirroot . '/mod/book/locallib.php');
        $context = \context_module::instance($cm->id);
        require_capability('mod/book:edit', $context);
        $book = $DB->get_record('book', ['id' => $cm->instance], '*', MUST_EXIST);
        $pagenum = (int) $DB->get_field_sql('SELECT MAX(pagenum) FROM {book_chapters} WHERE bookid = ?', [$book->id]);
        foreach (array_values($settings['chapters']) as $index => $chapter) {
            $now = time();
            $record = (object) [
                'bookid' => $book->id,
                'pagenum' => ++$pagenum,
                'subchapter' => !empty($chapter['subchapter']) && $pagenum > 1 ? 1 : 0,
                'title' => self::chapter_title((string) $chapter['title']),
                'content' => html::clean((string) ($chapter['content'] ?? ''), "chapters[{$index}].content"),
                'contentformat' => FORMAT_HTML,
                'hidden' => 0,
                'timecreated' => $now,
                'timemodified' => $now,
                'importsrc' => '',
            ];
            $record->id = $DB->insert_record('book_chapters', $record);
            \mod_book\event\chapter_created::create_from_chapter($book, $context, $record)->trigger();
        }
        $DB->set_field('book', 'revision', (int) $book->revision + 1, ['id' => $book->id]);
        // Fixes the structure as the chapter form does (a first chapter is never a subchapter).
        book_preload_chapters($book);
    }

    /**
     * Plain-text summary of the settings sent.
     *
     * @param array $settings Settings sent.
     * @return string[]
     */
    public function describe(array $settings): array {
        $lines = [];
        if (isset($settings['numbering'])) {
            $lines[] = 'Chapter numbering: ' . $settings['numbering'] . '.';
        }
        if (!empty($settings['chapters']) && is_array($settings['chapters'])) {
            $titles = [];
            foreach ($settings['chapters'] as $chapter) {
                $titles[] = (!empty($chapter['subchapter']) ? '- ' : '') . self::chapter_title((string) ($chapter['title'] ?? ''));
            }
            $list = implode('; ', $titles);
            $lines[] = count($titles) . ' chapter' . (count($titles) === 1 ? '' : 's') . ' added: '
                . (\core_text::strlen($list) > 600 ? \core_text::substr($list, 0, 597) . '...' : $list);
        }
        return $lines;
    }

    /**
     * Current values: the numbering and the titles of the chapters (not their content).
     *
     * @param \cm_info $cm Course module.
     * @return array
     */
    public function current(\cm_info $cm): array {
        global $DB;
        $book = $DB->get_record('book', ['id' => $cm->instance], 'id, numbering', MUST_EXIST);
        $chapters = $DB->get_records('book_chapters', ['bookid' => $book->id], 'pagenum ASC', 'id, title, subchapter');
        $numbering = array_search((int) $book->numbering, self::NUMBERING, true);
        $current = ['chapters' => []];
        if ($numbering !== false) {
            $current['numbering'] = $numbering;
        }
        foreach ($chapters as $chapter) {
            $current['chapters'][] = ['title' => (string) $chapter->title, 'subchapter' => (bool) $chapter->subchapter];
        }
        return $current;
    }

    /**
     * A book keeps nothing of its students.
     *
     * @param \cm_info $cm Course module.
     * @return bool
     */
    public function has_user_data(\cm_info $cm): bool {
        return false;
    }

    /**
     * Numbering styles this site allows.
     *
     * @return string[]
     */
    private static function allowed_numbering(): array {
        $configured = (string) (get_config('book', 'numberingoptions') ?: '');
        $values = $configured === '' ? array_values(self::NUMBERING) : array_map('intval', explode(',', $configured));
        return array_keys(array_filter(self::NUMBERING, static fn(int $value): bool => in_array($value, $values, true)));
    }

    /**
     * Title of a chapter as it will be stored.
     *
     * @param string $title Title sent.
     * @return string
     */
    private static function chapter_title(string $title): string {
        $title = text_sanitizer::clean_plain((string) preg_replace('/\s+/u', ' ', $title), self::MAX_TITLE);
        return trim(clean_param($title, PARAM_TEXT));
    }
}
