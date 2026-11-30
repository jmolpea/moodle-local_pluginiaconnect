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

use local_pluginiaconnect\local\policy\context_filter;
use local_pluginiaconnect\local\policy\profile;
use local_pluginiaconnect\local\tool\base_tool;
use local_pluginiaconnect\local\tool\call_context;
use local_pluginiaconnect\local\tool\tool_definition;
use local_pluginiaconnect\local\tool\tool_exception;
use local_pluginiaconnect\local\tool\tool_requirement;
use local_pluginiaconnect\local\tool\tool_result;

/**
 * Amendment 3, C.4: courses of one category, for a manager.
 *
 * Extended connection (D31). Needs moodle/category:viewcourselist in the category; a hidden category only with
 * moodle/category:viewhiddencategories (core_course_category::get() applies both). The courses are read from the category
 * and checked for the caller (hidden ones only with moodle/course:viewhiddencourses in the course) and against the
 * scope of the connector (context_filter). Direct children only. Paginated.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class list_category_courses extends base_tool {
    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'list_category_courses';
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
            'List category courses',
            'Lists the courses directly inside a course category, as the course list of the site shows them to a '
                . 'manager: name, short name, visibility and start and end dates. '
                . 'Only the courses directly inside it, not those of its subcategories.',
            [
                'category_id' => [
                    'type' => 'integer', 'minimum' => 1,
                    'description' => "Category identifier, as returned by 'list_categories'.",
                ],
            ] + self::paging_properties(),
            ['category_id'],
            [
                'type' => 'object',
                'properties' => [
                    'category_id' => ['type' => 'integer'],
                    'category_name' => ['type' => 'string'],
                    'courses' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'course_id' => ['type' => 'integer'],
                                'full_name' => ['type' => 'string'],
                                'short_name' => ['type' => 'string'],
                                'visible' => ['type' => 'boolean'],
                                'start_date' => ['type' => ['string', 'null'], 'format' => 'date-time'],
                                'end_date' => ['type' => ['string', 'null'], 'format' => 'date-time'],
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
        return new tool_requirement(profile::MANAGER, 'manage.read', ['moodle/category:viewcourselist']);
    }

    /**
     * The category the call is about.
     *
     * @param array $args Validated arguments.
     * @return \context
     */
    public function resolve_context(array $args): \context {
        $context = \context_coursecat::instance((int) $args['category_id'], IGNORE_MISSING);
        if (!$context) {
            throw new tool_exception('not_found', self::ITEM_NOT_FOUND);
        }
        return $context;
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
        $category = \core_course_category::get((int) $args['category_id'], IGNORE_MISSING, false, $call->user);
        if (!$category) {
            throw new tool_exception('not_found', self::ITEM_NOT_FOUND);
        }
        // Read directly and checked for the caller: the course list of the core decides visibility for the session user.
        $courses = array_filter(
            $DB->get_records(
                'course',
                ['category' => $category->id],
                'fullname, id',
                'id, fullname, shortname, visible, startdate, enddate'
            ),
            fn($course) => context_filter::is_course_allowed((int) $course->id) && ($course->visible
                || has_capability('moodle/course:viewhiddencourses', \context_course::instance($course->id), $call->user))
        );
        [$page, $next] = self::page($courses, $args);
        $list = [];
        foreach ($page as $course) {
            $context = \context_course::instance($course->id);
            $list[] = [
                'course_id' => (int) $course->id,
                'full_name' => self::label(format_string($course->fullname, true, ['context' => $context])),
                'short_name' => self::label(format_string($course->shortname, true, ['context' => $context])),
                'visible' => (bool) $course->visible,
                'start_date' => self::iso((int) $course->startdate),
                'end_date' => self::iso((int) $course->enddate),
                'url' => (new \moodle_url('/course/view.php', ['id' => $course->id]))->out(false),
            ];
        }
        return new tool_result([
            'category_id' => (int) $category->id,
            'category_name' => self::label($category->get_formatted_name()),
            'courses' => $list,
            'total' => count($courses),
        ], count($list), $next);
    }

    /**
     * Output fields.
     *
     * @param string $profile Profile of the token.
     * @return array
     */
    public static function output_fields(string $profile): array {
        if (!profile::at_least($profile, profile::MANAGER)) {
            return [];
        }
        return ['category_id', 'category_name', 'total', 'courses' => ['*' => ['course_id', 'full_name', 'short_name',
            'visible', 'start_date', 'end_date', 'url']]];
    }
}
