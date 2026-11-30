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
use local_pluginiaconnect\local\tool\own_grade;
use local_pluginiaconnect\local\tool\tool_definition;
use local_pluginiaconnect\local\tool\tool_exception;
use local_pluginiaconnect\local\tool\tool_requirement;
use local_pluginiaconnect\local\tool\tool_result;

/**
 * Amendment 3, C.2.16: the signed-in user's own results in a lesson, an H5P activity or a SCORM package.
 *
 * Capabilities verified in 4.5 and 5.3: mod/lesson:view and mod/h5pactivity:view exist; SCORM has no view capability,
 * so mod/scorm:viewscores (the one its pages check before showing scores) is used. Only scores and counts: never the
 * detailed results of H5P, the pages or answers of a lesson nor the interactions of a SCORM package, which carry the
 * correct answers (T53). H5P attempts only when the activity lets the user review their own attempts
 * (manager::can_view_own_attempts()). The grade comes from the gradebook, with hidden grades left out.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class get_my_activity_results extends base_tool {
    /** @var int Most attempts listed; attempt_count gives them all. */
    private const MAX_ATTEMPTS = 50;

    /** @var array Module => capability needed. */
    private const MODULES = [
        'lesson' => 'mod/lesson:view',
        'h5pactivity' => 'mod/h5pactivity:view',
        'scorm' => 'mod/scorm:viewscores',
    ];

    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'get_my_activity_results';
    }

    /**
     * Tool definition.
     *
     * @return tool_definition
     */
    public static function definition(): tool_definition {
        return new tool_definition(
            self::name(),
            'Get my activity results',
            'Returns the results of the signed-in user in one lesson, H5P activity or SCORM package: the grade in the '
                . 'gradebook when it is shown to them and their attempts with score and date. Only scores are returned, '
                . 'never questions, answers or detailed results.',
            [
                'activity_id' => [
                    'type' => 'integer', 'minimum' => 1,
                    'description' => "Identifier of the activity, as returned by 'get_course_outline'.",
                ],
            ],
            ['activity_id'],
            [
                'type' => 'object',
                'properties' => [
                    'activity_id' => ['type' => 'integer'],
                    'name' => ['type' => 'string'],
                    'type' => ['type' => 'string'],
                    'grade' => ['type' => ['string', 'null']],
                    'attempt_count' => ['type' => 'integer'],
                    'attempts' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'attempt' => ['type' => 'integer'],
                                'score' => ['type' => ['number', 'null']],
                                'max_score' => ['type' => ['number', 'null']],
                                'completed' => ['type' => ['boolean', 'null']],
                                'time' => ['type' => ['string', 'null'], 'format' => 'date-time'],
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
        return new tool_requirement(profile::STUDENT, 'grades.read');
    }

    /**
     * The activity the call is about.
     *
     * @param array $args Validated arguments.
     * @return \context
     */
    public function resolve_context(array $args): \context {
        $cm = get_coursemodule_from_id('', (int) $args['activity_id']);
        if (!$cm) {
            throw self::activity_not_found('Activity', (int) $args['activity_id']);
        }
        self::course((int) $cm->course);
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
        $cm = get_coursemodule_from_id('', (int) $args['activity_id']);
        if (!$cm) {
            throw self::activity_not_found('Activity', (int) $args['activity_id']);
        }
        $course = self::course((int) $cm->course);
        $info = self::visible_activity($course, (int) $cm->id, 'Activity');
        $modname = (string) $info->modname;
        if (!isset(self::MODULES[$modname])) {
            throw new tool_exception('validation_error', 'This tool reads lessons, H5P activities and SCORM packages only.');
        }
        $context = \context_module::instance($info->id);
        if (!has_capability(self::MODULES[$modname], $context, $call->user)) {
            throw new tool_exception('permission_denied', 'You do not have permission to do this here.');
        }
        $userid = (int) $call->user->id;
        $grade = own_grade::of($course, $modname, (int) $info->instance, $call->user);
        // The lesson page shows the grade only with the course setting "show grades" on (mod/lesson/renderer.php).
        if ($modname === 'lesson' && empty($course->showgrades)) {
            $grade = ['grade' => null, 'feedback' => null, 'graded_at' => null, 'hidden' => true];
        }
        // Scores of attempts are grades too: none while the gradebook hides the grade.
        $scoreshidden = $grade['hidden'];
        $attempts = [];
        $count = 0;
        if ($modname === 'lesson') {
            // The score of each lesson attempt is the grade itself: shown only while the gradebook shows it.
            // The number of attempts is withheld with their scores: each row of lesson_grades is a graded attempt.
            $count = $scoreshidden ? null
                : (int) $DB->count_records('lesson_grades', ['lessonid' => $info->instance, 'userid' => $userid]);
            $rows = $scoreshidden ? [] : $DB->get_records(
                'lesson_grades',
                ['lessonid' => $info->instance, 'userid' => $userid],
                'completed, id',
                'id, grade, completed',
                0,
                self::MAX_ATTEMPTS
            );
            $number = 0;
            foreach ($rows as $row) {
                $attempts[] = ['attempt' => ++$number, 'score' => round((float) $row->grade, 2), 'max_score' => 100.0,
                    'completed' => true, 'time' => self::iso((int) $row->completed)];
            }
        } else if ($modname === 'h5pactivity') {
            $manager = \mod_h5pactivity\local\manager::create_from_coursemodule($info);
            $count = null;
            if (!$scoreshidden && $manager->can_view_own_attempts($call->user)) {
                $rows = $DB->get_records(
                    'h5pactivity_attempts',
                    ['h5pactivityid' => $info->instance, 'userid' => $userid],
                    'attempt',
                    'id, attempt, rawscore, maxscore, completion, timecreated',
                    0,
                    self::MAX_ATTEMPTS
                );
                foreach ($rows as $row) {
                    $attempts[] = [
                        'attempt' => (int) $row->attempt,
                        'score' => $row->rawscore === null ? null : (float) $row->rawscore,
                        'max_score' => $row->maxscore === null ? null : (float) $row->maxscore,
                        'completed' => $row->completion === null ? null : (bool) $row->completion,
                        'time' => self::iso((int) $row->timecreated),
                    ];
                }
                // The number of attempts is given only where the attempts themselves are.
                $count = (int) $DB->count_records(
                    'h5pactivity_attempts',
                    ['h5pactivityid' => $info->instance, 'userid' => $userid]
                );
            }
        } else {
            require_once($CFG->dirroot . '/mod/scorm/locallib.php');
            $scorm = $DB->get_record('scorm', ['id' => $info->instance], '*', MUST_EXIST);
            $count = (int) scorm_get_attempt_count($userid, $scorm);
        }
        $data = [
            'activity_id' => (int) $info->id,
            'name' => self::label($info->get_formatted_name()),
            'type' => $modname,
            'grade' => $grade['grade'],
            'attempt_count' => $count,
            'attempts' => $attempts,
            'url' => (new \moodle_url('/mod/' . $modname . '/view.php', ['id' => $info->id]))->out(false),
        ];
        // Where the attempts are withheld, so is their number: the field is left out, as the schema allows.
        if ($count === null) {
            unset($data['attempt_count']);
        }
        return new tool_result($data, 1);
    }

    /**
     * Output fields.
     *
     * @param string $profile Profile of the token.
     * @return array
     */
    public static function output_fields(string $profile): array {
        return ['activity_id', 'name', 'type', 'grade', 'attempt_count', 'url',
            'attempts' => ['*' => ['attempt', 'score', 'max_score', 'completed', 'time']]];
    }
}
