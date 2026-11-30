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
use local_pluginiaconnect\local\tool\tool_exception;
use local_pluginiaconnect\local\tool\tool_requirement;
use local_pluginiaconnect\local\tool\tool_result;

/**
 * Amendment 3, C.4: changes of the grades of a course, newest first, as the grade history report lists them.
 *
 * Extended connection (D31). Needs gradereport/history:view in the course. Without moodle/grade:viewhidden, hidden
 * items, course and category totals (they include hidden grades), changes saved while the grade was hidden and grades
 * hidden now are left out. Only learners the caller sees
 * (separate groups apply). Paginated; each change counts its student for the exposure budget. No feedback text and
 * not who made the change.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class get_grade_history extends base_tool {
    /** @var int Most identifiers in one IN list. */
    private const CHUNK = 500;

    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'get_grade_history';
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
            'Get grade history',
            'Lists the changes of the grades of a course, newest first, for a teacher who may see the grade history: '
                . 'student, grade item, grade after the change, kind of change and date. Optionally for one student. '
                . 'Hidden items, hidden grades and course and category totals are left out unless the teacher may see '
                . 'hidden grades, and only students the teacher sees are listed (separate groups apply). No feedback text.',
            [
                'course_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Course identifier.'],
                'user_id' => [
                    'type' => 'integer', 'minimum' => 1,
                    'description' => "Optional: only this student, as returned by 'list_course_participants'.",
                ],
            ] + self::paging_properties(),
            ['course_id'],
            [
                'type' => 'object',
                'properties' => [
                    'course_id' => ['type' => 'integer'],
                    'changes' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'user_id' => ['type' => 'integer'],
                                'full_name' => ['type' => 'string'],
                                'item_id' => ['type' => 'integer'],
                                'item_name' => ['type' => 'string'],
                                'grade' => ['type' => ['string', 'null']],
                                'action' => ['type' => 'string', 'enum' => ['created', 'updated', 'deleted']],
                                'overridden' => ['type' => 'boolean'],
                                'time' => ['type' => ['string', 'null'], 'format' => 'date-time'],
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
        return new tool_requirement(profile::TEACHER, 'grades.read', ['gradereport/history:view', 'moodle/grade:viewall']);
    }

    /**
     * Students are other users.
     *
     * @return bool
     */
    public static function returns_third_party_data(): bool {
        return true;
    }

    /**
     * The tool acts on one course.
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
        require_once($CFG->libdir . '/gradelib.php');
        $course = self::course((int) $args['course_id']);
        $context = \context_course::instance($course->id);
        if (
            !has_capability('gradereport/history:view', $context, $call->user)
            || !has_capability('moodle/grade:viewall', $context, $call->user)
        ) {
            throw new tool_exception('permission_denied', 'You do not have permission to do this here.');
        }
        $learners = report_helper::course_learners($course, $context, $call->user);
        if (isset($args['user_id'])) {
            if (!isset($learners[(int) $args['user_id']])) {
                throw new tool_exception('not_found', 'Student not found in this course.');
            }
            $learners = [(int) $args['user_id'] => $learners[(int) $args['user_id']]];
        }
        $viewhidden = has_capability('moodle/grade:viewhidden', $context, $call->user);
        $items = [];
        foreach (\grade_item::fetch_all(['courseid' => $course->id]) ?: [] as $item) {
            // Course and category totals include hidden grades: only who may see hidden grades gets them, as in
            // get_gradebook_matrix and get_student_grade_report.
            if ($viewhidden || (!$item->is_hidden() && !in_array((string) $item->itemtype, ['course', 'category'], true))) {
                $items[(int) $item->id] = $item;
            }
        }
        $url = (new \moodle_url('/grade/report/history/index.php', ['id' => $course->id]))->out(false);
        if (!$items || !$learners) {
            return new tool_result(['course_id' => (int) $course->id, 'changes' => [], 'url' => $url], 0);
        }
        [$initems, $params] = $DB->get_in_or_equal(array_keys($items), SQL_PARAMS_NAMED, 'i');
        $hiddensql = '';
        if (!$viewhidden) {
            // Changes saved while the grade was hidden, and grades that are hidden now, are left out.
            $hiddensql = ' AND (h.hidden = 0 OR (h.hidden > 1 AND h.hidden <= :now1))
                AND NOT EXISTS (SELECT 1 FROM {grade_grades} g
                                 WHERE g.itemid = h.itemid AND g.userid = h.userid
                                   AND (g.hidden = 1 OR g.hidden > :now2))';
            $params += ['now1' => time(), 'now2' => time()];
        }
        $limit = self::limit($args);
        $offset = self::position($args);
        // Learners in chunks so that no query carries a huge list (review 1126-04). With more than one chunk, each
        // gives its first offset + limit + 1 changes and the page is cut from their merge, which keeps the order.
        $chunks = array_chunk(array_keys($learners), self::CHUNK);
        $single = count($chunks) === 1;
        $rows = [];
        foreach ($chunks as $chunk) {
            [$inusers, $uparams] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'u');
            $rows = array_merge($rows, array_values($DB->get_records_sql(
                "SELECT h.id, h.itemid, h.userid, h.finalgrade, h.action, h.overridden, h.timemodified
                   FROM {grade_grades_history} h
                  WHERE h.itemid {$initems} AND h.userid {$inusers}{$hiddensql}
               ORDER BY h.timemodified DESC, h.id DESC",
                $params + $uparams,
                $single ? $offset : 0,
                $single ? $limit + 1 : $offset + $limit + 1
            )));
        }
        if (!$single) {
            usort($rows, static fn($a, $b) => [(int) $b->timemodified, (int) $b->id]
                <=> [(int) $a->timemodified, (int) $a->id]);
            $rows = array_slice($rows, $offset, $limit + 1);
        }
        $next = count($rows) > $limit ? self::cursor($offset + $limit) : null;
        $rows = array_slice($rows, 0, $limit);
        $actions = [GRADE_HISTORY_INSERT => 'created', GRADE_HISTORY_UPDATE => 'updated', GRADE_HISTORY_DELETE => 'deleted'];
        $changes = [];
        $people = [];
        foreach ($rows as $row) {
            $item = $items[(int) $row->itemid];
            $user = $learners[(int) $row->userid];
            $people[(int) $user->id] = true;
            $changes[] = [
                'user_id' => (int) $user->id,
                'full_name' => people::name($user, $context),
                'item_id' => (int) $item->id,
                'item_name' => self::label($item->get_name(true)),
                'grade' => $row->finalgrade !== null
                    ? self::label(grade_format_gradevalue((float) $row->finalgrade, $item, true)) : null,
                'action' => $actions[(int) $row->action] ?? 'updated',
                'overridden' => (int) $row->overridden > 0,
                'time' => self::iso((int) $row->timemodified),
            ];
        }
        $result = new tool_result(
            ['course_id' => (int) $course->id, 'changes' => $changes, 'url' => $url],
            count($changes),
            $next
        );
        $result->thirdparty = count($people);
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
        return ['course_id', 'url', 'changes' => ['*' => ['user_id', 'full_name', 'item_id', 'item_name', 'grade', 'action',
            'overridden', 'time']]];
    }
}
