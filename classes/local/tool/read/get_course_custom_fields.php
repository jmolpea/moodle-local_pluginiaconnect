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

use core_course\customfield\course_handler;
use local_pluginiaconnect\local\policy\profile;
use local_pluginiaconnect\local\tool\base_tool;
use local_pluginiaconnect\local\tool\call_context;
use local_pluginiaconnect\local\tool\tool_definition;
use local_pluginiaconnect\local\tool\tool_requirement;
use local_pluginiaconnect\local\tool\tool_result;

/**
 * Amendment 3, C.4: values of the custom fields of a course.
 *
 * Extended connection (D31). The visibility rule of course_handler::can_view(), checked for the caller rather than
 * the session user: a field visible to everyone; a field visible to teachers only with moodle/course:update in the
 * course; a field that is not visible, never. Values in plain text.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class get_course_custom_fields extends base_tool {
    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'get_course_custom_fields';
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
            'Get course custom fields',
            'Returns the custom fields of a course that the manager may see, with their category and their value in '
                . 'plain text. Fields hidden from everyone are never returned.',
            [
                'course_id' => [
                    'type' => 'integer', 'minimum' => 1,
                    'description' => "Course identifier, as returned by 'search_courses'.",
                ],
            ],
            ['course_id'],
            [
                'type' => 'object',
                'properties' => [
                    'fields' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'short_name' => ['type' => 'string'],
                                'name' => ['type' => 'string'],
                                'category' => ['type' => 'string'],
                                'type' => ['type' => 'string'],
                                'value' => ['type' => 'string'],
                            ],
                        ],
                    ],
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
        return new tool_requirement(profile::MANAGER, 'manage.read');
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
        $course = self::course((int) $args['course_id']);
        $context = \context_course::instance($course->id);
        $handler = course_handler::create();
        $canupdate = has_capability('moodle/course:update', $context, $call->user);
        $fields = [];
        foreach ($handler->get_instance_data((int) $course->id, true) as $data) {
            $field = $data->get_field();
            $visibility = (int) $field->get_configdata_property('visibility');
            if (
                $visibility === course_handler::NOTVISIBLE
                || ($visibility === course_handler::VISIBLETOTEACHERS && !$canupdate)
            ) {
                continue;
            }
            $value = $data->export_value();
            $fields[] = [
                'short_name' => self::label($field->get('shortname')),
                'name' => self::label($field->get_formatted_name()),
                'category' => self::label($field->get_category()->get_formatted_name()),
                'type' => (string) $field->get('type'),
                'value' => $value === null ? '' : self::plain((string) $value),
            ];
        }
        return new tool_result(['fields' => $fields], count($fields));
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
        return ['fields' => ['*' => ['short_name', 'name', 'category', 'type', 'value']]];
    }
}
