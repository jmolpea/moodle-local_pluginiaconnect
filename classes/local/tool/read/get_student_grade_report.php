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
 * Amendment 3, C.4: the grades of one student of a course, item by item, as the user report lists them.
 *
 * Extended connection (D31). Needs gradereport/user:view and moodle/grade:viewall in the course; hidden items and
 * hidden grades only with moodle/grade:viewhidden. The student must be a learner the caller sees (separate groups
 * apply, report_helper::course_learners()). The grades are read as stored: the core path of the user report
 * recalculates the final grades when it loads, so this tool does not use it and says instead when the course has a
 * recalculation pending. It counts one person for the exposure budget. No feedback text.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class get_student_grade_report extends base_tool {
    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'get_student_grade_report';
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
            'Get student grade report',
            'Returns the grades of one student of a course, item by item, for a teacher who sees every grade of the '
                . 'course: item name, type, grade as the gradebook displays it and maximum. Hidden items and grades only '
                . 'for those who may see hidden grades, and only students the teacher sees (separate groups apply). The '
                . 'grades are read as stored and never recalculated; needs_regrade says when a recalculation is pending.',
            [
                'course_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Course identifier.'],
                'user_id' => [
                    'type' => 'integer', 'minimum' => 1,
                    'description' => "Identifier of the student, as returned by 'list_course_participants'.",
                ],
            ],
            ['course_id', 'user_id'],
            [
                'type' => 'object',
                'properties' => [
                    'course_id' => ['type' => 'integer'],
                    'user_id' => ['type' => 'integer'],
                    'full_name' => ['type' => 'string'],
                    'needs_regrade' => ['type' => 'boolean'],
                    'items' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'item_id' => ['type' => 'integer'],
                                'name' => ['type' => 'string'],
                                'type' => ['type' => 'string'],
                                'grade' => ['type' => ['string', 'null']],
                                'grade_max' => ['type' => ['number', 'null']],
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
        return new tool_requirement(profile::TEACHER, 'grades.read', ['gradereport/user:view', 'moodle/grade:viewall']);
    }

    /**
     * The student is another user.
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
            !has_capability('gradereport/user:view', $context, $call->user)
            || !has_capability('moodle/grade:viewall', $context, $call->user)
        ) {
            throw new tool_exception('permission_denied', 'You do not have permission to do this here.');
        }
        $learners = report_helper::course_learners($course, $context, $call->user);
        $user = $learners[(int) $args['user_id']] ?? null;
        if ($user === null) {
            // Same answer for a user who does not exist, is not a learner here or is in a group the caller cannot see.
            throw new tool_exception('not_found', 'Student not found in this course.');
        }
        $viewhidden = has_capability('moodle/grade:viewhidden', $context, $call->user);
        $gradeitems = \grade_item::fetch_all(['courseid' => $course->id]) ?: [];
        uasort($gradeitems, static fn($a, $b) => (int) $a->sortorder <=> (int) $b->sortorder);
        $items = [];
        foreach ($gradeitems as $item) {
            if ($viewhidden || !$item->is_hidden()) {
                $items[(int) $item->id] = $item;
            }
        }
        $grades = [];
        if ($items) {
            [$initems, $params] = $DB->get_in_or_equal(array_keys($items), SQL_PARAMS_NAMED, 'i');
            $grades = $DB->get_records_select(
                'grade_grades',
                "userid = :userid AND itemid {$initems}",
                $params + ['userid' => (int) $user->id],
                '',
                'itemid, finalgrade, hidden'
            );
        }
        $list = [];
        foreach ($items as $itemid => $item) {
            $grade = $grades[$itemid] ?? null;
            $hidden = $grade && ((int) $grade->hidden === 1 || ((int) $grade->hidden > 1 && (int) $grade->hidden > time()));
            $list[] = [
                'item_id' => $itemid,
                'name' => self::label($item->get_name(true)),
                'type' => (string) $item->itemtype,
                // Course and category totals include hidden grades: only who may see hidden grades gets them.
                'grade' => $grade && $grade->finalgrade !== null && ($viewhidden || !$hidden)
                    && ($viewhidden || !in_array((string) $item->itemtype, ['course', 'category'], true))
                    ? self::label(grade_format_gradevalue((float) $grade->finalgrade, $item, true)) : null,
                'grade_max' => $item->gradetype == GRADE_TYPE_VALUE ? (float) $item->grademax : null,
            ];
        }
        $result = new tool_result([
            'course_id' => (int) $course->id,
            'user_id' => (int) $user->id,
            'full_name' => people::name($user, $context),
            // Read as stored: grade_needs_regrade_final_grades() would create the course grade item when missing.
            'needs_regrade' => (bool) $DB->get_field(
                'grade_items',
                'needsupdate',
                ['courseid' => $course->id, 'itemtype' => 'course']
            ),
            'items' => $list,
            'url' => (new \moodle_url('/grade/report/user/index.php', ['id' => $course->id, 'userid' => $user->id]))->out(false),
        ], count($list));
        $result->thirdparty = 1;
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
        return ['course_id', 'user_id', 'full_name', 'needs_regrade', 'url',
            'items' => ['*' => ['item_id', 'name', 'type', 'grade', 'grade_max']]];
    }
}
