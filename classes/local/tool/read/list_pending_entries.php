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
use local_pluginiaconnect\local\tool\report_helper;
use local_pluginiaconnect\local\tool\tool_definition;
use local_pluginiaconnect\local\tool\tool_requirement;
use local_pluginiaconnect\local\tool\tool_result;

/**
 * Amendment 3, C.4: glossary entries and database records of a course waiting for approval.
 *
 * Extended connection (D31). Only the activities the caller sees where they hold mod/glossary:approve or
 * mod/data:approve. Glossary entries: concept and definition in plain text, cut short. Database records: only who
 * and when, never the field values (they can hold files and free text of any kind), and only in databases that
 * require approval. Never attachments. Separate groups apply: by the author for glossary entries, by the group of the
 * record (0 = all participants) for database records, as in core. Paginated; each entry counts for the exposure budget.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class list_pending_entries extends base_tool {
    /** @var int Longest definition returned, in characters. */
    private const MAX_DEFINITION = 1000;

    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'list_pending_entries';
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
            'List entries pending approval',
            'Lists the glossary entries and database records of a course that wait for approval, in the activities '
                . 'where the teacher may approve them: activity, author, date and, for glossary entries, the concept and '
                . 'the definition in plain text. Database records give no field values. Never attachments.',
            [
                'course_id' => [
                    'type' => 'integer', 'minimum' => 1,
                    'description' => "Course identifier, as returned by 'list_my_courses'.",
                ],
            ] + self::paging_properties(),
            ['course_id'],
            [
                'type' => 'object',
                'properties' => [
                    'entries' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'activity_id' => ['type' => 'integer'],
                                'activity_name' => ['type' => 'string'],
                                'type' => ['type' => 'string', 'enum' => ['glossary', 'data']],
                                'entry_id' => ['type' => 'integer'],
                                'author_id' => ['type' => 'integer'],
                                'author_name' => ['type' => 'string'],
                                'concept' => ['type' => ['string', 'null']],
                                'definition' => ['type' => ['string', 'null']],
                                'time' => ['type' => ['string', 'null'], 'format' => 'date-time'],
                                'url' => ['type' => 'string', 'format' => 'uri'],
                            ],
                        ],
                    ],
                    'total' => ['type' => 'integer'],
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
        return new tool_requirement(profile::TEACHER, 'reports.read');
    }

    /**
     * Authors are other users.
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
        global $DB;
        $course = self::course((int) $args['course_id']);
        $modinfo = get_fast_modinfo($course, (int) $call->user->id);
        $entries = [];
        $kinds = [
            'glossary' => ['mod/glossary:approve', 'mod/glossary:write'],
            'data' => ['mod/data:approve', 'mod/data:writeentry'],
        ];
        foreach ($kinds as $modname => [$capability, $authorcapability]) {
            foreach ($modinfo->get_instances_of($modname) as $cm) {
                $context = \context_module::instance($cm->id);
                if (!$cm->uservisible || !has_capability($capability, $context, $call->user)) {
                    continue;
                }
                $groups = null;
                if ($modname === 'glossary') {
                    // Only entries of the participants the caller sees: separate groups apply.
                    $authors = report_helper::activity_participants($cm, $call->user, $authorcapability);
                    $rows = $DB->get_records(
                        'glossary_entries',
                        ['glossaryid' => $cm->instance, 'approved' => 0],
                        'timecreated, id',
                        'id, userid, concept, definition, definitionformat, timecreated'
                    );
                } else {
                    // A record waits for approval only where the database requires it: data_add_record() leaves
                    // approved = 0 for authors without mod/data:approve whatever the setting.
                    if (!$DB->get_field('data', 'approval', ['id' => $cm->instance])) {
                        continue;
                    }
                    // Separate groups follow the group of the record, as in core (data_search_entries()): 0 is
                    // "all participants" and is seen by everyone. Authors of any group, under the suspended rule.
                    $groups = report_helper::activity_groups($cm, $call->user);
                    $onlyactive = !has_capability('moodle/course:viewsuspendedusers', $context, $call->user);
                    $authors = array_filter(
                        get_enrolled_users($context, $authorcapability, 0, 'u.*', null, 0, 0, $onlyactive),
                        static fn($user) => empty($user->deleted) && !isguestuser($user)
                            && (int) $user->id !== (int) $call->user->id
                    );
                    $rows = $DB->get_records(
                        'data_records',
                        ['dataid' => $cm->instance, 'approved' => 0],
                        'timecreated, id',
                        'id, userid, groupid, timecreated'
                    );
                }
                foreach ($rows as $row) {
                    $author = $authors[(int) $row->userid] ?? null;
                    if ($author === null) {
                        continue;
                    }
                    if ($groups !== null && (int) $row->groupid !== 0 && !in_array((int) $row->groupid, $groups, true)) {
                        continue;
                    }
                    $glossary = $modname === 'glossary';
                    $entries[] = [
                        'activity_id' => (int) $cm->id,
                        'activity_name' => self::label($cm->get_formatted_name()),
                        'type' => $modname,
                        'entry_id' => (int) $row->id,
                        'author_id' => (int) $author->id,
                        'author_name' => people::name($author, $context),
                        'concept' => $glossary ? self::label($row->concept) : null,
                        'definition' => $glossary ? \core_text::substr(
                            self::plain_stored((string) $row->definition, $row->definitionformat, $context),
                            0,
                            self::MAX_DEFINITION
                        ) : null,
                        'time' => self::iso((int) $row->timecreated),
                        'url' => $glossary
                            ? (new \moodle_url('/mod/glossary/view.php', ['id' => $cm->id, 'mode' => 'approval']))->out(false)
                            : (new \moodle_url('/mod/data/view.php', ['d' => $cm->instance, 'rid' => $row->id]))->out(false),
                    ];
                }
            }
        }
        [$page, $next] = self::page($entries, $args);
        $result = new tool_result(['entries' => $page, 'total' => count($entries)], count($page), $next);
        $result->thirdparty = count($page);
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
        return ['total', 'entries' => ['*' => ['activity_id', 'activity_name', 'type', 'entry_id', 'author_id',
            'author_name', 'concept', 'definition', 'time', 'url']]];
    }
}
