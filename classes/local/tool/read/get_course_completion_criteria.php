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
use local_pluginiaconnect\local\tool\tool_definition;
use local_pluginiaconnect\local\tool\tool_exception;
use local_pluginiaconnect\local\tool\tool_requirement;
use local_pluginiaconnect\local\tool\tool_result;

/**
 * Amendment 3, C.3.22: the configuration of the completion criteria of a course, never anybody's progress.
 *
 * Needs report/completion:view (the course completion report, report/completion/index.php) or moodle/course:update
 * (the course completion settings page, course/completion.php), verified in 4.5 and 5.3.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class get_course_completion_criteria extends base_tool {
    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'get_course_completion_criteria';
    }

    /**
     * Tool definition.
     *
     * @return tool_definition
     */
    public static function definition(): tool_definition {
        return new tool_definition(
            self::name(),
            'Get course completion criteria',
            'Returns how completion of a course is configured: whether completion tracking is on, whether all or any '
                . 'criteria are needed, and each criterion with its type and what it asks for. It returns the settings '
                . 'only, never the progress of any person.',
            ['course_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Course id.']],
            ['course_id'],
            [
                'type' => 'object',
                'properties' => [
                    'course_id' => ['type' => 'integer'],
                    'completion_enabled' => ['type' => 'boolean'],
                    'aggregation' => ['type' => 'string', 'enum' => ['all', 'any']],
                    'criteria' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'type' => ['type' => 'string'],
                                'title' => ['type' => 'string'],
                                'aggregation' => ['type' => 'string', 'enum' => ['all', 'any']],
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
        return new tool_requirement(profile::TEACHER, 'reports.read');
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
        global $CFG;
        require_once($CFG->libdir . '/completionlib.php');
        $course = self::course((int) $args['course_id']);
        $context = \context_course::instance($course->id);
        if (!has_any_capability(['report/completion:view', 'moodle/course:update'], $context, $call->user)) {
            throw new tool_exception('permission_denied', 'You do not have permission to do this here.');
        }
        $info = new \completion_info($course);
        $word = static fn($method): string => (int) $method === COMPLETION_AGGREGATION_ANY ? 'any' : 'all';
        $criteria = [];
        foreach ($info->get_criteria() as $criterion) {
            $criteria[] = [
                'type' => self::label((string) $criterion->get_type_title()),
                'title' => self::label((string) $criterion->get_title_detailed()),
                'aggregation' => $word($info->get_aggregation_method((int) $criterion->criteriatype)),
            ];
        }
        return new tool_result([
            'course_id' => (int) $course->id,
            'completion_enabled' => (bool) $info->is_enabled(),
            'aggregation' => $word($info->get_aggregation_method()),
            'criteria' => $criteria,
            'url' => (new \moodle_url('/course/completion.php', ['id' => $course->id]))->out(false),
        ], count($criteria));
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
        return ['course_id', 'completion_enabled', 'aggregation', 'url',
            'criteria' => ['*' => ['type', 'title', 'aggregation']]];
    }
}
