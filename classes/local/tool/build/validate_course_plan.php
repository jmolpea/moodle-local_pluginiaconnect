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
use local_pluginiaconnect\local\tool\base_tool;
use local_pluginiaconnect\local\tool\call_context;
use local_pluginiaconnect\local\tool\tool_definition;
use local_pluginiaconnect\local\tool\tool_requirement;
use local_pluginiaconnect\local\tool\tool_result;

/**
 * Amendment 4, B4: checks a whole course plan without changing anything.
 *
 * Course-building connection (E4-5), scope build.read, teacher profile; a plan with a new course needs the manager
 * profile, as apply_course_plan. The arguments are the plan itself (spec section 3), the same as those of
 * apply_course_plan. It returns every problem found, each with the path of the field, the counts of what the plan
 * would create and the summary that would be shown on the approval page, as lines. The parts of the plan are open
 * objects in its input schema (properties()), so the pipeline, which stops at the first problem, only checks the top
 * level; plan_service checks the whole plan against its schema and the rules of the site and collects every problem.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class validate_course_plan extends base_tool {
    /** @var int Most members of an open part of the plan (the closed schema has fewer: more is reported, not checked). */
    private const MAX_MEMBERS = 30;

    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'validate_course_plan';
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
        $counts = [
            'type' => 'object',
            'properties' => [
                'sections' => ['type' => 'integer'],
                'activities' => ['type' => 'integer'],
                'questions' => ['type' => 'integer'],
                'enrolment_methods' => ['type' => 'integer'],
            ],
        ];
        return new tool_definition(
            self::name(),
            'Validate course plan',
            'Checks a whole course plan without changing anything: the course or new course, its settings, the general '
                . 'section, the sections with their activities, settings, add-ons and quiz questions, and the enrolment '
                . 'methods, against the rules and permissions of this site. It returns every problem found with the path '
                . 'of the field (for example sections[2].activities[0].settings.grade), the counts of what the plan would '
                . "create and, as lines, the summary that apply_course_plan would show for approval. The plan takes the same "
                . 'form as the arguments of apply_course_plan.',
            self::properties(),
            [],
            [
                'type' => 'object',
                'properties' => [
                    'valid' => ['type' => 'boolean'],
                    'complete' => ['type' => 'boolean'],
                    'errors' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'path' => ['type' => 'string'],
                                'message' => ['type' => 'string'],
                                'code' => ['type' => 'string'],
                            ],
                        ],
                    ],
                    'counts' => $counts,
                    'summary' => ['type' => 'array', 'items' => ['type' => 'string']],
                ],
            ]
        );
    }

    /**
     * Input schema: the members of a plan, with its parts (the course settings, the general section, each section and
     * each enrolment method) as open objects, so that the pipeline does not stop at the first problem inside them;
     * plan_service::validate() checks the whole plan against plan_service::schema() and lists every problem with its
     * path. apply_course_plan keeps the closed schema.
     *
     * @return array Property name => schema.
     */
    public static function properties(): array {
        $properties = plan_service::schema()['properties'];
        $open = static fn(array $schema, string $more): array => [
            'type' => 'object',
            'additionalProperties' => true,
            'maxProperties' => self::MAX_MEMBERS,
            'description' => trim((string) ($schema['description'] ?? '') . ' ' . $more),
        ];
        $properties['course'] = $open($properties['course'], "The same members as 'course' of apply_course_plan.");
        $properties['general_section'] = $open($properties['general_section'], "Members: 'summary' and 'activities'.");
        $properties['sections']['items'] = $open($properties['sections']['items'], "Members: 'ref', 'name', 'summary', "
            . "'visible', 'availability' and 'activities', as in apply_course_plan.");
        $properties['enrolment_methods']['items'] = $open($properties['enrolment_methods']['items'], "An enrolment "
            . "method: 'type' and 'settings', as in apply_course_plan.");
        return $properties;
    }

    /**
     * Requirements: the teacher profile and the read scope of the course-building connection (E4-8, E4-9).
     *
     * @return tool_requirement
     */
    public static function requirement(): tool_requirement {
        return new tool_requirement(profile::TEACHER, 'build.read');
    }

    /**
     * The course of the plan, or the category of its new course.
     *
     * @param array $args Validated arguments.
     * @return \context
     */
    public function resolve_context(array $args): \context {
        return plan_service::context($args);
    }

    /**
     * Runs the tool.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call data.
     * @return tool_result
     */
    public function execute(array $args, call_context $call): tool_result {
        $report = plan_service::validate($args, $call->grant->profile);
        try {
            $summary = plan_service::describe_lines($args);
        } catch (\Throwable $e) {
            $summary = [];
        }
        return new tool_result([
            'valid' => $report['valid'],
            'complete' => $report['complete'],
            'errors' => $report['errors'],
            'counts' => $report['counts'],
            'summary' => $summary,
        ], count($report['errors']));
    }

    /**
     * Output fields.
     *
     * @param string $profile Profile.
     * @return array
     */
    public static function output_fields(string $profile): array {
        return [
            'valid',
            'complete',
            'errors' => ['*' => ['path', 'message', 'code']],
            'counts' => ['sections', 'activities', 'questions', 'enrolment_methods'],
            'summary',
        ];
    }
}
