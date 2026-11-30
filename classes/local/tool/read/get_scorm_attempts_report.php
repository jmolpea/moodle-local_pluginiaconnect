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
 * Amendment 3, C.4: attempts and grade of each participant in a SCORM package.
 *
 * Extended connection (D31). Needs mod/scorm:viewreport in the activity. Only the number of attempts and the grade
 * that the core computes with the grading method of the package (scorm_get_attempt_count() and scorm_grade_user(),
 * the same in 4.5 and 5.3, whose tracking tables differ). Never the interactions nor the tracked values. Separate
 * groups apply. Paginated by participant; each one counts for the exposure budget.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class get_scorm_attempts_report extends base_tool {
    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'get_scorm_attempts_report';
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
            'Get SCORM attempts report',
            'Returns, for a teacher who may see the reports of a SCORM package, each participant with the number of '
                . 'attempts and the grade computed with the grading method of the package. Never the interactions '
                . 'nor the answers. Separate groups apply.',
            [
                'scorm_id' => [
                    'type' => 'integer', 'minimum' => 1,
                    'description' => "Identifier of the SCORM activity, as returned by 'get_course_outline'.",
                ],
            ] + self::paging_properties(),
            ['scorm_id'],
            [
                'type' => 'object',
                'properties' => [
                    'scorm_id' => ['type' => 'integer'],
                    'name' => ['type' => 'string'],
                    'max_grade' => ['type' => 'number'],
                    'participants' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'user_id' => ['type' => 'integer'],
                                'full_name' => ['type' => 'string'],
                                'attempts' => ['type' => 'integer'],
                                'grade' => ['type' => ['number', 'null']],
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
     * The SCORM package the call is about.
     *
     * @param array $args Validated arguments.
     * @return \context
     */
    public function resolve_context(array $args): \context {
        [$cm] = self::activity('scorm', (int) $args['scorm_id'], 'SCORM package');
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
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/scorm/locallib.php');
        [$cm, $course] = self::activity('scorm', (int) $args['scorm_id'], 'SCORM package');
        $info = self::visible_activity($course, (int) $cm->id, 'SCORM package');
        $context = \context_module::instance($info->id);
        if (!has_capability('mod/scorm:viewreport', $context, $call->user)) {
            throw new tool_exception('permission_denied', 'You do not have permission to do this here.');
        }
        $scorm = $DB->get_record('scorm', ['id' => $info->instance], '*', MUST_EXIST);
        $users = report_helper::activity_participants($info, $call->user, 'mod/scorm:savetrack');
        [$page, $next] = self::page($users, $args);
        $participants = [];
        foreach ($page as $user) {
            $attempts = (int) scorm_get_attempt_count((int) $user->id, $scorm);
            $participants[] = [
                'user_id' => (int) $user->id,
                'full_name' => people::name($user, $context),
                'attempts' => $attempts,
                'grade' => $attempts > 0 ? round((float) scorm_grade_user($scorm, (int) $user->id), 2) : null,
            ];
        }
        $result = new tool_result([
            'scorm_id' => (int) $info->id,
            'name' => self::label($info->get_formatted_name()),
            'max_grade' => (float) $scorm->maxgrade,
            'participants' => $participants,
            'total' => count($users),
            'url' => (new \moodle_url('/mod/scorm/report.php', ['id' => $info->id]))->out(false),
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
        return ['scorm_id', 'name', 'max_grade', 'total', 'url',
            'participants' => ['*' => ['user_id', 'full_name', 'attempts', 'grade']]];
    }
}
