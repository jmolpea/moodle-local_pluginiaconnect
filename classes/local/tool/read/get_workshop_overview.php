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
use local_pluginiaconnect\local\tool\report_helper;
use local_pluginiaconnect\local\tool\tool_definition;
use local_pluginiaconnect\local\tool\tool_exception;
use local_pluginiaconnect\local\tool\tool_requirement;
use local_pluginiaconnect\local\tool\tool_result;

/**
 * Amendment 3, C.4: phase of a workshop and, per participant, submission and assessments.
 *
 * Extended connection (D31). Needs mod/workshop:viewallsubmissions and mod/workshop:viewallassessments in the
 * activity. Counts and grades only: never the text of a submission or of an assessment, nor who assessed whom.
 * Example submissions do not count. Separate groups apply. Paginated by participant; each one counts for the
 * exposure budget.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class get_workshop_overview extends base_tool {
    /** @var array Phase number of mod_workshop => name returned. */
    private const PHASES = [10 => 'setup', 20 => 'submission', 30 => 'assessment', 40 => 'evaluation', 50 => 'closed'];

    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'get_workshop_overview';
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
            'Get workshop overview',
            'Returns the current phase of a workshop and, for each participant, whether they submitted, the grade of '
                . 'the submission, and how many assessments they were given and completed. Counts and grades only, never '
                . 'texts. For a teacher who may see every submission and assessment. Separate groups apply.',
            [
                'workshop_id' => [
                    'type' => 'integer', 'minimum' => 1,
                    'description' => "Identifier of the workshop activity, as returned by 'get_course_outline'.",
                ],
            ] + self::paging_properties(),
            ['workshop_id'],
            [
                'type' => 'object',
                'properties' => [
                    'workshop_id' => ['type' => 'integer'],
                    'name' => ['type' => 'string'],
                    'phase' => ['type' => 'string', 'enum' => array_values(self::PHASES)],
                    'participants' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'user_id' => ['type' => 'integer'],
                                'full_name' => ['type' => 'string'],
                                'submitted' => ['type' => 'boolean'],
                                'submission_grade_percent' => ['type' => ['number', 'null']],
                                'assessments_allocated' => ['type' => 'integer'],
                                'assessments_done' => ['type' => 'integer'],
                            ],
                        ],
                    ],
                    'total' => ['type' => 'integer'],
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
     * Participants are other users.
     *
     * @return bool
     */
    public static function returns_third_party_data(): bool {
        return true;
    }

    /**
     * The workshop the call is about.
     *
     * @param array $args Validated arguments.
     * @return \context
     */
    public function resolve_context(array $args): \context {
        [$cm] = self::activity('workshop', (int) $args['workshop_id'], 'Workshop');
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
        global $DB;
        [$cm, $course] = self::activity('workshop', (int) $args['workshop_id'], 'Workshop');
        $info = self::visible_activity($course, (int) $cm->id, 'Workshop');
        $context = \context_module::instance($info->id);
        if (
            !has_capability('mod/workshop:viewallsubmissions', $context, $call->user)
            || !has_capability('mod/workshop:viewallassessments', $context, $call->user)
        ) {
            throw new tool_exception('permission_denied', 'You do not have permission to do this here.');
        }
        $workshop = $DB->get_record('workshop', ['id' => $info->instance], 'id, phase', MUST_EXIST);
        $users = report_helper::activity_participants($info, $call->user, 'mod/workshop:submit');
        [$page, $next] = self::page($users, $args);
        $submissions = [];
        $assessments = [];
        if ($page) {
            [$in, $params] = $DB->get_in_or_equal(array_map(fn($u) => (int) $u->id, $page), SQL_PARAMS_NAMED, 'u');
            $params['workshop'] = (int) $workshop->id;
            $rows = $DB->get_records_select(
                'workshop_submissions',
                "workshopid = :workshop AND example = 0 AND authorid {$in}",
                $params,
                'id',
                'id, authorid, grade, gradeover'
            );
            foreach ($rows as $row) {
                $grade = $row->gradeover !== null ? $row->gradeover : $row->grade;
                $submissions[(int) $row->authorid] = $grade === null ? null : round((float) $grade, 2);
            }
            $rows = $DB->get_records_sql(
                "SELECT a.reviewerid, COUNT(a.id) AS allocated,
                        SUM(CASE WHEN a.grade IS NULL THEN 0 ELSE 1 END) AS done
                   FROM {workshop_assessments} a
                   JOIN {workshop_submissions} s ON s.id = a.submissionid
                  WHERE s.workshopid = :workshop AND s.example = 0 AND a.reviewerid {$in}
               GROUP BY a.reviewerid",
                $params
            );
            foreach ($rows as $row) {
                $assessments[(int) $row->reviewerid] = [(int) $row->allocated, (int) $row->done];
            }
        }
        $participants = [];
        foreach ($page as $user) {
            $id = (int) $user->id;
            $participants[] = [
                'user_id' => $id,
                'full_name' => people::name($user, $context),
                'submitted' => array_key_exists($id, $submissions),
                'submission_grade_percent' => $submissions[$id] ?? null,
                'assessments_allocated' => $assessments[$id][0] ?? 0,
                'assessments_done' => $assessments[$id][1] ?? 0,
            ];
        }
        $result = new tool_result([
            'workshop_id' => (int) $info->id,
            'name' => self::label($info->get_formatted_name()),
            'phase' => self::PHASES[(int) $workshop->phase] ?? 'setup',
            'participants' => $participants,
            'total' => count($users),
            'url' => (new \moodle_url('/mod/workshop/view.php', ['id' => $info->id]))->out(false),
        ], count($participants), $next);
        $result->thirdparty = count($participants);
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
        return ['workshop_id', 'name', 'phase', 'total', 'url', 'participants' => ['*' => ['user_id', 'full_name',
            'submitted', 'submission_grade_percent', 'assessments_allocated', 'assessments_done']]];
    }
}
