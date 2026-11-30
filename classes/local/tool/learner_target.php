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

/**
 * The one person a write of the extended connection acts on (amendment 3, C.5): a learner of the course that the
 * caller sees, never the caller, never an administrator.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class learner_target {
    /**
     * The learner, or 'not_found' when the caller does not see such a learner in the course, with the same answer for
     * the caller and for an administrator so the error does not tell who is one.
     *
     * @param \stdClass $course Course record.
     * @param int $userid User id sent by the caller.
     * @param \stdClass $caller User the call runs as.
     * @return \stdClass
     */
    public static function learner(\stdClass $course, int $userid, \stdClass $caller): \stdClass {
        global $DB;
        $context = \context_course::instance((int) $course->id);
        $learners = report_helper::course_learners($course, $context, $caller);
        if (!isset($learners[$userid]) || is_siteadmin($userid) || $userid === (int) $caller->id) {
            throw new tool_exception('not_found', 'No student with this id that you can see was found in the course.');
        }
        // A person who also holds any other role that reaches the course (teacher, manager...) is not a learner here.
        foreach (get_user_roles($context, $userid, true) as $assignment) {
            if ((string) $DB->get_field('role', 'archetype', ['id' => $assignment->roleid]) !== 'student') {
                throw new tool_exception('not_found', 'No student with this id that you can see was found in the course.');
            }
        }
        return $learners[$userid];
    }

    /**
     * Name of a person as the course shows it.
     *
     * @param \stdClass $user User.
     * @param \stdClass $course Course.
     * @return string
     */
    public static function name(\stdClass $user, \stdClass $course): string {
        return people::name($user, \context_course::instance((int) $course->id));
    }
}
