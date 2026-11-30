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
use local_pluginiaconnect\local\tool\people;
use local_pluginiaconnect\local\tool\tool_definition;
use local_pluginiaconnect\local\tool\tool_exception;
use local_pluginiaconnect\local\tool\tool_requirement;
use local_pluginiaconnect\local\tool\tool_result;

/**
 * Amendment 3, C.4: notes written about the participants of a course.
 *
 * Extended connection (D31). Needs notes switched on ($CFG->enablenotes) and moodle/notes:view in the course. The
 * rule of the notes page of the core: course and site notes written in this course, and personal (draft) notes only
 * when the caller wrote them. Only notes about participants the caller sees (separate groups apply). Text in plain
 * text, cut short. Notes are sensitive personal data: each one counts for the exposure budget.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class list_course_notes extends base_tool {
    /** @var int Longest note text returned, in characters. */
    private const MAX_TEXT = 1000;

    /** @var array Stored publish state => name returned. */
    private const STATES = ['public' => 'course', 'site' => 'site', 'draft' => 'personal'];

    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'list_course_notes';
    }

    /**
     * Endpoint of the tool (amendment 3, D31).
     *
     * @return string
     */
    public static function endpoint(): string {
        return 'extended';
    }

    /**
     * Tool definition.
     *
     * @return tool_definition
     */
    public static function definition(): tool_definition {
        return new tool_definition(
            self::name(),
            'List course notes',
            'Lists the notes written in a course about its participants, newest first: about whom, kind (course, site '
                . 'or personal; personal ones only when you wrote them), date and text in plain text. Optionally about '
                . 'one participant. Separate groups apply.',
            [
                'course_id' => [
                    'type' => 'integer', 'minimum' => 1,
                    'description' => "Course identifier, as returned by 'list_my_courses'.",
                ],
                'user_id' => [
                    'type' => 'integer', 'minimum' => 1,
                    'description' => 'Optional: only the notes about this participant.',
                ],
            ] + self::paging_properties(),
            ['course_id'],
            [
                'type' => 'object',
                'properties' => [
                    'notes' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'note_id' => ['type' => 'integer'],
                                'user_id' => ['type' => 'integer'],
                                'full_name' => ['type' => 'string'],
                                'kind' => ['type' => 'string', 'enum' => array_values(self::STATES)],
                                'text' => ['type' => 'string'],
                                'time' => ['type' => ['string', 'null'], 'format' => 'date-time'],
                            ],
                        ],
                    ],
                    'total' => ['type' => 'integer'],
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
        return new tool_requirement(profile::TEACHER, 'participants.read', ['moodle/notes:view']);
    }

    /**
     * Notes are about other users.
     *
     * @return bool
     */
    public static function returns_third_party_data(): bool {
        return true;
    }

    /**
     * The course the call is about.
     *
     * @param array $args Validated arguments.
     * @return \context
     */
    public function resolve_context(array $args): \context {
        return \context_course::instance(self::course((int) $args['course_id'])->id);
    }

    /**
     * Runs the tool.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call data.
     * @return tool_result
     */
    public function execute(array $args, call_context $call): tool_result {
        global $CFG, $DB;
        if (empty($CFG->enablenotes)) {
            throw new tool_exception('conflict', 'Notes are switched off on this site.');
        }
        $course = self::course((int) $args['course_id']);
        $context = \context_course::instance($course->id);
        if (!has_capability('moodle/notes:view', $context, $call->user)) {
            throw new tool_exception('permission_denied', 'You do not have permission to do this here.');
        }
        $visible = people::visible_enrolled($course, $context, $call->user);
        if (isset($args['user_id'])) {
            $userid = (int) $args['user_id'];
            if (!isset($visible[$userid])) {
                throw new tool_exception('not_found', 'The user was not found in this course or is not visible to you.');
            }
            $visible = [$userid => $visible[$userid]];
        }
        $notes = [];
        if ($visible) {
            // Every note of the course, filtered here by the participants the caller sees: no list of ids in the
            // query, however large the course (review 1126-04).
            $rows = $DB->get_recordset_select(
                'post',
                "module = 'notes' AND courseid = :course
                 AND (publishstate IN ('public', 'site') OR (publishstate = 'draft' AND usermodified = :caller))",
                ['course' => (int) $course->id, 'caller' => (int) $call->user->id],
                'lastmodified DESC, id DESC',
                'id, userid, content, format, publishstate, lastmodified'
            );
            foreach ($rows as $row) {
                if (isset($visible[(int) $row->userid])) {
                    $notes[] = $row;
                }
            }
            $rows->close();
        }
        [$page, $next] = self::page($notes, $args);
        $list = [];
        foreach ($page as $row) {
            $list[] = [
                'note_id' => (int) $row->id,
                'user_id' => (int) $row->userid,
                'full_name' => people::name($visible[(int) $row->userid], $context),
                'kind' => self::STATES[$row->publishstate] ?? 'course',
                'text' => \core_text::substr(
                    self::plain_stored((string) $row->content, $row->format, $context),
                    0,
                    self::MAX_TEXT
                ),
                'time' => self::iso((int) $row->lastmodified),
            ];
        }
        $result = new tool_result([
            'notes' => $list,
            'total' => count($notes),
            'url' => (new \moodle_url('/notes/index.php', ['course' => $course->id]))->out(false),
        ], count($list), $next);
        $result->thirdparty = count($list);
        return $result;
    }

    /**
     * Output fields.
     *
     * @param string $profile Profile of the token.
     * @return array
     */
    public static function output_fields(string $profile): array {
        if (!profile::at_least($profile, profile::TEACHER)) {
            return [];
        }
        return ['total', 'url', 'notes' => ['*' => ['note_id', 'user_id', 'full_name', 'kind', 'text', 'time']]];
    }
}
