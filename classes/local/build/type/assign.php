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
use local_pluginiaconnect\local\tool\tool_exception;

/**
 * Assignment (mod_assign) as a type of the course-building connection (amendment 4, section 3.2).
 *
 * The settings end up in assign::add_instance() / update_instance() with the shape of the activity form, including the
 * fields of the submission and feedback plugins (assignsubmission_onlinetext_*, assignsubmission_file_*,
 * assignfeedback_comments_*). On an update every field the caller does not send is filled from the stored instance and
 * from the stored configuration of every plugin, so nothing goes back to its default: update_plugin_instance() disables
 * any plugin whose "_enabled" field is missing. Verified against Moodle 4.5 and 5.3 (gradepenalty and multiple marking
 * of 5.x included).
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class assign extends \local_pluginiaconnect\extension\activity_type {
    /** @var string[] Fields of the instance row an update never copies back. */
    private const NOT_COPIED = ['id', 'course', 'timecreated', 'timemodified', 'nosubmissions'];

    /** @var string[] Admin defaults of the activity form (config of 'assign') applied to a new assignment. */
    private const ADMIN_DEFAULTS = ['alwaysshowdescription', 'submissiondrafts', 'requiresubmissionstatement',
        'sendnotifications', 'sendlatenotifications', 'sendstudentnotifications', 'teamsubmission',
        'preventsubmissionnotingroup', 'requireallteammemberssubmit', 'teamsubmissiongroupingid', 'blindmarking', 'hidegrader',
        'markingworkflow', 'markingallocation', 'markinganonymous', 'maxattempts', 'attemptreopenmethod'];

    /** @var string[] Settings mapped to a yes/no field of the instance that the site administrator may lock. */
    private const LOCKABLE = ['submission_statement' => 'requiresubmissionstatement', 'team_submission' => 'teamsubmission',
        'blind_marking' => 'blindmarking'];

    /** @var string[] Date settings => field of the instance. */
    private const DATES = ['allow_submissions_from' => 'allowsubmissionsfromdate', 'due_date' => 'duedate',
        'cutoff_date' => 'cutoffdate', 'grading_due_date' => 'gradingduedate'];

    /** @var int Most accepted file types. */
    private const MAX_TYPES = 50;

    /**
     * Module name.
     *
     * @return string
     */
    public static function modname(): string {
        return 'assign';
    }

    /**
     * Short English title.
     *
     * @return string
     */
    public static function title(): string {
        return 'Assignment';
    }

    /**
     * English guidance for an instructional designer.
     *
     * @return string
     */
    public static function purpose(): string {
        return 'Learners hand in work (online text and/or files) by a due date and the teacher grades it with points or a '
            . 'scale and gives written feedback. Choose it for essays, projects, reports or any product that a teacher '
            . 'assesses individually or per group; use a quiz for automatically marked questions and a workshop when '
            . 'learners should assess each other.';
    }

    /**
     * JSON schema of the fields under 'settings'.
     *
     * @return array
     */
    public static function settings_schema(): array {
        $date = static fn(string $text): array => [
            'type' => 'string', 'maxLength' => 40,
            'description' => $text . " ISO 8601 date-time with time zone, for example 2027-03-01T23:59:00+01:00; '' = not set.",
        ];
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'allow_submissions_from' => $date('Learners cannot submit before this moment.'),
                'due_date' => $date('Due date: later submissions are marked as late.'),
                'cutoff_date' => $date('No submissions are accepted after this moment (not before the due date).'),
                'grading_due_date' => $date('Reminder for teachers: grading expected by this moment (not before the due date).'),
                'online_text' => [
                    'type' => 'boolean',
                    'description' => 'Learners type their submission in an online text editor.',
                ],
                'word_limit' => [
                    'type' => 'integer', 'minimum' => 0, 'maximum' => 100000,
                    'description' => 'Maximum words of the online text; 0 = no limit.',
                ],
                'file_submissions' => [
                    'type' => 'boolean',
                    'description' => 'Learners upload one or more files.',
                ],
                'max_files' => [
                    'type' => 'integer', 'minimum' => 1, 'maximum' => 100,
                    'description' => 'Maximum number of files per submission (the site sets the upper limit, usually 20).',
                ],
                'max_bytes' => [
                    'type' => 'integer', 'minimum' => 0, 'maximum' => 2147483647,
                    'description' => 'Maximum size of each file in bytes; 0 = the course or site limit.',
                ],
                'accepted_types' => [
                    'type' => 'array', 'maxItems' => self::MAX_TYPES, 'uniqueItems' => true,
                    'items' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 100],
                    'description' => "Accepted file types: extensions such as '.pdf' or '.docx', or type groups such as "
                        . "'document' or 'image'. Empty list = any type.",
                ],
                'submission_statement' => [
                    'type' => 'boolean',
                    'description' => 'Learners must accept the submission statement of the site (own work) when submitting.',
                ],
                'team_submission' => [
                    'type' => 'boolean',
                    'description' => 'Learners submit in groups: one submission per group of the course. Cannot change once '
                        . 'there are submissions or grades.',
                ],
                'grade' => [
                    'type' => 'integer', 'minimum' => 0, 'maximum' => 1000,
                    'description' => 'Maximum grade in points (up to the site limit, usually 100); 0 = not graded. Do not '
                        . "send together with 'scale_id'.",
                ],
                'scale_id' => [
                    'type' => 'integer', 'minimum' => 1, 'maximum' => 2147483647,
                    'description' => "Grade with this scale (a scale of the site or of the course) instead of points.",
                ],
                'grade_to_pass' => [
                    'type' => 'number', 'minimum' => 0, 'maximum' => 1000,
                    'description' => 'Grade to pass (points, or position in the scale); 0 = none. Not above the maximum grade.',
                ],
                'feedback_comments' => [
                    'type' => 'boolean',
                    'description' => 'Teachers write feedback comments for each submission.',
                ],
                'blind_marking' => [
                    'type' => 'boolean',
                    'description' => 'Anonymous submissions: teachers do not see who submitted while grading. Cannot change '
                        . 'once there are submissions or grades.',
                ],
                'completion_submit' => [
                    'type' => 'boolean',
                    'description' => "Completion condition: the learner submits. Needs completion mode 'auto'.",
                ],
            ],
        ];
    }

    /**
     * Checks what the schema cannot express on the values sent; checks that need stored values run in to_moduleinfo().
     *
     * @param array $settings Settings sent.
     * @param \stdClass $course Course.
     * @throws tool_exception validation_error.
     */
    public function validate(array $settings, \stdClass $course): void {
        global $CFG;
        require_once($CFG->dirroot . '/mod/assign/locallib.php');

        if (array_key_exists('grade', $settings) && array_key_exists('scale_id', $settings)) {
            throw self::invalid('scale_id', "send either 'grade' (points) or 'scale_id', not both.");
        }
        if (isset($settings['grade'])) {
            $pointmax = (int) ($CFG->gradepointmax ?? 100);
            if ($settings['grade'] > $pointmax) {
                throw self::invalid('grade', "must be at most {$pointmax}, the maximum grade allowed on this site.");
            }
        }
        if (isset($settings['scale_id'])) {
            self::scale_items((int) $settings['scale_id'], $course);
        }
        foreach (self::DATES as $name => $field) {
            if (isset($settings[$name])) {
                dates::parse($settings[$name], $name);
            }
        }
        if (!empty($settings['accepted_types'])) {
            self::file_types($settings['accepted_types']);
        }
        if (isset($settings['max_files'])) {
            $max = (int) get_config('assignsubmission_file', 'maxfiles');
            if ($max > 0 && $settings['max_files'] > $max) {
                throw self::invalid('max_files', "must be at most {$max} on this site.");
            }
        }
        if (isset($settings['max_bytes']) && $settings['max_bytes'] > 0) {
            $choices = get_max_upload_sizes(
                $CFG->maxbytes,
                $course->maxbytes ?? 0,
                get_config('assignsubmission_file', 'maxbytes')
            );
            $limit = max(array_map('intval', array_keys($choices)));
            if ($limit > 0 && $settings['max_bytes'] > $limit) {
                throw self::invalid('max_bytes', "must be at most {$limit} bytes in this course.");
            }
        }
        $plugins = ['online_text' => 'assignsubmission_onlinetext', 'file_submissions' => 'assignsubmission_file',
            'feedback_comments' => 'assignfeedback_comments'];
        foreach ($plugins as $name => $component) {
            if (!empty($settings[$name]) && get_config($component, 'disabled')) {
                throw self::invalid($name, 'is not available: the site administrator disabled it.');
            }
        }
        foreach (self::LOCKABLE as $name => $field) {
            if (
                isset($settings[$name]) && get_config('assign', $field . '_locked')
                    && (int) $settings[$name] !== (int) get_config('assign', $field)
            ) {
                throw self::invalid($name, 'is locked by the site administrator: leave it out.');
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
     * @throws tool_exception validation_error or conflict.
     */
    public function to_moduleinfo(array $settings, \stdClass $moduleinfo, \stdClass $course, ?\cm_info $cm): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/assign/locallib.php');

        if ($cm) {
            $record = $DB->get_record('assign', ['id' => $cm->instance], '*', MUST_EXIST);
            foreach ((array) $record as $field => $value) {
                if (!in_array($field, self::NOT_COPIED, true) && !property_exists($moduleinfo, $field)) {
                    $moduleinfo->$field = $value;
                }
            }
            if (!property_exists($moduleinfo, 'instance')) {
                $moduleinfo->instance = $cm->instance;
            }
            $assign = new \assign($cm->context, $cm, $course);
            self::keep_multiple_marking($moduleinfo, $record, $cm);
            if ($assign->has_submissions_or_grades()) {
                foreach (['team_submission' => 'teamsubmission', 'blind_marking' => 'blindmarking'] as $name => $field) {
                    if (isset($settings[$name]) && (int) $settings[$name] !== (int) $record->$field) {
                        throw new tool_exception('conflict', "settings.{$name}: cannot change, the assignment already has "
                            . 'submissions or grades.');
                    }
                }
            }
        } else {
            $config = get_config('assign');
            foreach (self::ADMIN_DEFAULTS as $field) {
                if (!property_exists($moduleinfo, $field) && isset($config->$field)) {
                    $moduleinfo->$field = $config->$field;
                }
            }
            $defaults = ['alwaysshowdescription' => 1, 'submissiondrafts' => 0, 'requiresubmissionstatement' => 0,
                'sendnotifications' => 0, 'sendlatenotifications' => 0, 'teamsubmission' => 0,
                'requireallteammemberssubmit' => 0, 'blindmarking' => 0, 'markingworkflow' => 0, 'markingallocation' => 0,
                'markinganonymous' => 0, 'allowsubmissionsfromdate' => 0, 'duedate' => 0, 'cutoffdate' => 0,
                'gradingduedate' => 0, 'grade' => 100, 'completionsubmit' => 0];
            foreach ($defaults as $field => $value) {
                if (!property_exists($moduleinfo, $field)) {
                    $moduleinfo->$field = $value;
                }
            }
            $assign = new \assign(null, null, $course);
        }
        self::plugin_fields($assign, $moduleinfo, $cm !== null);

        // The settings sent.
        foreach (self::DATES as $name => $field) {
            if (array_key_exists($name, $settings)) {
                $moduleinfo->$field = dates::parse($settings[$name], $name);
            }
        }
        $flags = ['online_text' => 'assignsubmission_onlinetext_enabled', 'file_submissions' => 'assignsubmission_file_enabled',
            'feedback_comments' => 'assignfeedback_comments_enabled', 'submission_statement' => 'requiresubmissionstatement',
            'team_submission' => 'teamsubmission', 'blind_marking' => 'blindmarking', 'completion_submit' => 'completionsubmit'];
        foreach ($flags as $name => $field) {
            if (array_key_exists($name, $settings)) {
                $moduleinfo->$field = $settings[$name] ? 1 : 0;
            }
        }
        if (array_key_exists('word_limit', $settings)) {
            $moduleinfo->assignsubmission_onlinetext_wordlimit = (int) $settings['word_limit'];
            $moduleinfo->assignsubmission_onlinetext_wordlimit_enabled = $settings['word_limit'] > 0 ? 1 : 0;
        }
        if (array_key_exists('max_files', $settings)) {
            $moduleinfo->assignsubmission_file_maxfiles = (int) $settings['max_files'];
        }
        if (array_key_exists('max_bytes', $settings)) {
            $moduleinfo->assignsubmission_file_maxsizebytes = (int) $settings['max_bytes'];
        }
        if (array_key_exists('accepted_types', $settings)) {
            $moduleinfo->assignsubmission_file_filetypes = implode(',', self::file_types($settings['accepted_types']));
        }
        if (array_key_exists('grade', $settings)) {
            $moduleinfo->grade = (int) $settings['grade'];
        }
        if (array_key_exists('scale_id', $settings)) {
            $moduleinfo->grade = -1 * (int) $settings['scale_id'];
        }
        if (array_key_exists('grade_to_pass', $settings)) {
            $moduleinfo->gradepass = (float) $settings['grade_to_pass'];
        }

        // Completion rule only with automatic completion, as in the form.
        if (!self::automatic_completion($moduleinfo, $cm)) {
            if (!empty($settings['completion_submit'])) {
                throw self::invalid('completion_submit', "needs the completion mode 'auto'.");
            }
            if (property_exists($moduleinfo, 'completion')) {
                $moduleinfo->completionsubmit = 0;
            }
        }

        self::check_effective($moduleinfo, $course, $cm);
    }

    /**
     * Plain-text summary of the settings sent.
     *
     * @param array $settings Settings sent.
     * @return string[]
     */
    public function describe(array $settings): array {
        $lines = [];
        $labels = ['allow_submissions_from' => 'Submissions from', 'due_date' => 'Due date', 'cutoff_date' => 'Cut-off date',
            'grading_due_date' => 'Grading due by'];
        foreach ($labels as $name => $label) {
            if (isset($settings[$name])) {
                $lines[] = $label . ': ' . dates::shown(dates::parse($settings[$name], $name));
            }
        }
        $types = [];
        if (isset($settings['online_text'])) {
            $types[] = 'online text ' . ($settings['online_text'] ? 'on' : 'off')
                . (!empty($settings['word_limit']) ? ' (up to ' . (int) $settings['word_limit'] . ' words)' : '');
        } else if (isset($settings['word_limit'])) {
            $types[] = 'online text word limit ' . ($settings['word_limit'] ? (int) $settings['word_limit'] : 'none');
        }
        if (isset($settings['file_submissions'])) {
            $types[] = 'file submissions ' . ($settings['file_submissions'] ? 'on' : 'off');
        }
        if (isset($settings['max_files'])) {
            $types[] = 'up to ' . (int) $settings['max_files'] . ' files';
        }
        if (isset($settings['max_bytes'])) {
            $types[] = 'file size ' . ($settings['max_bytes'] ? display_size((int) $settings['max_bytes']) : 'course limit');
        }
        if (isset($settings['accepted_types'])) {
            $types[] = 'accepted types: ' . ($settings['accepted_types']
                ? implode(', ', array_map(static fn($t) => self::plain((string) $t, 100), $settings['accepted_types']))
                : 'any');
        }
        if ($types) {
            $lines[] = 'Submission types: ' . implode('; ', $types);
        }
        if (isset($settings['submission_statement'])) {
            $lines[] = 'Submission statement required: ' . ($settings['submission_statement'] ? 'yes' : 'no');
        }
        if (isset($settings['team_submission'])) {
            $lines[] = 'Group submission: ' . ($settings['team_submission'] ? 'yes' : 'no');
        }
        if (isset($settings['grade'])) {
            $lines[] = 'Maximum grade: ' . ($settings['grade'] ? (int) $settings['grade'] . ' points' : 'not graded');
        }
        if (isset($settings['scale_id'])) {
            $lines[] = 'Graded with the scale ' . (int) $settings['scale_id'];
        }
        if (isset($settings['grade_to_pass'])) {
            $lines[] = 'Grade to pass: ' . format_float((float) $settings['grade_to_pass'], -1);
        }
        if (isset($settings['feedback_comments'])) {
            $lines[] = 'Feedback comments: ' . ($settings['feedback_comments'] ? 'yes' : 'no');
        }
        if (isset($settings['blind_marking'])) {
            $lines[] = 'Anonymous submissions: ' . ($settings['blind_marking'] ? 'yes' : 'no');
        }
        if (!empty($settings['completion_submit'])) {
            $lines[] = 'Completion: the learner submits';
        }
        return $lines;
    }

    /**
     * Current values of the settings, with the keys of settings_schema().
     *
     * @param \cm_info $cm Course module.
     * @return array
     */
    public function current(\cm_info $cm): array {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/assign/locallib.php');
        require_once($CFG->libdir . '/gradelib.php');

        $record = $DB->get_record('assign', ['id' => $cm->instance], '*', MUST_EXIST);
        $assign = new \assign($cm->context, $cm, $cm->get_course());
        $onlinetext = $assign->get_submission_plugin_by_type('onlinetext');
        $file = $assign->get_submission_plugin_by_type('file');
        $comments = $assign->get_feedback_plugin_by_type('comments');

        $values = [];
        foreach (self::DATES as $name => $field) {
            $values[$name] = dates::iso((int) $record->$field) ?? '';
        }
        $values['online_text'] = $onlinetext && $onlinetext->is_visible() && $onlinetext->is_enabled();
        $values['word_limit'] = $onlinetext && $onlinetext->get_config('wordlimitenabled')
            ? (int) $onlinetext->get_config('wordlimit') : 0;
        $values['file_submissions'] = $file && $file->is_visible() && $file->is_enabled();
        if ($file) {
            $values['max_files'] = max(1, (int) $file->get_config('maxfilesubmissions'));
            $values['max_bytes'] = (int) $file->get_config('maxsubmissionsizebytes');
            $types = (string) $file->get_config('filetypeslist');
            $values['accepted_types'] = array_values(array_filter(array_map('trim', preg_split('/[\s,;]+/', $types))));
        }
        $values['submission_statement'] = !empty($record->requiresubmissionstatement);
        $values['team_submission'] = !empty($record->teamsubmission);
        $grade = (int) $record->grade;
        if ($grade < 0) {
            $values['scale_id'] = -$grade;
        } else {
            $values['grade'] = $grade;
        }
        $item = \grade_item::fetch(['itemtype' => 'mod', 'itemmodule' => 'assign', 'iteminstance' => $record->id,
            'itemnumber' => 0, 'courseid' => $record->course]);
        $values['grade_to_pass'] = $item ? (float) $item->gradepass : 0.0;
        $values['feedback_comments'] = $comments && $comments->is_visible() && $comments->is_enabled();
        $values['blind_marking'] = !empty($record->blindmarking);
        $values['completion_submit'] = !empty($record->completionsubmit);
        return $values;
    }

    /**
     * Whether learners have used the assignment: a submission that is not just a new empty one, or any grade.
     *
     * @param \cm_info $cm Course module.
     * @return bool
     */
    public function has_user_data(\cm_info $cm): bool {
        global $DB;
        if ($DB->record_exists('assign_grades', ['assignment' => $cm->instance])) {
            return true;
        }
        return $DB->record_exists_select(
            'assign_submission',
            'assignment = :assignment AND status <> :new',
            ['assignment' => $cm->instance, 'new' => 'new']
        );
    }

    /**
     * Fills the "_enabled" field of every visible plugin, and the settings of the core ones, as the activity form does:
     * from the stored configuration on an update, from the admin defaults on a creation.
     *
     * @param \assign $assign Assignment (without instance on a creation).
     * @param \stdClass $moduleinfo Module data.
     * @param bool $update Whether the assignment exists.
     */
    private static function plugin_fields(\assign $assign, \stdClass $moduleinfo, bool $update): void {
        $plugins = array_merge($assign->get_submission_plugins(), $assign->get_feedback_plugins());
        foreach ($plugins as $plugin) {
            if (!$plugin->is_visible()) {
                continue;
            }
            $prefix = $plugin->get_subtype() . '_' . $plugin->get_type();
            $enabled = $prefix . '_enabled';
            if (!property_exists($moduleinfo, $enabled)) {
                if (!$plugin->is_configurable()) {
                    $moduleinfo->$enabled = $plugin->is_enabled() ? 1 : 0;
                } else if ($update && $plugin->get_config('enabled') !== false) {
                    $moduleinfo->$enabled = $plugin->is_enabled() ? 1 : 0;
                } else {
                    $moduleinfo->$enabled = get_config($prefix, 'default') ? 1 : 0;
                }
            }
            $stored = [];
            switch ($prefix) {
                case 'assignsubmission_onlinetext':
                    $stored = $update ? [
                        'wordlimit' => (int) $plugin->get_config('wordlimit'),
                        'wordlimit_enabled' => (int) $plugin->get_config('wordlimitenabled'),
                    ] : ['wordlimit' => 0, 'wordlimit_enabled' => 0];
                    break;
                case 'assignsubmission_file':
                    $stored = $update ? [
                        'maxfiles' => (int) $plugin->get_config('maxfilesubmissions'),
                        'maxsizebytes' => (int) $plugin->get_config('maxsubmissionsizebytes'),
                        'filetypes' => (string) $plugin->get_config('filetypeslist'),
                    ] : [
                        'maxfiles' => (int) get_config('assignsubmission_file', 'maxfiles'),
                        'maxsizebytes' => (int) get_config('assignsubmission_file', 'maxbytes'),
                        'filetypes' => (string) get_config('assignsubmission_file', 'filetypes'),
                    ];
                    break;
                case 'assignfeedback_comments':
                    $inline = $update ? $plugin->get_config('commentinline') : false;
                    $stored = ['commentinline' => (int) ($inline !== false ? $inline
                        : get_config('assignfeedback_comments', 'inline'))];
                    break;
                default:
                    // A plugin outside the core: its settings usually keep the name of its configuration.
                    if ($update) {
                        foreach ((array) $plugin->get_config() as $name => $value) {
                            if ($name !== 'enabled') {
                                $stored[$name] = $value;
                            }
                        }
                    }
            }
            foreach ($stored as $name => $value) {
                $field = $prefix . '_' . $name;
                if (!property_exists($moduleinfo, $field)) {
                    $moduleinfo->$field = $value;
                }
            }
        }
    }

    /**
     * Moodle 5.x: assign::update_instance() resets multiple marking to one marker unless the form sends the marker count
     * with simple direct grading; keeps the stored values when the assignment uses simple direct grading.
     *
     * @param \stdClass $moduleinfo Module data.
     * @param \stdClass $record Stored instance.
     * @param \cm_info $cm Course module.
     */
    private static function keep_multiple_marking(\stdClass $moduleinfo, \stdClass $record, \cm_info $cm): void {
        global $CFG;
        if (!property_exists($record, 'markercount') || property_exists($moduleinfo, 'advancedgradingmethod_submissions')) {
            return;
        }
        require_once($CFG->dirroot . '/grade/grading/lib.php');
        $manager = get_grading_manager($cm->context, 'mod_assign', 'submissions');
        if ((string) $manager->get_active_method() === '') {
            $moduleinfo->advancedgradingmethod_submissions = '';
        }
    }

    /**
     * Checks the values that will be saved, as the activity form does.
     *
     * @param \stdClass $moduleinfo Module data.
     * @param \stdClass $course Course.
     * @param \cm_info|null $cm Existing module, if any.
     * @throws tool_exception validation_error.
     */
    private static function check_effective(\stdClass $moduleinfo, \stdClass $course, ?\cm_info $cm): void {
        $from = (int) $moduleinfo->allowsubmissionsfromdate;
        $due = (int) $moduleinfo->duedate;
        $cutoff = (int) $moduleinfo->cutoffdate;
        $grading = (int) $moduleinfo->gradingduedate;
        if ($from && $due && $due <= $from) {
            throw self::invalid('due_date', "must be later than 'allow_submissions_from'.");
        }
        if ($cutoff && $due && $cutoff < $due) {
            throw self::invalid('cutoff_date', "must not be earlier than 'due_date'.");
        }
        if ($cutoff && $from && $cutoff < $from) {
            throw self::invalid('cutoff_date', "must not be earlier than 'allow_submissions_from'.");
        }
        if ($grading && (($from && $from > $grading) || ($due && $due > $grading))) {
            throw self::invalid('grading_due_date', "must not be earlier than 'allow_submissions_from' or 'due_date'.");
        }
        $maxattempts = (int) ($moduleinfo->maxattempts ?? 1);
        if (
            !empty($moduleinfo->blindmarking) && ($maxattempts > 1 || $maxattempts === -1)
                && ($moduleinfo->attemptreopenmethod ?? 'untilpass') === 'untilpass'
        ) {
            throw self::invalid('blind_marking', 'cannot be used with several attempts reopened until pass; change the '
                . 'attempts of the assignment in Moodle first.');
        }
        $grade = (int) $moduleinfo->grade;
        if ($grade < 0) {
            self::scale_items(-$grade, $course);
        }
        $gradepass = isset($moduleinfo->gradepass) ? (float) $moduleinfo->gradepass : self::stored_gradepass($cm);
        if ($gradepass > 0) {
            $max = $grade < 0 ? count(self::scale_items(-$grade, $course)) : $grade;
            if ($gradepass > $max) {
                throw self::invalid('grade_to_pass', $grade === 0 ? 'needs a grade: the assignment is not graded.'
                    : "must not be above the maximum grade ({$max}).");
            }
        }
    }

    /**
     * Grade to pass stored in the gradebook for an existing assignment.
     *
     * @param \cm_info|null $cm Existing module, if any.
     * @return float 0 when there is none.
     */
    private static function stored_gradepass(?\cm_info $cm): float {
        global $CFG;
        if (!$cm) {
            return 0.0;
        }
        require_once($CFG->libdir . '/gradelib.php');
        $item = \grade_item::fetch(['itemtype' => 'mod', 'itemmodule' => 'assign', 'iteminstance' => $cm->instance,
            'itemnumber' => 0, 'courseid' => $cm->course]);
        return $item ? (float) $item->gradepass : 0.0;
    }

    /**
     * Items of a scale that may be used in the course.
     *
     * @param int $scaleid Scale id.
     * @param \stdClass $course Course.
     * @return string[]
     * @throws tool_exception validation_error.
     */
    private static function scale_items(int $scaleid, \stdClass $course): array {
        global $DB;
        $menu = get_scales_menu((int) $course->id);
        if (!isset($menu[$scaleid])) {
            throw self::invalid('scale_id', 'is not a scale of the site or of this course.');
        }
        $scale = (string) $DB->get_field('scale', 'scale', ['id' => $scaleid], MUST_EXIST);
        return array_values(array_filter(array_map('trim', explode(',', $scale)), static fn($s) => $s !== ''));
    }

    /**
     * Normalised accepted file types.
     *
     * @param array $types Types sent.
     * @return string[]
     * @throws tool_exception validation_error.
     */
    private static function file_types(array $types): array {
        $util = new \core_form\filetypes_util();
        $list = implode(',', array_map('strval', $types));
        $unknown = $util->get_unknown_file_types($list);
        if ($unknown) {
            throw self::invalid('accepted_types', 'unknown file types: '
                . implode(', ', array_map(static fn($t) => self::plain((string) $t, 40), $unknown)) . '.');
        }
        return $util->normalize_file_types($list);
    }

    /**
     * Whether the module will use automatic completion.
     *
     * @param \stdClass $moduleinfo Module data.
     * @param \cm_info|null $cm Existing module, if any.
     * @return bool
     */
    private static function automatic_completion(\stdClass $moduleinfo, ?\cm_info $cm): bool {
        global $CFG;
        require_once($CFG->libdir . '/completionlib.php');
        $mode = property_exists($moduleinfo, 'completion') ? (int) $moduleinfo->completion : ($cm ? (int) $cm->completion : 0);
        return $mode === COMPLETION_TRACKING_AUTOMATIC;
    }

    /**
     * Plain text written by the caller, safe to show.
     *
     * @param string $text Text.
     * @param int $max Maximum length.
     * @return string
     */
    private static function plain(string $text, int $max): string {
        return trim(clean_param(\local_pluginiaconnect\local\guardrail\text_sanitizer::clean_plain($text, $max), PARAM_TEXT));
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
