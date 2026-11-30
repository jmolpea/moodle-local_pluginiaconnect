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
use local_pluginiaconnect\local\tool\tool_requirement;
use local_pluginiaconnect\local\tool\tool_result;

/**
 * Amendment 3, C.2.15: searches the entries of one glossary.
 *
 * Needs mod/glossary:view. Only approved entries, plus the user's own entries waiting for approval, unless the user
 * may approve entries (mod/glossary:approve), as the glossary page does. Concept and definition as plain text; no
 * author, attachments, comments nor ratings. One fixed query: the search text is a bound parameter of a LIKE.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class search_glossary extends base_tool {
    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'search_glossary';
    }

    /**
     * Tool definition.
     *
     * @return tool_definition
     */
    public static function definition(): tool_definition {
        return new tool_definition(
            self::name(),
            'Search glossary',
            'Searches the entries of one glossary of a course for a word in the concept or the definition and returns '
                . 'the matching entries with their definition as plain text, page by page. Without a search word it '
                . 'lists the entries in alphabetical order. Entries waiting for approval appear only to their author '
                . 'and to those who approve entries.',
            [
                'glossary_id' => [
                    'type' => 'integer', 'minimum' => 1,
                    'description' => "Identifier of the glossary activity, as returned by 'get_course_outline'.",
                ],
                'search' => ['type' => 'string', 'maxLength' => 100, 'description' => 'Word or words to look for.'],
            ] + self::paging_properties(),
            ['glossary_id'],
            [
                'type' => 'object',
                'properties' => [
                    'glossary_id' => ['type' => 'integer'],
                    'name' => ['type' => 'string'],
                    'entries' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'entry_id' => ['type' => 'integer'],
                                'concept' => ['type' => 'string'],
                                'definition' => ['type' => 'string'],
                                'approved' => ['type' => 'boolean'],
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
        return new tool_requirement(profile::STUDENT, 'courses.read', ['mod/glossary:view']);
    }

    /**
     * The glossary the call is about.
     *
     * @param array $args Validated arguments.
     * @return \context
     */
    public function resolve_context(array $args): \context {
        [$cm] = self::activity('glossary', (int) $args['glossary_id'], 'Glossary');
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
        [$cm, $course] = self::activity('glossary', (int) $args['glossary_id'], 'Glossary');
        $info = self::visible_activity($course, (int) $cm->id, 'Glossary');
        $context = \context_module::instance($info->id);
        $params = ['glossaryid' => (int) $info->instance];
        $approval = '';
        if (!has_capability('mod/glossary:approve', $context, $call->user)) {
            $approval = ' AND (e.approved = 1 OR e.userid = :userid)';
            $params['userid'] = (int) $call->user->id;
        }
        $search = '';
        $text = trim((string) ($args['search'] ?? ''));
        if ($text !== '') {
            $params['s1'] = '%' . $DB->sql_like_escape($text) . '%';
            $params['s2'] = $params['s1'];
            $search = ' AND (' . $DB->sql_like('e.concept', ':s1', false) . ' OR ' . $DB->sql_like('e.definition', ':s2', false)
                . ')';
        }
        $limit = self::limit($args);
        $offset = self::position($args);
        $rows = $DB->get_records_sql(
            "SELECT e.id, e.concept, e.definition, e.definitionformat, e.approved
               FROM {glossary_entries} e
              WHERE e.glossaryid = :glossaryid{$approval}{$search}
           ORDER BY e.concept, e.id",
            $params,
            $offset,
            $limit + 1
        );
        $entries = [];
        foreach (array_slice($rows, 0, $limit) as $row) {
            $entries[] = [
                'entry_id' => (int) $row->id,
                'concept' => self::label(format_string($row->concept, true, ['context' => $context])),
                'definition' => self::plain_stored($row->definition, $row->definitionformat, $context),
                'approved' => (bool) $row->approved,
            ];
        }
        $next = count($rows) > $limit ? self::cursor($offset + $limit) : null;
        return new tool_result([
            'glossary_id' => (int) $info->id,
            'name' => self::label($info->get_formatted_name()),
            'entries' => $entries,
            'url' => (new \moodle_url('/mod/glossary/view.php', ['id' => $info->id]))->out(false),
        ], count($entries), $next);
    }

    /**
     * Output fields.
     *
     * @param string $profile Profile of the token.
     * @return array
     */
    public static function output_fields(string $profile): array {
        return ['glossary_id', 'name', 'url', 'entries' => ['*' => ['entry_id', 'concept', 'definition', 'approved']]];
    }
}
