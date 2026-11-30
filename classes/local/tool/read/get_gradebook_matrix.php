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
 * Amendment 3, C.3.21: grade items × students of a course, as the grader report shows them, page by page of students.
 *
 * Needs gradereport/grader:view and moodle/grade:viewall in the course. Hidden items and hidden grades only with
 * moodle/grade:viewhidden. Separate groups apply (report_helper::course_learners()). The final grades are read as
 * stored: the tool never recalculates the gradebook, and says when the site has a recalculation pending. Every
 * student counts for the exposure budget.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class get_gradebook_matrix extends base_tool {
    /** @var int Default number of students per page. */
    protected const DEFAULT_LIMIT = 10;

    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'get_gradebook_matrix';
    }

    /**
     * Tool definition.
     *
     * @return tool_definition
     */
    public static function definition(): tool_definition {
        return new tool_definition(
            self::name(),
            'Get gradebook matrix',
            'Returns the gradebook of a course as the grader report shows it to the signed-in teacher: the grade items '
                . 'with the course total, and for each student of a page the final grade in every item. Separate groups '
                . 'apply, and hidden items and grades are left out unless the teacher may see hidden grades. Grades are '
                . 'read as stored; needs_regrade says when the site still has to recalculate them.',
            ['course_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Course id.']] + self::paging_properties(),
            ['course_id'],
            [
                'type' => 'object',
                'properties' => [
                    'course_id' => ['type' => 'integer'],
                    'needs_regrade' => ['type' => 'boolean'],
                    'items' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'item_id' => ['type' => 'integer'],
                                'name' => ['type' => 'string'],
                                'type' => ['type' => 'string'],
                                'grade_max' => ['type' => ['number', 'null']],
                            ],
                        ],
                    ],
                    'students' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'user_id' => ['type' => 'integer'],
                                'full_name' => ['type' => 'string'],
                                'grades' => [
                                    'type' => 'array',
                                    'items' => [
                                        'type' => 'object',
                                        'properties' => [
                                            'item_id' => ['type' => 'integer'],
                                            'grade' => ['type' => ['string', 'null']],
                                        ],
                                    ],
                                ],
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
        return new tool_requirement(profile::TEACHER, 'grades.read', ['gradereport/grader:view', 'moodle/grade:viewall']);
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
            !has_capability('gradereport/grader:view', $context, $call->user)
            || !has_capability('moodle/grade:viewall', $context, $call->user)
        ) {
            throw new tool_exception('permission_denied', 'You do not have permission to do this here.');
        }
        $viewhidden = has_capability('moodle/grade:viewhidden', $context, $call->user);
        $items = [];
        $gradeitems = \grade_item::fetch_all(['courseid' => $course->id]) ?: [];
        uasort($gradeitems, static fn($a, $b) => (int) $a->sortorder <=> (int) $b->sortorder);
        foreach ($gradeitems as $item) {
            if (!$viewhidden && $item->is_hidden()) {
                continue;
            }
            $items[(int) $item->id] = $item;
        }
        $learners = report_helper::course_learners($course, $context, $call->user);
        [$page, $next] = self::page($learners, $args);
        $grades = [];
        if ($page && $items) {
            [$inusers, $uparams] = $DB->get_in_or_equal(array_map(fn($u) => (int) $u->id, $page), SQL_PARAMS_NAMED, 'u');
            [$initems, $iparams] = $DB->get_in_or_equal(array_keys($items), SQL_PARAMS_NAMED, 'i');
            $rows = $DB->get_recordset_select(
                'grade_grades',
                "userid {$inusers} AND itemid {$initems}",
                $uparams + $iparams,
                '',
                'id, userid, itemid, finalgrade, hidden'
            );
            foreach ($rows as $row) {
                $grades[(int) $row->userid][(int) $row->itemid] = $row;
            }
            $rows->close();
        }
        $students = [];
        foreach ($page as $user) {
            $row = [];
            foreach ($items as $itemid => $item) {
                $grade = $grades[(int) $user->id][$itemid] ?? null;
                $hidden = $grade && ((int) $grade->hidden === 1 || ((int) $grade->hidden > 1 && (int) $grade->hidden > time()));
                // Course and category totals include hidden grades: only who may see hidden grades gets them.
                $value = $grade && $grade->finalgrade !== null && ($viewhidden || !$hidden)
                    && ($viewhidden || !in_array((string) $item->itemtype, ['course', 'category'], true))
                    ? self::label(grade_format_gradevalue((float) $grade->finalgrade, $item, true)) : null;
                $row[] = ['item_id' => $itemid, 'grade' => $value];
            }
            $students[] = ['user_id' => (int) $user->id, 'full_name' => people::name($user, $context), 'grades' => $row];
        }
        $list = [];
        foreach ($items as $itemid => $item) {
            $list[] = [
                'item_id' => $itemid,
                'name' => self::label($item->get_name(true)),
                'type' => (string) $item->itemtype,
                'grade_max' => $item->gradetype == GRADE_TYPE_VALUE ? (float) $item->grademax : null,
            ];
        }
        $result = new tool_result([
            'course_id' => (int) $course->id,
            // Read as stored: grade_needs_regrade_final_grades() would create the course grade item when missing.
            'needs_regrade' => (bool) $DB->get_field(
                'grade_items',
                'needsupdate',
                ['courseid' => $course->id, 'itemtype' => 'course']
            ),
            'items' => $list,
            'students' => $students,
            'total' => count($learners),
            'url' => (new \moodle_url('/grade/report/grader/index.php', ['id' => $course->id]))->out(false),
        ], count($students), $next);
        $result->thirdparty = count($students);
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
        return ['course_id', 'needs_regrade', 'total', 'url',
            'items' => ['*' => ['item_id', 'name', 'type', 'grade_max']],
            'students' => ['*' => ['user_id', 'full_name', 'grades' => ['*' => ['item_id', 'grade']]]]];
    }
}
