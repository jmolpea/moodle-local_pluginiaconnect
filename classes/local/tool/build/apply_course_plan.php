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

namespace local_pluginiaconnect\local\tool\build;

use local_pluginiaconnect\local\build\plan_service;
use local_pluginiaconnect\local\policy\profile;
use local_pluginiaconnect\local\tool\call_context;
use local_pluginiaconnect\local\tool\tool_definition;
use local_pluginiaconnect\local\tool\tool_requirement;
use local_pluginiaconnect\local\tool\tool_result;
use local_pluginiaconnect\local\tool\write_tool;

/**
 * Amendment 4, B5: applies a whole course plan (spec section 3) in one transaction, all or nothing.
 *
 * Course-building connection (E4-5), scope build.write, teacher profile, always with approval on the site (E4-7); a
 * plan with a new course needs the manager profile and moodle/course:create in the category (E4-8). The arguments are
 * the plan itself. The preview validates the whole plan (plan_service::check(), the first problems as an error) and
 * describes its structure with the mandatory warnings, without HTML; the execution validates it again and applies it
 * with the same services as the individual tools, which record the provenance of everything created with the action.
 * The other capabilities of the core are checked by those services in the course.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class apply_course_plan extends write_tool {
    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'apply_course_plan';
    }

    /**
     * Endpoint of the tool (amendment 4, E4-5).
     *
     * @return string
     */
    public static function endpoint(): string {
        return 'build';
    }

    /**
     * Tool definition.
     *
     * @return tool_definition
     */
    public static function definition(): tool_definition {
        $ref = ['type' => ['string', 'null']];
        return new tool_definition(
            self::name(),
            'Apply course plan',
            'Requests applying a whole course plan in one go: an existing course (course_id) or a new hidden course '
                . '(new_course, manager profile), its settings, the general section, sections with their activities, '
                . 'add-ons and quiz questions, and enrolment methods. Sections are added after those of the course, or '
                . 'fill its empty unnamed sections, and everything is created in one transaction, so either all of it '
                . 'is applied or nothing; validate_course_plan checks the same plan without changing anything.'
                . self::approval_text(),
            plan_service::schema()['properties'] + self::control_properties(false),
            [],
            self::result_schema([
                'course_id' => ['type' => 'integer'],
                'course_url' => ['type' => 'string', 'format' => 'uri'],
                'course_created' => ['type' => 'boolean'],
                'course_visible' => ['type' => 'boolean'],
                'sections' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'ref' => $ref,
                            'section_id' => ['type' => 'integer'],
                            'section_number' => ['type' => 'integer'],
                            'reused' => ['type' => 'boolean'],
                        ],
                    ],
                ],
                'activities' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'ref' => $ref,
                            'course_module_id' => ['type' => 'integer'],
                            'type' => ['type' => 'string'],
                            'section_number' => ['type' => 'integer'],
                        ],
                    ],
                ],
                'enrolment_methods' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'type' => ['type' => 'string'],
                            'method_id' => ['type' => 'integer'],
                        ],
                    ],
                ],
                'counts' => [
                    'type' => 'object',
                    'properties' => [
                        'sections' => ['type' => 'integer'],
                        'activities' => ['type' => 'integer'],
                        'questions' => ['type' => 'integer'],
                        'enrolment_methods' => ['type' => 'integer'],
                    ],
                ],
            ]),
            false,
            true,
            false
        );
    }

    /**
     * Requirements: teacher profile, build.write, approval on the site (E4-7, E4-8). A new course needs the manager
     * profile, which plan_service checks.
     *
     * @return tool_requirement
     */
    public static function requirement(): tool_requirement {
        return new tool_requirement(
            profile::TEACHER,
            'build.write',
            [],
            true,
            tool_requirement::APPROVAL_APPROVAL
        );
    }

    /**
     * The course of the plan, or the category of its new course.
     *
     * @param array $args Validated arguments.
     * @return \context
     */
    public function resolve_context(array $args): \context {
        return plan_service::context(self::change_args($args));
    }

    /**
     * Description of the change: the plan is validated whole, then described.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call context.
     * @return string|null
     */
    public function preview(array $args, call_context $call): ?string {
        $plan = self::change_args($args);
        plan_service::check($plan, $call->grant->profile);
        return plan_service::describe($plan);
    }

    /**
     * Applies the plan.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call context.
     * @return tool_result
     */
    public function execute(array $args, call_context $call): tool_result {
        $result = plan_service::apply(
            self::change_args($args),
            (int) $call->user->id,
            $call->actionid,
            $call->grant->profile,
            self::name()
        );
        $counts = $result['counts'];
        $items = $counts['sections'] + $counts['activities'] + $counts['enrolment_methods'];
        return new tool_result($result, $items, null, 'course', (int) $result['course_id']);
    }

    /**
     * Output fields.
     *
     * @param string $profile Profile.
     * @return array
     */
    public static function output_fields(string $profile): array {
        return [
            'course_id',
            'course_url',
            'course_created',
            'course_visible',
            'sections' => ['*' => ['ref', 'section_id', 'section_number', 'reused']],
            'activities' => ['*' => ['ref', 'course_module_id', 'type', 'section_number']],
            'enrolment_methods' => ['*' => ['type', 'method_id']],
            'counts' => ['sections', 'activities', 'questions', 'enrolment_methods'],
        ];
    }
}
