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

namespace local_pluginiaconnect\local\tool;

use local_pluginiaconnect\local\guardrail\text_sanitizer;

/**
 * The grade of the signed-in user in one activity, as their own grade report shows it (amendment 3, C.2).
 *
 * Read from the gradebook, which is what the user sees: an activity with a marking workflow only sends the grade
 * there once released. A hidden item or grade is left out unless the user may see hidden grades.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class own_grade {
    /**
     * Grade and feedback of the user in the first grade item of an activity, or nulls when nothing is shown.
     *
     * @param \stdClass $course Course record.
     * @param string $modname Module name.
     * @param int $instance Activity instance id.
     * @param \stdClass $user The signed-in user.
     * @return array ['grade' => string|null, 'feedback' => string|null, 'graded_at' => int|null, 'hidden' => bool]
     */
    public static function of(\stdClass $course, string $modname, int $instance, \stdClass $user): array {
        global $CFG;
        require_once($CFG->libdir . '/gradelib.php');
        $empty = ['grade' => null, 'feedback' => null, 'graded_at' => null, 'hidden' => false];
        $grades = grade_get_grades($course->id, 'mod', $modname, $instance, (int) $user->id);
        $item = $grades->items[0] ?? null;
        $grade = $item->grades[(int) $user->id] ?? null;
        if (!$item || !$grade) {
            return $empty;
        }
        $context = \context_course::instance($course->id);
        if (($item->hidden || $grade->hidden) && !has_capability('moodle/grade:viewhidden', $context, $user)) {
            return ['hidden' => true] + $empty;
        }
        $text = $grade->grade === null || $grade->grade === false ? null : (string) $grade->str_long_grade;
        $feedback = $grade->feedback === null || $grade->feedback === ''
            ? null : text_sanitizer::to_plain(format_text(
                (string) $grade->feedback,
                (int) $grade->feedbackformat,
                ['context' => $context, 'noclean' => true, 'para' => false]
            ));
        return [
            'grade' => $text === null ? null : text_sanitizer::clean_plain(strip_tags($text), 200),
            'feedback' => $feedback === '' ? null : $feedback,
            'graded_at' => $text === null ? null : ((int) $grade->dategraded ?: null),
            'hidden' => false,
        ];
    }
}
