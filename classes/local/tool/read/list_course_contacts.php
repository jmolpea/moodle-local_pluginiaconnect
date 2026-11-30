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

use local_pluginiaconnect\local\guardrail\text_sanitizer;
use local_pluginiaconnect\local\policy\profile;
use local_pluginiaconnect\local\tool\base_tool;
use local_pluginiaconnect\local\tool\call_context;
use local_pluginiaconnect\local\tool\tool_definition;
use local_pluginiaconnect\local\tool\tool_requirement;
use local_pluginiaconnect\local\tool\tool_result;

/**
 * Amendment 3, C.2.14: the course contacts of a course, as the course listing shows them.
 *
 * The contacts are the users with a role listed in the "course contacts" setting of the site
 * (core_course_list_element::get_course_contacts()). Name and role only; no e-mail address nor phone. The course
 * access check of the pipeline (can_access_course) applies.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class list_course_contacts extends base_tool {
    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'list_course_contacts';
    }

    /**
     * Tool definition.
     *
     * @return tool_definition
     */
    public static function definition(): tool_definition {
        return new tool_definition(
            self::name(),
            'List course contacts',
            'Lists the contacts of a course the signed-in user can enter, such as its teachers, as the course listing '
                . 'of the site shows them: name and role. Contact details such as e-mail addresses are not returned.',
            ['course_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Course id.']],
            ['course_id'],
            [
                'type' => 'object',
                'properties' => [
                    'course_id' => ['type' => 'integer'],
                    'contacts' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'user_id' => ['type' => 'integer'],
                                'full_name' => ['type' => 'string'],
                                'role' => ['type' => 'string'],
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
        return new tool_requirement(profile::STUDENT, 'courses.read');
    }

    /**
     * Contacts are other users.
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
        $course = self::course((int) $args['course_id']);
        $contacts = [];
        foreach ((new \core_course_list_element($course))->get_course_contacts() as $userid => $contact) {
            $contacts[] = [
                'user_id' => (int) $userid,
                'full_name' => text_sanitizer::clean_plain((string) $contact['username'], 200),
                'role' => self::label((string) $contact['rolename']),
            ];
        }
        $result = new tool_result([
            'course_id' => (int) $course->id,
            'contacts' => $contacts,
            'url' => (new \moodle_url('/course/view.php', ['id' => $course->id]))->out(false),
        ], count($contacts));
        $result->thirdparty = count(array_filter($contacts, static fn($c) => $c['user_id'] !== (int) $call->user->id));
        return $result;
    }

    /**
     * Output fields.
     *
     * @param string $profile Profile of the token.
     * @return array
     */
    public static function output_fields(string $profile): array {
        return ['course_id', 'url', 'contacts' => ['*' => ['user_id', 'full_name', 'role']]];
    }
}
