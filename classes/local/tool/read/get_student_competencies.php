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
use local_pluginiaconnect\local\tool\people;
use local_pluginiaconnect\local\tool\tool_definition;
use local_pluginiaconnect\local\tool\tool_exception;
use local_pluginiaconnect\local\tool\tool_requirement;
use local_pluginiaconnect\local\tool\tool_result;

/**
 * Amendment 3, C.4: competencies of one student in a course, with their rating in the course.
 *
 * Extended connection (D31). Needs competencies switched on and moodle/competency:usercompetencyview in the course;
 * the student must be a participant the caller sees (separate groups apply), otherwise 'not_found'. Short name,
 * rating on the scale of the competency and whether it is proficient; never the evidence nor its notes. Read only:
 * nothing is rated. One student per call, which counts for the exposure budget.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class get_student_competencies extends base_tool {
    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'get_student_competencies';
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
            'Get student competencies',
            'Returns the competencies linked to a course and, for one student, the rating of each in the course and '
                . 'whether it is proficient. Never the evidence. For a teacher who may view user competencies.',
            [
                'course_id' => [
                    'type' => 'integer', 'minimum' => 1,
                    'description' => "Course identifier, as returned by 'list_my_courses'.",
                ],
                'user_id' => [
                    'type' => 'integer', 'minimum' => 1,
                    'description' => "Student, as returned by 'list_course_participants'.",
                ],
            ],
            ['course_id', 'user_id'],
            [
                'type' => 'object',
                'properties' => [
                    'user_id' => ['type' => 'integer'],
                    'full_name' => ['type' => 'string'],
                    'competencies' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'competency_id' => ['type' => 'integer'],
                                'short_name' => ['type' => 'string'],
                                'rating' => ['type' => ['string', 'null']],
                                'proficient' => ['type' => ['boolean', 'null']],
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
        return new tool_requirement(profile::TEACHER, 'reports.read', ['moodle/competency:usercompetencyview']);
    }

    /**
     * The student is another user.
     *
     * @return bool
     */
    public static function returns_third_party_data(): bool {
        return true;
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
        global $DB;
        if (!\core_competency\api::is_enabled()) {
            throw new tool_exception('conflict', 'Competencies are switched off on this site.');
        }
        $course = self::course((int) $args['course_id']);
        $context = \context_course::instance($course->id);
        if (!has_capability('moodle/competency:usercompetencyview', $context, $call->user)) {
            throw new tool_exception('permission_denied', 'You do not have permission to do this here.');
        }
        $userid = (int) $args['user_id'];
        $user = people::visible_enrolled($course, $context, $call->user)[$userid] ?? null;
        if ($user === null) {
            throw new tool_exception('not_found', 'The user was not found in this course or is not visible to you.');
        }
        $links = $DB->get_records('competency_coursecomp', ['courseid' => $course->id], 'sortorder, id', 'id, competencyid');
        $ratings = $DB->get_records_menu(
            'competency_usercompcourse',
            ['courseid' => $course->id, 'userid' => $userid],
            '',
            'competencyid, id'
        );
        $list = [];
        foreach ($links as $link) {
            $competency = new \core_competency\competency((int) $link->competencyid);
            $rating = null;
            $proficient = null;
            if (isset($ratings[(int) $link->competencyid])) {
                $record = new \core_competency\user_competency_course((int) $ratings[(int) $link->competencyid]);
                $grade = $record->get('grade');
                if ($grade !== null) {
                    $items = $competency->get_scale()->load_items();
                    $rating = self::label((string) ($items[(int) $grade - 1] ?? ''));
                    $proficient = (bool) $record->get('proficiency');
                }
            }
            $list[] = [
                'competency_id' => (int) $competency->get('id'),
                'short_name' => self::label(format_string($competency->get('shortname'), true, ['context' => $context])),
                'rating' => $rating,
                'proficient' => $proficient,
            ];
        }
        $result = new tool_result([
            'user_id' => $userid,
            'full_name' => people::name($user, $context),
            'competencies' => $list,
            'url' => (new \moodle_url('/admin/tool/lp/coursecompetencies.php', ['courseid' => $course->id]))->out(false),
        ], count($list));
        $result->thirdparty = 1;
        return $result;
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
        return ['user_id', 'full_name', 'url',
            'competencies' => ['*' => ['competency_id', 'short_name', 'rating', 'proficient']]];
    }
}
