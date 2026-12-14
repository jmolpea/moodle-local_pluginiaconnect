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

namespace local_pluginiaconnect\local\build\type;

use local_pluginiaconnect\local\build\dates;
use local_pluginiaconnect\local\build\html;
use local_pluginiaconnect\local\tool\tool_exception;

/**
 * Workshop (mod_workshop) as a type of the course-building connection (amendment 4, section 3.2).
 *
 * The settings end up in workshop_add_instance() / workshop_update_instance() with the shape of the activity form. The
 * instructions are written straight into the instance fields with editors of itemid 0, which the instance functions leave
 * as they are. workshop_grade_item_category_update() reads the grade categories of both grade items, so they are always
 * filled: from the stored grade items on an update, from the grade category of the activity (or the course category) on
 * a creation. The phase is never changed: a new workshop starts in the setup phase and the teacher switches phases in
 * Moodle. The assessment form of the strategy is not built here. Verified against Moodle 4.5 and 5.3.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class workshop extends \local_pluginiaconnect\extension\activity_type {
    /** @var string[] Grading strategies of a standard Moodle. */
    private const STRATEGIES = ['accumulative', 'comments', 'numerrors', 'rubric'];

    /** @var string[] Date settings => field of the instance. */
    private const DATES = ['submission_start' => 'submissionstart', 'submission_end' => 'submissionend',
        'assessment_start' => 'assessmentstart', 'assessment_end' => 'assessmentend'];

    /** @var string[] HTML settings => field of the instance (its editor is <field>editor). */
    private const TEXTS = ['instructions_submission' => 'instructauthors', 'instructions_assessment' => 'instructreviewers'];

    /** @var string[] Fields of the instance row an update never copies back. */
    private const NOT_COPIED = ['id', 'course', 'timecreated', 'timemodified', 'phase'];

    /**
     * Module name.
     *
     * @return string
     */
    public static function modname(): string {
        return 'workshop';
    }

    /**
     * Short English title.
     *
     * @return string
     */
    public static function title(): string {
        return 'Workshop';
    }

    /**
     * English guidance for an instructional designer.
     *
     * @return string
     */
    public static function purpose(): string {
        return 'Peer assessment in phases: learners submit work, then assess the work of several peers with a form, and get '
            . 'two grades (for their submission and for the quality of their assessments). Choose it when learners should '
            . 'learn by evaluating each other; the teacher builds the assessment form and switches the phases in Moodle.';
    }

    /**
     * JSON schema of the fields under 'settings'.
     *
     * @return array
     */
    public static function settings_schema(): array {
        $date = static fn(string $text): array => [
            'type' => 'string', 'maxLength' => 40,
            'description' => $text . " ISO 8601 date-time with time zone; '' = not set (the teacher switches phases by hand).",
        ];
        $text = static fn(string $what): array => [
            'type' => 'string', 'maxLength' => \local_pluginiaconnect\local\build\limits::MAX_HTML_CHARS,
            'description' => "Instructions for {$what} as HTML (cleaned by the site). Images only from https addresses.",
        ];
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'instructions_submission' => $text('the submission phase'),
                'instructions_assessment' => $text('the assessment phase'),
                'grade' => [
                    'type' => 'integer', 'minimum' => 0, 'maximum' => 100,
                    'description' => 'Maximum grade for the submission. Default 80.',
                ],
                'grading_grade' => [
                    'type' => 'integer', 'minimum' => 0, 'maximum' => 100,
                    'description' => 'Maximum grade for the assessments a learner gives. Default 20.',
                ],
                'submission_start' => $date('Submissions open.'),
                'submission_end' => $date('Submissions close.'),
                'assessment_start' => $date('Assessment opens (not before the submissions close).'),
                'assessment_end' => $date('Assessment closes.'),
                'strategy' => [
                    'type' => 'string', 'enum' => self::STRATEGIES,
                    'description' => "Grading strategy of the assessment form: 'accumulative' (criteria with grades), "
                        . "'comments' (comments only), 'numerrors' (number of errors) or 'rubric'. The form itself is "
                        . 'built by the teacher in Moodle.',
                ],
            ],
        ];
    }

    /**
     * Checks what the schema cannot express on the values sent.
     *
     * @param array $settings Settings sent.
     * @param \stdClass $course Course.
     * @throws tool_exception validation_error.
     */
    public function validate(array $settings, \stdClass $course): void {
        if (isset($settings['strategy']) && !in_array($settings['strategy'], self::installed_strategies(), true)) {
            throw self::invalid('strategy', 'is not available on this site.');
        }
        foreach (self::DATES as $name => $field) {
            if (isset($settings[$name])) {
                dates::parse($settings[$name], $name);
            }
        }
        foreach (self::TEXTS as $name => $field) {
            if (isset($settings[$name])) {
                html::clean($settings[$name], $name);
            }
        }
    }

    /**
     * Writes the settings into the data passed to add_moduleinfo() / update_moduleinfo().
     *
     * @param array $settings Settings sent (all of them for a new activity, the changed ones for an update).
     * @param \stdClass $moduleinfo Module data, changed in place.
     * @param \stdClass $course Course.
     * @param \cm_info|null $cm Existing module for an update, null for a new activity.
     * @throws tool_exception validation_error.
     */
    public function to_moduleinfo(array $settings, \stdClass $moduleinfo, \stdClass $course, ?\cm_info $cm): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/workshop/lib.php');
        require_once($CFG->libdir . '/gradelib.php');

        if ($cm) {
            $record = $DB->get_record('workshop', ['id' => $cm->instance], '*', MUST_EXIST);
            foreach ((array) $record as $field => $value) {
                if (!in_array($field, self::NOT_COPIED, true) && !property_exists($moduleinfo, $field)) {
                    $moduleinfo->$field = $value;
                }
            }
            if (!property_exists($moduleinfo, 'instance')) {
                $moduleinfo->instance = $cm->instance;
            }
            $items = \grade_item::fetch_all(['itemtype' => 'mod', 'itemmodule' => 'workshop', 'iteminstance' => $record->id,
                'courseid' => $record->course]) ?: [];
            foreach ($items as $item) {
                $field = (int) $item->itemnumber === 1 ? 'gradinggradecategory' : 'gradecategory';
                if (!property_exists($moduleinfo, $field)) {
                    $moduleinfo->$field = (int) $item->categoryid;
                }
            }
        } else {
            $config = get_config('workshop');
            $defaults = [
                'strategy' => (string) ($config->strategy ?? 'accumulative'), 'grade' => (int) ($config->grade ?? 80),
                'gradinggrade' => (int) ($config->gradinggrade ?? 20), 'gradedecimals' => (int) ($config->gradedecimals ?? 0),
                'maxbytes' => (int) ($config->maxbytes ?? 0), 'examplesmode' => (int) ($config->examplesmode ?? 0),
                'submissiontypetext' => 1, 'submissiontypefile' => 1, 'nattachments' => 1, 'submissionfiletypes' => '',
                'latesubmissions' => 0, 'useselfassessment' => 0, 'useexamples' => 0, 'overallfeedbackmode' => 1,
                'overallfeedbackfiles' => 0, 'overallfeedbackfiletypes' => '',
                'overallfeedbackmaxbytes' => (int) ($config->maxbytes ?? 0), 'phaseswitchassessment' => 0,
                'submissionstart' => 0, 'submissionend' => 0, 'assessmentstart' => 0, 'assessmentend' => 0,
                'instructauthors' => '', 'instructauthorsformat' => FORMAT_HTML, 'instructreviewers' => '',
                'instructreviewersformat' => FORMAT_HTML, 'conclusion' => '', 'conclusionformat' => FORMAT_HTML,
            ];
            foreach ($defaults as $field => $value) {
                if (!property_exists($moduleinfo, $field)) {
                    $moduleinfo->$field = $value;
                }
            }
        }
        // A grade category chosen for the activity applies to the submission grade, as in the form; a new workshop puts
        // both grade items there, or in the course category.
        if (!empty($moduleinfo->gradecat) && $moduleinfo->gradecat > 0) {
            $moduleinfo->gradecategory = (int) $moduleinfo->gradecat;
        }
        $category = !empty($moduleinfo->gradecat) && $moduleinfo->gradecat > 0 ? (int) $moduleinfo->gradecat
            : (int) \grade_category::fetch_course_category($course->id)->id;
        foreach (['gradecategory', 'gradinggradecategory'] as $field) {
            if (!property_exists($moduleinfo, $field)) {
                $moduleinfo->$field = $category;
            }
        }

        foreach (self::TEXTS as $name => $field) {
            if (array_key_exists($name, $settings)) {
                $moduleinfo->$field = html::clean($settings[$name], $name);
                $moduleinfo->{$field . 'format'} = FORMAT_HTML;
            }
        }
        // The instance functions read the editors; with itemid 0 they keep the texts set above as they are.
        foreach (['instructauthors', 'instructreviewers', 'conclusion'] as $field) {
            $moduleinfo->{$field . 'editor'} = ['text' => (string) ($moduleinfo->$field ?? ''),
                'format' => (int) ($moduleinfo->{$field . 'format'} ?? FORMAT_HTML), 'itemid' => 0];
        }
        if (array_key_exists('grade', $settings)) {
            $moduleinfo->grade = (int) $settings['grade'];
        }
        if (array_key_exists('grading_grade', $settings)) {
            $moduleinfo->gradinggrade = (int) $settings['grading_grade'];
        }
        if (array_key_exists('strategy', $settings)) {
            $moduleinfo->strategy = $settings['strategy'];
        }
        foreach (self::DATES as $name => $field) {
            if (array_key_exists($name, $settings)) {
                $moduleinfo->$field = dates::parse($settings[$name], $name);
            }
        }
        self::check_phases($moduleinfo);
    }

    /**
     * Plain-text summary of the settings sent.
     *
     * @param array $settings Settings sent.
     * @return string[]
     */
    public function describe(array $settings): array {
        $lines = [];
        $texts = ['instructions_submission' => 'Instructions for submission',
            'instructions_assessment' => 'Instructions for assessment'];
        foreach ($texts as $name => $label) {
            if (isset($settings[$name])) {
                $text = content_to_text(html::clean($settings[$name], $name), FORMAT_HTML);
                $text = trim((string) preg_replace('/\s+/u', ' ', $text));
                $lines[] = $label . ': ' . (\core_text::strlen($text) > 200
                    ? rtrim(\core_text::substr($text, 0, 199)) . '…' : $text);
            }
        }
        if (isset($settings['grade'])) {
            $lines[] = 'Maximum grade for submission: ' . (int) $settings['grade'];
        }
        if (isset($settings['grading_grade'])) {
            $lines[] = 'Maximum grade for assessment: ' . (int) $settings['grading_grade'];
        }
        $labels = ['submission_start' => 'Submissions open', 'submission_end' => 'Submissions close',
            'assessment_start' => 'Assessment opens', 'assessment_end' => 'Assessment closes'];
        foreach ($labels as $name => $label) {
            if (isset($settings[$name])) {
                $lines[] = $label . ': ' . dates::shown(dates::parse($settings[$name], $name));
            }
        }
        if (isset($settings['strategy'])) {
            $lines[] = 'Grading strategy: ' . $settings['strategy'] . ' (the assessment form is built in Moodle)';
        }
        $lines[] = 'Phases are switched by the teacher in Moodle; a new workshop starts in the setup phase.';
        return $lines;
    }

    /**
     * Current values of the settings, with the keys of settings_schema().
     *
     * @param \cm_info $cm Course module.
     * @return array
     */
    public function current(\cm_info $cm): array {
        global $DB;
        $record = $DB->get_record('workshop', ['id' => $cm->instance], '*', MUST_EXIST);
        $values = [];
        foreach (self::TEXTS as $name => $field) {
            $text = (string) $record->$field;
            if ((int) $record->{$field . 'format'} !== FORMAT_HTML && $text !== '') {
                $text = format_text(
                    $text,
                    (int) $record->{$field . 'format'},
                    ['context' => $cm->context, 'filter' => false, 'para' => false]
                );
            }
            $values[$name] = $text;
        }
        $values['grade'] = (int) round((float) $record->grade);
        $values['grading_grade'] = (int) round((float) $record->gradinggrade);
        foreach (self::DATES as $name => $field) {
            $values[$name] = dates::iso((int) $record->$field) ?? '';
        }
        $values['strategy'] = (string) $record->strategy;
        return $values;
    }

    /**
     * Whether learners have used the workshop: a real (not example) submission, an aggregated grade, or an assessment
     * of an example by a learner.
     *
     * @param \cm_info $cm Course module.
     * @return bool
     */
    public function has_user_data(\cm_info $cm): bool {
        global $DB;
        if ($DB->record_exists('workshop_submissions', ['workshopid' => $cm->instance, 'example' => 0])) {
            return true;
        }
        if ($DB->record_exists('workshop_aggregations', ['workshopid' => $cm->instance])) {
            return true;
        }
        // The reference assessment of an example has weight 1; the training assessments of learners have weight 0.
        $sql = 'SELECT 1
                  FROM {workshop_assessments} a
                  JOIN {workshop_submissions} s ON s.id = a.submissionid
                 WHERE s.workshopid = :workshopid AND s.example = 1 AND a.weight = 0';
        return $DB->record_exists_sql($sql, ['workshopid' => $cm->instance]);
    }

    /**
     * The checks of the activity form on the phase dates that will be saved.
     *
     * @param \stdClass $moduleinfo Module data.
     * @throws tool_exception validation_error.
     */
    private static function check_phases(\stdClass $moduleinfo): void {
        $sstart = (int) $moduleinfo->submissionstart;
        $send = (int) $moduleinfo->submissionend;
        $astart = (int) $moduleinfo->assessmentstart;
        $aend = (int) $moduleinfo->assessmentend;
        if ($sstart && $send && $sstart >= $send) {
            throw self::invalid('submission_end', "must be later than 'submission_start'.");
        }
        if ($astart && $aend && $astart >= $aend) {
            throw self::invalid('assessment_end', "must be later than 'assessment_start'.");
        }
        $submissionphaseend = max($sstart, $send);
        $assessmentphasestart = min($astart, $aend) ?: max($astart, $aend);
        if ($submissionphaseend && $assessmentphasestart && $assessmentphasestart < $submissionphaseend) {
            throw self::invalid('assessment_start', 'the assessment phase must not start before the submission phase ends.');
        }
    }

    /**
     * Grading strategies installed on the site.
     *
     * @return string[]
     */
    private static function installed_strategies(): array {
        $installed = [];
        foreach (\core_component::get_plugin_list('workshopform') as $name => $path) {
            if (file_exists($path . '/lib.php')) {
                $installed[] = $name;
            }
        }
        return array_values(array_intersect(self::STRATEGIES, $installed));
    }

    /**
     * Validation error with the path of the setting.
     *
     * @param string $name Setting name.
     * @param string $message English message.
     * @return tool_exception
     */
    private static function invalid(string $name, string $message): tool_exception {
        return new tool_exception('validation_error', "{$name}: {$message}");
    }
}
