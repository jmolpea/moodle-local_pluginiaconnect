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
use local_pluginiaconnect\local\tool\tool_exception;
use local_pluginiaconnect\local\tool\tool_requirement;
use local_pluginiaconnect\local\tool\tool_result;

/**
 * Amendment 3, C.2.13: the content of a page, book, text and media area, link, file or folder, as the course shows it.
 *
 * Only for activities visible to the user (cm_info::uservisible) and with the view capability of each module (verified
 * in 4.5 and 5.3: mod/page:view, mod/book:read, mod/label:view, mod/url:view, mod/resource:view, mod/folder:view).
 * Texts as plain text, with hidden content removed. A link gives only the host of its address, since the full address
 * can carry data of the user. Files give their name, size and type, never their content. Hidden book chapters only for
 * those who may see them.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class get_activity_content extends base_tool {
    /** @var array Module => capability needed to see its content. */
    private const MODULES = [
        'page' => 'mod/page:view',
        'book' => 'mod/book:read',
        'label' => 'mod/label:view',
        'url' => 'mod/url:view',
        'resource' => 'mod/resource:view',
        'folder' => 'mod/folder:view',
    ];

    /** @var int Most files listed. */
    private const MAX_FILES = 100;

    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'get_activity_content';
    }

    /**
     * Tool definition.
     *
     * @return tool_definition
     */
    public static function definition(): tool_definition {
        return new tool_definition(
            self::name(),
            'Get activity content',
            'Returns the content of one page, book, text and media area, link, file or folder of a course that the '
                . 'signed-in user can see: the text of a page or area, the chapter titles of a book and the text of '
                . 'one chapter, only the host of a link, and the name, size and type of the files of a file or folder '
                . 'resource, never their content. Texts are plain text.',
            [
                'activity_id' => [
                    'type' => 'integer', 'minimum' => 1,
                    'description' => "Identifier of the activity, as returned by 'get_course_outline'.",
                ],
                'chapter_id' => [
                    'type' => 'integer', 'minimum' => 1,
                    'description' => 'Books only: chapter whose text to return. Without it, the first visible chapter.',
                ],
            ],
            ['activity_id'],
            [
                'type' => 'object',
                'properties' => [
                    'activity_id' => ['type' => 'integer'],
                    'name' => ['type' => 'string'],
                    'type' => ['type' => 'string'],
                    'text' => ['type' => ['string', 'null']],
                    'chapters' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'chapter_id' => ['type' => 'integer'],
                                'title' => ['type' => 'string'],
                                'subchapter' => ['type' => 'boolean'],
                            ],
                        ],
                    ],
                    'chapter_id' => ['type' => ['integer', 'null']],
                    'external_host' => ['type' => ['string', 'null']],
                    'files' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'path' => ['type' => 'string'],
                                'size' => ['type' => 'integer'],
                                'mime_type' => ['type' => 'string'],
                            ],
                        ],
                    ],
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
        return new tool_requirement(profile::STUDENT, 'courses.read');
    }

    /**
     * The activity the call is about.
     *
     * @param array $args Validated arguments.
     * @return \context
     */
    public function resolve_context(array $args): \context {
        $cm = get_coursemodule_from_id('', (int) $args['activity_id']);
        if (!$cm) {
            throw self::activity_not_found('Activity', (int) $args['activity_id']);
        }
        self::course((int) $cm->course);
        return \context_module::instance($cm->id);
    }

    /**
     * Runs the tool.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call data.
     * @return tool_result
     */
    public function execute(array $args, call_context $call): tool_result {
        global $DB;
        $cm = get_coursemodule_from_id('', (int) $args['activity_id']);
        if (!$cm) {
            throw self::activity_not_found('Activity', (int) $args['activity_id']);
        }
        $course = self::course((int) $cm->course);
        $info = self::visible_activity($course, (int) $cm->id, 'Activity');
        $context = \context_module::instance($info->id);
        $modname = (string) $info->modname;
        if (!isset(self::MODULES[$modname])) {
            throw new tool_exception('validation_error', 'This tool reads pages, books, text and media areas, links, files '
                . 'and folders only.');
        }
        if (!has_capability(self::MODULES[$modname], $context, $call->user)) {
            throw new tool_exception('permission_denied', 'You do not have permission to do this here.');
        }
        $data = [
            'activity_id' => (int) $info->id,
            'name' => self::label($info->get_formatted_name()),
            'type' => $modname,
            'text' => null,
            'url' => (new \moodle_url('/mod/' . $modname . '/view.php', ['id' => $info->id]))->out(false),
        ];
        $record = $DB->get_record($modname, ['id' => $info->instance], '*', MUST_EXIST);
        switch ($modname) {
            case 'page':
                $data['text'] = self::plain_stored($record->content, $record->contentformat, $context);
                break;
            case 'label':
                $data['text'] = self::plain_stored($record->intro, $record->introformat, $context);
                $data['url'] = (new \moodle_url('/course/view.php', ['id' => $course->id]))->out(false);
                break;
            case 'url':
                $host = parse_url((string) $record->externalurl, PHP_URL_HOST);
                $data['external_host'] = is_string($host) && $host !== '' ? self::label($host) : null;
                break;
            case 'book':
                $data += self::book($record, $context, $args, $call);
                break;
            default:
                $data['files'] = self::files($context, 'mod_' . $modname);
        }
        return new tool_result($data, 1);
    }

    /**
     * Chapters of a book and the text of one of them.
     *
     * @param \stdClass $book Book record.
     * @param \context $context Module context.
     * @param array $args Validated arguments.
     * @param call_context $call Call data.
     * @return array
     */
    private static function book(\stdClass $book, \context $context, array $args, call_context $call): array {
        global $DB;
        $hidden = has_capability('mod/book:viewhiddenchapters', $context, $call->user);
        $chapters = $DB->get_records('book_chapters', ['bookid' => $book->id], 'pagenum', 'id, title, subchapter, hidden, '
            . 'content, contentformat');
        $parenthidden = false;
        foreach ($chapters as $chapter) {
            if (!(int) $chapter->subchapter) {
                $parenthidden = (bool) (int) $chapter->hidden;
            } else if ($parenthidden) {
                $chapter->hidden = 1;
            }
        }
        $visible = array_filter($chapters, static fn($c) => $hidden || !(int) $c->hidden);
        $wanted = isset($args['chapter_id']) ? (int) $args['chapter_id'] : (int) (array_key_first($visible) ?? 0);
        if (isset($args['chapter_id']) && !isset($visible[$wanted])) {
            throw new tool_exception('not_found', self::ITEM_NOT_FOUND);
        }
        $list = [];
        foreach ($visible as $chapter) {
            $list[] = [
                'chapter_id' => (int) $chapter->id,
                'title' => self::label(format_string($chapter->title, true, ['context' => $context])),
                'subchapter' => (bool) $chapter->subchapter,
            ];
        }
        $text = null;
        if (isset($visible[$wanted])) {
            $text = self::plain_stored($visible[$wanted]->content, $visible[$wanted]->contentformat, $context);
        }
        return ['chapters' => $list, 'chapter_id' => $wanted ?: null, 'text' => $text];
    }

    /**
     * Files of the content area of a file or folder resource: path, size and type only.
     *
     * @param \context $context Module context.
     * @param string $component Component, e.g. 'mod_resource'.
     * @return array
     */
    private static function files(\context $context, string $component): array {
        global $DB;
        // The records of the files only: the file storage API, which can open contents, is never used by a tool.
        $rows = $DB->get_records_select(
            'files',
            "contextid = :contextid AND component = :component AND filearea = 'content' AND filename <> '.'",
            ['contextid' => $context->id, 'component' => $component],
            'filepath, filename, id',
            'id, filepath, filename, filesize, mimetype',
            0,
            self::MAX_FILES
        );
        $files = [];
        foreach ($rows as $row) {
            $files[] = [
                'path' => self::label($row->filepath . $row->filename),
                'size' => (int) $row->filesize,
                'mime_type' => (string) $row->mimetype,
            ];
        }
        return $files;
    }

    /**
     * Output fields.
     *
     * @param string $profile Profile of the token.
     * @return array
     */
    public static function output_fields(string $profile): array {
        return ['activity_id', 'name', 'type', 'text', 'chapter_id', 'external_host', 'url',
            'chapters' => ['*' => ['chapter_id', 'title', 'subchapter']],
            'files' => ['*' => ['path', 'size', 'mime_type']]];
    }
}
