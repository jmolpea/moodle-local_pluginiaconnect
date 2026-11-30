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

namespace local_pluginiaconnect\local\tool\write;

use local_pluginiaconnect\local\policy\profile;
use local_pluginiaconnect\local\tool\call_context;
use local_pluginiaconnect\local\tool\learner_target;
use local_pluginiaconnect\local\tool\tool_definition;
use local_pluginiaconnect\local\tool\tool_exception;
use local_pluginiaconnect\local\tool\tool_requirement;
use local_pluginiaconnect\local\tool\tool_result;
use local_pluginiaconnect\local\tool\write_tool;

/**
 * Amendment 3, C.5: sets the value of a manual grade item of the gradebook for one student.
 *
 * Extended connection (D31), scope grades.write. Always with approval on the site (C.5). Needs moodle/grade:edit in
 * the course, checked when it is requested and again when it is applied. Only items of type "manual" with numeric
 * grades, not locked for the item nor for the student, and a value within the minimum and maximum of the item. Never
 * the grade of an activity, a category or the course total. Uses grade_item::update_final_grade() of the core. The
 * summary shows the grade as stored, and says when a calculated item is overridden; the grade the student already
 * has is refused as nothing to change.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class set_manual_grade_item_value extends write_tool {
    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'set_manual_grade_item_value';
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
            'Set manual grade item value',
            'Requests setting the grade of one student in one manual grade item of the gradebook, as returned by '
                . "'get_gradebook_matrix'. Only manual items with numeric grades that are not locked, never the grade "
                . 'of an activity nor a total, and never the grade the student already has; in an item calculated by a '
                . 'formula the grade becomes an override.'
                . self::approval_text(),
            [
                'grade_item_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Manual grade item.'],
                'user_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Student of the course.'],
                'grade' => ['type' => 'number', 'description' => 'New grade, within the minimum and maximum of the item.'],
            ] + self::control_properties(false),
            ['grade_item_id', 'user_id', 'grade'],
            self::result_schema([
                'grade_item_id' => ['type' => 'integer'],
                'user_id' => ['type' => 'integer'],
                'grade' => ['type' => ['number', 'null']],
                'previous_grade' => ['type' => ['number', 'null']],
            ]),
            false,
            true,
            true
        );
    }

    /**
     * Requirements.
     *
     * @return tool_requirement
     */
    public static function requirement(): tool_requirement {
        return new tool_requirement(
            profile::TEACHER,
            'grades.write',
            ['moodle/grade:edit'],
            true,
            tool_requirement::APPROVAL_APPROVAL
        );
    }

    /**
     * The course of the item.
     *
     * @param array $args Validated arguments.
     * @return \context
     */
    public function resolve_context(array $args): \context {
        [$item] = self::plan_item($args);
        return \context_course::instance((int) $item->courseid);
    }

    /**
     * The manual item.
     *
     * @param array $args Validated arguments.
     * @return array [grade_item, course]
     */
    private static function plan_item(array $args): array {
        global $CFG;
        require_once($CFG->libdir . '/gradelib.php');
        $item = \grade_item::fetch(['id' => (int) $args['grade_item_id']]);
        if (!$item) {
            throw new tool_exception('not_found', self::ITEM_NOT_FOUND);
        }
        $course = self::course((int) $item->courseid);
        if ($item->itemtype !== 'manual') {
            throw new tool_exception('conflict', 'Only manual grade items can be graded here.');
        }
        if ((int) $item->gradetype !== GRADE_TYPE_VALUE) {
            throw new tool_exception('conflict', 'Only grade items with numeric grades can be graded here.');
        }
        return [$item, $course];
    }

    /**
     * Checks the request.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call context.
     * @return array [grade_item, course, user, previous grade or null, new grade, whether a calculated grade is replaced]
     */
    private static function plan(array $args, call_context $call): array {
        [$item, $course] = self::plan_item($args);
        $user = learner_target::learner($course, (int) $args['user_id'], $call->user);
        $grade = \grade_grade::fetch(['itemid' => $item->id, 'userid' => $user->id]);
        if ($item->is_locked() || ($grade && $grade->is_locked())) {
            throw new tool_exception('conflict', 'This grade is locked.');
        }
        $value = (float) $args['grade'];
        if ($value < (float) $item->grademin || $value > (float) $item->grademax) {
            throw new tool_exception('validation_error', "'grade' must be between " . self::shown_grade($item->grademin)
                . ' and ' . self::shown_grade($item->grademax) . '.');
        }
        $previous = $grade && $grade->finalgrade !== null ? (float) $grade->finalgrade : null;
        // A calculated item is overridden by the change, so the same value is still a change until it is an override.
        $replaces = $item->is_calculated() && !($grade && $grade->is_overridden());
        if ($previous !== null && self::shown_grade($previous) === self::shown_grade($value) && !$replaces) {
            throw new tool_exception('conflict', 'This student already has this grade: nothing to change.');
        }
        return [$item, $course, $user, $previous, $value, $replaces];
    }

    /**
     * A grade as the gradebook stores it (five decimals), without rounding it further nor trailing zeros (review 3).
     *
     * @param float|string|null $value Grade.
     * @return string
     */
    private static function shown_grade($value): string {
        return format_float(round((float) $value, 5), 5, true, true);
    }

    /**
     * Description of the change.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call context.
     * @return string|null
     */
    public function preview(array $args, call_context $call): ?string {
        [$item, $course, $user, $previous, $value, $replaces] = self::plan($args, $call);
        return "Set the grade of '" . self::label(learner_target::name($user, $course)) . "' in the manual item '"
            . self::label(format_string($item->get_name(), true, ['context' => \context_course::instance($course->id)]))
            . "' to " . self::shown_grade($value) . ' (from ' . ($previous === null ? 'no grade' : self::shown_grade($previous))
            . '; range ' . self::shown_grade($item->grademin) . ' to ' . self::shown_grade($item->grademax) . ').'
            . ($replaces ? ' This item is calculated by a formula: the calculated grade of the student is replaced by '
                . 'an override, which the formula no longer updates.' : '');
    }

    /**
     * Applies the change.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call context.
     * @return tool_result
     */
    public function execute(array $args, call_context $call): tool_result {
        [$item, $course, $user, $previous, $value] = self::plan($args, $call);
        require_capability('moodle/grade:edit', \context_course::instance($course->id));
        if (!$item->update_final_grade((int) $user->id, $value, 'gradebook', false, FORMAT_MOODLE, (int) $call->user->id)) {
            throw new tool_exception('conflict', 'The site did not save the grade.');
        }
        return new tool_result([
            'grade_item_id' => (int) $item->id,
            'user_id' => (int) $user->id,
            'grade' => $value,
            'previous_grade' => $previous,
        ], 1, null, 'grade_grades', (int) $item->id);
    }

    /**
     * Output fields.
     *
     * @param string $profile Profile.
     * @return array
     */
    public static function output_fields(string $profile): array {
        return ['grade_item_id', 'user_id', 'grade', 'previous_grade'];
    }
}
