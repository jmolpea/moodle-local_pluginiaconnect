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
 * Amendment 3, C.4: definition of the advanced grading form (rubric or marking guide) of an assignment.
 *
 * Extended connection (D31). Needs mod/assign:grade in the activity. Only the definition: criteria, levels, scores
 * and frequently used comments, in plain text. Never a filled-in form, a grade or a student. The grading area is
 * only read: no area or form is created when the assignment has none.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class get_assignment_grading_form extends base_tool {
    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'get_assignment_grading_form';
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
        $criterion = [
            'type' => 'object',
            'properties' => [
                'description' => ['type' => 'string'],
                'short_name' => ['type' => ['string', 'null']],
                'max_score' => ['type' => ['number', 'null']],
                'levels' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'score' => ['type' => 'number'],
                            'definition' => ['type' => 'string'],
                        ],
                    ],
                ],
            ],
        ];
        return new tool_definition(
            self::name(),
            'Get assignment grading form',
            'Returns the advanced grading form of an assignment that the signed-in teacher grades: the method (rubric '
                . 'or marking guide), its name and description, and each criterion with its levels and scores or its '
                . 'maximum score, plus the frequently used comments of a marking guide. Only the definition: never a '
                . 'filled-in form, a grade or a student. When the assignment uses simple direct grading, the method is null.',
            [
                'assignment_id' => [
                    'type' => 'integer', 'minimum' => 1,
                    'description' => "Identifier of the assignment activity, as returned by 'get_course_outline'.",
                ],
            ],
            ['assignment_id'],
            [
                'type' => 'object',
                'properties' => [
                    'assignment_id' => ['type' => 'integer'],
                    'name' => ['type' => 'string'],
                    'method' => ['type' => ['string', 'null'], 'enum' => ['rubric', 'guide', null]],
                    'form_name' => ['type' => ['string', 'null']],
                    'form_description' => ['type' => ['string', 'null']],
                    'criteria' => ['type' => 'array', 'items' => $criterion],
                    'comments' => ['type' => 'array', 'items' => ['type' => 'string']],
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
        return new tool_requirement(profile::TEACHER, 'grades.read');
    }

    /**
     * The assignment the call is about.
     *
     * @param array $args Validated arguments.
     * @return \context
     */
    public function resolve_context(array $args): \context {
        [$cm] = self::activity('assign', (int) $args['assignment_id'], 'Assignment');
        return \context_module::instance($cm->id);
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
        require_once($CFG->dirroot . '/grade/grading/lib.php');
        [$cm, $course] = self::activity('assign', (int) $args['assignment_id'], 'Assignment');
        $info = self::visible_activity($course, (int) $cm->id, 'Assignment');
        $context = \context_module::instance($info->id);
        if (!has_capability('mod/assign:grade', $context, $call->user)) {
            throw new tool_exception('permission_denied', 'You do not have permission to do this here.');
        }
        $data = [
            'assignment_id' => (int) $info->id,
            'name' => self::label($info->get_formatted_name()),
            'method' => null,
            'form_name' => null,
            'form_description' => null,
            'criteria' => [],
            'comments' => [],
            'url' => (new \moodle_url('/mod/assign/view.php', ['id' => $info->id]))->out(false),
        ];
        // The active method is read from the grading area as stored: get_active_method() never creates the area.
        $manager = get_grading_manager($context, 'mod_assign', 'submissions');
        $method = $manager->get_active_method();
        if (!in_array($method, ['rubric', 'guide'], true)) {
            return new tool_result($data);
        }
        $controller = $manager->get_active_controller();
        if ($controller === null || !$controller->is_form_defined()) {
            return new tool_result($data);
        }
        $definition = $controller->get_definition();
        $data['method'] = $method;
        $data['form_name'] = self::label((string) $definition->name);
        $data['form_description'] = self::plain_stored(
            (string) $definition->description,
            $definition->descriptionformat ?? FORMAT_HTML,
            $context
        );
        if ($method === 'rubric') {
            foreach ($definition->rubric_criteria ?? [] as $criterion) {
                $levels = [];
                foreach ($criterion['levels'] ?? [] as $level) {
                    $levels[] = [
                        'score' => (float) $level['score'],
                        'definition' => self::plain_stored(
                            (string) $level['definition'],
                            $level['definitionformat'] ?? FORMAT_HTML,
                            $context
                        ),
                    ];
                }
                $data['criteria'][] = [
                    'description' => self::plain_stored(
                        (string) $criterion['description'],
                        $criterion['descriptionformat'] ?? FORMAT_HTML,
                        $context
                    ),
                    'short_name' => null,
                    'max_score' => $levels ? max(array_column($levels, 'score')) : null,
                    'levels' => $levels,
                ];
            }
        } else {
            foreach ($definition->guide_criteria ?? [] as $criterion) {
                $data['criteria'][] = [
                    'description' => self::plain_stored(
                        (string) $criterion['description'],
                        $criterion['descriptionformat'] ?? FORMAT_HTML,
                        $context
                    ),
                    'short_name' => self::label((string) $criterion['shortname']),
                    'max_score' => (float) $criterion['maxscore'],
                    'levels' => [],
                ];
            }
            foreach ($definition->guide_comments ?? [] as $comment) {
                $data['comments'][] = self::plain_stored(
                    (string) $comment['description'],
                    $comment['descriptionformat'] ?? FORMAT_HTML,
                    $context
                );
            }
        }
        return new tool_result($data, count($data['criteria']));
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
        return ['assignment_id', 'name', 'method', 'form_name', 'form_description', 'comments', 'url',
            'criteria' => ['*' => ['description', 'short_name', 'max_score', 'levels' => ['*' => ['score', 'definition']]]]];
    }
}
