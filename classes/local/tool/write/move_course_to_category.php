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

use local_pluginiaconnect\local\policy\context_filter;
use local_pluginiaconnect\local\policy\eligibility;
use local_pluginiaconnect\local\policy\profile;
use local_pluginiaconnect\local\tool\call_context;
use local_pluginiaconnect\local\tool\tool_definition;
use local_pluginiaconnect\local\tool\tool_exception;
use local_pluginiaconnect\local\tool\tool_requirement;
use local_pluginiaconnect\local\tool\tool_result;
use local_pluginiaconnect\local\tool\write_tool;

/**
 * Amendment 3, C.5: moves one course to another category.
 *
 * Extended connection (D31), scope manage.write, manager profile. Always with approval on the site. Needs
 * moodle/course:changecategory in the course and moodle/category:manage in the category it leaves and in the one it
 * goes to (the rule of the course management page of the core, which does the move). The destination must be a
 * category the user sees and that is inside the scope of the connector. The summary says when the course will be
 * hidden (destination hidden) and how many roles given in the old categories stop applying and in the new ones
 * start applying. Refused when the course has a category enrolment method and that plugin is on (its sync would
 * unenrol people after the move). Nothing is removed.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class move_course_to_category extends write_tool {
    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'move_course_to_category';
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
            'Move course to category',
            'Requests moving one course to another course category. The summary says whether the course will be hidden '
                . 'and how many roles given in the old and the new categories stop or start applying to it.'
                . self::approval_text(),
            [
                'course_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Course to move.'],
                'category_id' => [
                    'type' => 'integer', 'minimum' => 1,
                    'description' => "Destination category, as returned by 'list_categories'.",
                ],
            ] + self::control_properties(false),
            ['course_id', 'category_id'],
            self::result_schema([
                'course_id' => ['type' => 'integer'],
                'category_id' => ['type' => 'integer'],
                'previous_category_id' => ['type' => 'integer'],
                'visible' => ['type' => 'boolean'],
                'url' => ['type' => 'string', 'format' => 'uri'],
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
            profile::MANAGER,
            'manage.write',
            ['moodle/course:changecategory'],
            true,
            tool_requirement::APPROVAL_APPROVAL
        );
    }

    /**
     * The course.
     *
     * @param array $args Validated arguments.
     * @return \context
     */
    public function resolve_context(array $args): \context {
        return \context_course::instance((int) self::course((int) $args['course_id'])->id);
    }

    /**
     * Role assignments in the category contexts of a path that are not in the other path.
     *
     * @param \context $from Category context whose path is counted.
     * @param \context $other Category context whose path is left out.
     * @return int
     */
    private static function inherited_roles(\context $from, \context $other): int {
        global $DB;
        $ids = array_diff(
            array_map('intval', explode('/', trim($from->path, '/'))),
            array_map('intval', explode('/', trim($other->path, '/')))
        );
        $ids = array_filter($ids, static function (int $id): bool {
            $context = \context::instance_by_id($id, IGNORE_MISSING);
            return $context && $context->contextlevel == CONTEXT_COURSECAT;
        });
        if (!$ids) {
            return 0;
        }
        [$in, $params] = $DB->get_in_or_equal(array_values($ids));
        return $DB->count_records_select('role_assignments', "contextid {$in}", $params);
    }

    /**
     * Checks the move.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call context.
     * @return array [course, origin category, destination category]
     */
    private static function plan(array $args, call_context $call): array {
        global $DB;
        $course = self::course((int) $args['course_id']);
        $origin = \core_course_category::get((int) $course->category, IGNORE_MISSING, true, $call->user);
        $destination = \core_course_category::get((int) $args['category_id'], IGNORE_MISSING, false, $call->user);
        if (!$destination || !context_filter::is_category_allowed((int) $destination->id)) {
            throw new tool_exception('not_found', 'The category was not found or is not visible to you.');
        }
        if ((int) $destination->id === (int) $course->category) {
            throw new tool_exception('conflict', 'The course is already in that category.');
        }
        foreach ([$origin, $destination] as $category) {
            if (!$category || !has_capability('moodle/category:manage', $category->get_context(), $call->user)) {
                throw new tool_exception('permission_denied', 'You cannot move courses out of or into these categories.');
            }
        }
        // The change lands in the destination too: the write capability of the connector and the manager profile have
        // to hold there as well, as the call pipeline checks them in the course (review 1127, I3).
        $destcontext = $destination->get_context();
        $effective = eligibility::effective_profile((int) $call->user->id, $call->grant->profile, $destcontext);
        if (
            !has_capability(eligibility::CAP_WRITE, $destcontext, $call->user)
            || $effective === null || !profile::at_least($effective, profile::MANAGER)
        ) {
            throw new tool_exception('permission_denied', 'You cannot move courses out of or into these categories.');
        }
        // Category enrolment enrols the holders of roles in the parent categories: after a move, its next sync unenrols
        // those of the old categories, and a last enrolment removed takes the grades with it (D24, review 3).
        if (enrol_is_enabled('category') && $DB->record_exists('enrol', ['enrol' => 'category', 'courseid' => $course->id])) {
            throw new tool_exception('conflict', 'This course uses category enrolment, which would unenrol people after the '
                . 'move: move it on the site.');
        }
        return [$course, $origin, $destination];
    }

    /**
     * Description of the change.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call context.
     * @return string|null
     */
    public function preview(array $args, call_context $call): ?string {
        [$course, $origin, $destination] = self::plan($args, $call);
        $context = \context_course::instance($course->id);
        $text = "Move the course '" . self::label(format_string($course->fullname, true, ['context' => $context]))
            . "' from the category '" . self::label($origin->get_formatted_name()) . "' to the category '"
            . self::label($destination->get_formatted_name()) . "'.";
        if (!$destination->visible && $course->visible) {
            $text .= ' The destination category is hidden, so the course will be hidden too.';
        } else {
            $text .= ' Its visibility stays as it is (' . ($course->visible ? 'shown' : 'hidden') . ').';
        }
        $lost = self::inherited_roles($origin->get_context(), $destination->get_context());
        $gained = self::inherited_roles($destination->get_context(), $origin->get_context());
        return $text . " Roles given in the old categories that stop applying to the course: {$lost}; roles given "
            . "in the new categories that start applying to it: {$gained}.";
    }

    /**
     * Applies the change through the course management helper of the core, which checks the categories again.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call context.
     * @return tool_result
     */
    public function execute(array $args, call_context $call): tool_result {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/course/lib.php');
        [$course, $origin, $destination] = self::plan($args, $call);
        require_capability('moodle/course:changecategory', \context_course::instance($course->id));
        \core_course\management\helper::move_courses_into_category($destination, [(int) $course->id]);
        return new tool_result([
            'course_id' => (int) $course->id,
            'category_id' => (int) $destination->id,
            'previous_category_id' => (int) $origin->id,
            'visible' => (bool) $DB->get_field('course', 'visible', ['id' => $course->id]),
            'url' => (new \moodle_url('/course/view.php', ['id' => $course->id]))->out(false),
        ], 1, null, 'course', (int) $course->id);
    }

    /**
     * Output fields.
     *
     * @param string $profile Profile.
     * @return array
     */
    public static function output_fields(string $profile): array {
        return ['course_id', 'category_id', 'previous_category_id', 'visible', 'url'];
    }
}
