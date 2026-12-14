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

use local_pluginiaconnect\local\build\html;
use local_pluginiaconnect\local\tool\tool_exception;

/**
 * Lesson (mod_lesson) as a type of the course-building connection (amendment 4, section 3.2).
 *
 * The settings end up in lesson_add_instance() / lesson_update_instance(). On an update the fields the caller does not
 * send come from the stored lesson, including the prerequisite conditions that lesson_process_pre_save() rebuilds from
 * separate fields, and the media file is left as it is (IGNORE_FILE_MERGE). The pages are content pages only
 * (LESSON_PAGE_BRANCHTABLE, qtype 20), created in after_save() with lesson_page::create() as the page editor does; each
 * button is an answer of the page whose jumpto is LESSON_NEXTPAGE, LESSON_PREVIOUSPAGE, LESSON_EOL or the id of another
 * page. Jumps to pages of the plan are written once every page exists. Sending 'pages' replaces every page, which is
 * refused once learners have used the lesson. Verified against Moodle 4.5 and 5.3.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class lesson extends \local_pluginiaconnect\extension\activity_type {
    /** @var int Most pages (section 3.2). */
    public const MAX_PAGES = 100;

    /** @var int Most buttons of a page. */
    private const MAX_BUTTONS = 10;

    /** @var int qtype of a content page (LESSON_PAGE_BRANCHTABLE, defined in pagetypes/branchtable.php). */
    private const CONTENT_PAGE = 20;

    /** @var string Pattern of a page reference. */
    private const REF = '^[a-z0-9_-]{1,40}$';

    /** @var string[] Fields of the instance row an update never copies back. */
    private const NOT_COPIED = ['id', 'course', 'timemodified', 'password', 'conditions', 'mediafile'];

    /**
     * Module name.
     *
     * @return string
     */
    public static function modname(): string {
        return 'lesson';
    }

    /**
     * Short English title.
     *
     * @return string
     */
    public static function title(): string {
        return 'Lesson';
    }

    /**
     * English guidance for an instructional designer.
     *
     * @return string
     */
    public static function purpose(): string {
        return 'A sequence of content pages that the learner moves through with buttons, which can branch to different '
            . 'pages (scenarios, guided explanations, choose-your-path cases). Choose it for structured, step-by-step '
            . 'content with navigation choices; use a page or a book for linear reading and a quiz for assessment. '
            . 'Question pages are added later in Moodle.';
    }

    /**
     * JSON schema of the fields under 'settings'.
     *
     * @return array
     */
    public static function settings_schema(): array {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'time_limit_minutes' => [
                    'type' => 'integer', 'minimum' => 0, 'maximum' => 10080,
                    'description' => 'Time limit in minutes; 0 = no limit.',
                ],
                'max_attempts' => [
                    'type' => 'integer', 'minimum' => 1, 'maximum' => 10,
                    'description' => 'Maximum attempts at each question page of the lesson (question pages are added in '
                        . 'Moodle).',
                ],
                'retake' => [
                    'type' => 'boolean',
                    'description' => 'Learners may take the lesson more than once.',
                ],
                'grade' => [
                    'type' => 'integer', 'minimum' => 0, 'maximum' => 1000,
                    'description' => 'Maximum grade in points (up to the site limit, usually 100); 0 = not graded.',
                ],
                'completion_end_reached' => [
                    'type' => 'boolean',
                    'description' => "Completion condition: the learner reaches the end of the lesson. Needs completion "
                        . "mode 'auto'.",
                ],
                'pages' => [
                    'type' => 'array', 'maxItems' => self::MAX_PAGES,
                    'description' => 'Content pages, in order. On an update the list replaces every page of the lesson '
                        . '(refused once learners have used it).',
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['title', 'content'],
                        'properties' => [
                            'ref' => [
                                'type' => 'string', 'pattern' => self::REF, 'maxLength' => 40,
                                'description' => 'Local reference of the page, so that buttons can jump to it.',
                            ],
                            'title' => [
                                'type' => 'string', 'minLength' => 1, 'maxLength' => 255,
                                'description' => 'Page title, plain text.',
                            ],
                            'content' => [
                                'type' => 'string', 'minLength' => 1,
                                'maxLength' => \local_pluginiaconnect\local\build\limits::MAX_HTML_CHARS,
                                'description' => 'Page content as HTML (cleaned by the site). Images only from https '
                                    . 'addresses.',
                            ],
                            'buttons' => [
                                'type' => 'array', 'minItems' => 1, 'maxItems' => self::MAX_BUTTONS,
                                'description' => "Buttons at the bottom of the page. Default: one 'Continue' button to the "
                                    . 'next page.',
                                'items' => [
                                    'type' => 'object',
                                    'additionalProperties' => false,
                                    'required' => ['label', 'jump'],
                                    'properties' => [
                                        'label' => [
                                            'type' => 'string', 'minLength' => 1, 'maxLength' => 255,
                                            'description' => 'Text of the button, plain text.',
                                        ],
                                        'jump' => [
                                            'type' => 'string', 'pattern' => self::REF, 'maxLength' => 40,
                                            'description' => "Where it goes: 'next', 'previous', 'end' (end of the lesson) "
                                                . "or the 'ref' of another page of the list.",
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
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
        global $CFG;
        if (isset($settings['grade'])) {
            $pointmax = (int) ($CFG->gradepointmax ?? 100);
            if ($settings['grade'] > $pointmax) {
                throw self::invalid('grade', "must be at most {$pointmax}, the maximum grade allowed on this site.");
            }
        }
        $pages = array_values((array) ($settings['pages'] ?? []));
        $refs = [];
        foreach ($pages as $index => $page) {
            if (isset($page['ref'])) {
                if (in_array($page['ref'], ['next', 'previous', 'end'], true)) {
                    throw self::invalid("pages[{$index}].ref", "cannot be 'next', 'previous' or 'end'.");
                }
                if (isset($refs[$page['ref']])) {
                    throw self::invalid("pages[{$index}].ref", "repeats the ref of pages[{$refs[$page['ref']]}].");
                }
                $refs[$page['ref']] = $index;
            }
        }
        foreach ($pages as $index => $page) {
            $path = "pages[{$index}]";
            if (self::plain((string) $page['title']) === '') {
                throw self::invalid("{$path}.title", 'must contain some text.');
            }
            $content = html::clean((string) $page['content'], "{$path}.content");
            if ($content === '') {
                throw self::invalid("{$path}.content", 'must contain some content.');
            }
            foreach (array_values((array) ($page['buttons'] ?? [])) as $b => $button) {
                if (self::plain((string) $button['label']) === '') {
                    throw self::invalid("{$path}.buttons[{$b}].label", 'must contain some text.');
                }
                $jump = (string) $button['jump'];
                if (!in_array($jump, ['next', 'previous', 'end'], true) && !isset($refs[$jump])) {
                    throw self::invalid("{$path}.buttons[{$b}].jump", "must be 'next', 'previous', 'end' or the ref of a "
                        . 'page of the list.');
                }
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
        require_once($CFG->dirroot . '/mod/lesson/lib.php');
        require_once($CFG->libdir . '/filelib.php');

        if ($cm) {
            $record = $DB->get_record('lesson', ['id' => $cm->instance], '*', MUST_EXIST);
            foreach ((array) $record as $field => $value) {
                if (!in_array($field, self::NOT_COPIED, true) && !property_exists($moduleinfo, $field)) {
                    $moduleinfo->$field = $value;
                }
            }
            if (!property_exists($moduleinfo, 'instance')) {
                $moduleinfo->instance = $cm->instance;
            }
            // The function lesson_process_pre_save() rebuilds 'conditions' from these three fields of the form.
            $conditions = $record->conditions ? unserialize_object((string) $record->conditions) : new \stdClass();
            foreach (['timespent', 'completed', 'gradebetterthan'] as $field) {
                if (!property_exists($moduleinfo, $field)) {
                    $moduleinfo->$field = (int) ($conditions->$field ?? 0);
                }
            }
            if (array_key_exists('pages', $settings)) {
                require_capability('mod/lesson:edit', $cm->context);
                if ($this->has_user_data($cm)) {
                    throw new tool_exception('conflict', 'settings.pages: learners have already used the lesson, so its pages '
                        . 'cannot be replaced.');
                }
            }
        } else {
            $config = get_config('mod_lesson');
            $defaults = [
                'practice' => (int) ($config->practice ?? 0), 'modattempts' => (int) ($config->modattempts ?? 0),
                'usepassword' => 0, 'dependency' => 0, 'timespent' => 0, 'completed' => 0, 'gradebetterthan' => 0,
                'grade' => 100, 'custom' => (int) ($config->customscoring ?? 1), 'ongoing' => (int) ($config->ongoing ?? 0),
                'usemaxgrade' => (int) ($config->handlingofretakes ?? 0), 'maxanswers' => (int) ($config->maxanswers ?? 5),
                'maxattempts' => (int) ($config->maximumnumberofattempts ?? 1),
                'review' => (int) ($config->displayreview ?? 0), 'nextpagedefault' => (int) ($config->defaultnextpage ?? 0),
                'feedback' => (int) ($config->defaultfeedback ?? 0),
                'minquestions' => (int) ($config->minimumnumberofquestions ?? 0),
                'maxpages' => (int) ($config->numberofpagestoshow ?? 1), 'timelimit' => (int) ($config->timelimit ?? 0),
                'retake' => (int) ($config->retakesallowed ?? 0), 'activitylink' => 0,
                'mediaheight' => (int) ($config->mediaheight ?? 480), 'mediawidth' => (int) ($config->mediawidth ?? 640),
                'mediaclose' => (int) ($config->mediaclose ?? 0), 'slideshow' => (int) ($config->slideshow ?? 0),
                'width' => (int) ($config->slideshowwidth ?? 640), 'height' => (int) ($config->slideshowheight ?? 480),
                'bgcolor' => (string) ($config->slideshowbgcolor ?? '#FFFFFF'),
                'displayleft' => (int) ($config->displayleftmenu ?? 0), 'displayleftif' => (int) ($config->displayleftif ?? 0),
                'progressbar' => (int) ($config->progressbar ?? 0), 'available' => 0, 'deadline' => 0,
                'allowofflineattempts' => 0, 'completionendreached' => 0, 'completiontimespent' => 0,
            ];
            foreach ($defaults as $field => $value) {
                if (!property_exists($moduleinfo, $field)) {
                    $moduleinfo->$field = $value;
                }
            }
        }
        // Leave the media file as it is: no files through the connector (E4-10).
        $moduleinfo->mediafile = IGNORE_FILE_MERGE;

        if (array_key_exists('time_limit_minutes', $settings)) {
            $moduleinfo->timelimit = 60 * (int) $settings['time_limit_minutes'];
        }
        if (array_key_exists('max_attempts', $settings)) {
            $moduleinfo->maxattempts = (int) $settings['max_attempts'];
        }
        if (array_key_exists('retake', $settings)) {
            $moduleinfo->retake = $settings['retake'] ? 1 : 0;
        }
        if (array_key_exists('grade', $settings)) {
            $moduleinfo->grade = (int) $settings['grade'];
        }
        if (array_key_exists('completion_end_reached', $settings)) {
            $moduleinfo->completionendreached = $settings['completion_end_reached'] ? 1 : 0;
        }
        if (!self::automatic_completion($moduleinfo, $cm)) {
            if (!empty($settings['completion_end_reached'])) {
                throw self::invalid('completion_end_reached', "needs the completion mode 'auto'.");
            }
            if (property_exists($moduleinfo, 'completion')) {
                $moduleinfo->completionendreached = 0;
            }
        }
        // Every button is an answer of its page: the lesson must allow that many.
        $buttons = 1;
        foreach ((array) ($settings['pages'] ?? []) as $page) {
            $buttons = max($buttons, count((array) ($page['buttons'] ?? [])));
        }
        $moduleinfo->maxanswers = max((int) ($moduleinfo->maxanswers ?? 0), $buttons);
    }

    /**
     * Writes the content pages: replaces every page of the lesson with the ones sent.
     *
     * @param array $settings Settings sent.
     * @param \cm_info $cm The module.
     * @param bool $created Whether it was just created.
     */
    public function after_save(array $settings, \cm_info $cm, bool $created): void {
        global $CFG, $DB;
        if (!array_key_exists('pages', $settings)) {
            return;
        }
        require_once($CFG->dirroot . '/mod/lesson/locallib.php');
        require_capability('mod/lesson:edit', $cm->context);

        $course = $cm->get_course();
        $record = $DB->get_record('lesson', ['id' => $cm->instance], '*', MUST_EXIST);
        $lesson = new \lesson($record, $cm->get_course_module_record(), $course);
        if (!$created) {
            if ($this->has_user_data($cm)) {
                throw new tool_exception('conflict', 'settings.pages: learners have already used the lesson, so its pages '
                    . 'cannot be replaced.');
            }
            foreach ($lesson->load_all_pages() as $page) {
                $page->delete();
            }
            $lesson = new \lesson($record, $cm->get_course_module_record(), $course);
        }

        $maxbytes = (int) ($course->maxbytes ?? 0) ?: (int) $CFG->maxbytes;
        $relative = ['next' => LESSON_NEXTPAGE, 'previous' => LESSON_PREVIOUSPAGE, 'end' => LESSON_EOL];
        $continue = get_string('continue');
        $previousid = 0;
        $pageids = [];
        $pending = [];
        foreach (array_values($settings['pages']) as $index => $page) {
            $buttons = array_values((array) ($page['buttons'] ?? [['label' => $continue, 'jump' => 'next']]));
            $properties = (object) [
                'title' => self::plain((string) $page['title']),
                'contents_editor' => html::editor((string) $page['content'], "pages[{$index}].content"),
                'qtype' => self::CONTENT_PAGE,
                'pageid' => $previousid,
                'layout' => 1,
                'display' => 1,
                'answer_editor' => [],
                'response_editor' => [],
                'jumpto' => [],
                'score' => [],
            ];
            foreach ($buttons as $b => $button) {
                $properties->answer_editor[$b] = self::plain((string) $button['label']);
                $properties->jumpto[$b] = $relative[$button['jump']] ?? LESSON_NEXTPAGE;
            }
            $newpage = \lesson_page::create($properties, $lesson, $cm->context, $maxbytes);
            $previousid = (int) $newpage->id;
            if (isset($page['ref'])) {
                $pageids[$page['ref']] = $previousid;
            }
            $answers = array_values($DB->get_records('lesson_answers', ['pageid' => $previousid], 'id ASC', 'id'));
            foreach ($buttons as $b => $button) {
                if (!isset($relative[$button['jump']]) && isset($answers[$b])) {
                    $pending[(int) $answers[$b]->id] = $button['jump'];
                }
            }
        }
        foreach ($pending as $answerid => $ref) {
            $DB->set_field('lesson_answers', 'jumpto', $pageids[$ref], ['id' => $answerid]);
        }
    }

    /**
     * Plain-text summary of the settings sent.
     *
     * @param array $settings Settings sent.
     * @return string[]
     */
    public function describe(array $settings): array {
        $lines = [];
        if (isset($settings['time_limit_minutes'])) {
            $lines[] = 'Time limit: ' . ($settings['time_limit_minutes'] ? (int) $settings['time_limit_minutes'] . ' minutes'
                : 'none');
        }
        if (isset($settings['max_attempts'])) {
            $lines[] = 'Attempts per question: ' . (int) $settings['max_attempts'];
        }
        if (isset($settings['retake'])) {
            $lines[] = 'Retakes allowed: ' . ($settings['retake'] ? 'yes' : 'no');
        }
        if (isset($settings['grade'])) {
            $lines[] = 'Maximum grade: ' . ($settings['grade'] ? (int) $settings['grade'] . ' points' : 'not graded');
        }
        if (!empty($settings['completion_end_reached'])) {
            $lines[] = 'Completion: the learner reaches the end of the lesson';
        }
        if (isset($settings['pages'])) {
            $lines[] = 'Content pages: ' . count($settings['pages']) . ' — they replace the current pages';
            $titles = [];
            foreach (array_values($settings['pages']) as $index => $page) {
                $label = ($index + 1) . '. ' . self::plain((string) $page['title']);
                $jumps = [];
                foreach ((array) ($page['buttons'] ?? []) as $button) {
                    $jumps[] = self::plain((string) $button['label']) . ' → ' . $button['jump'];
                }
                $titles[] = '  ' . $label . ($jumps ? ' [' . implode('; ', $jumps) . ']' : '');
            }
            $lines = array_merge($lines, $titles);
        }
        return $lines;
    }

    /**
     * Current values of the settings, with the keys of settings_schema(). 'pages' is left out when the lesson has
     * pages or jumps this type cannot describe (question pages, clusters, jumps to unseen pages...).
     *
     * @param \cm_info $cm Course module.
     * @return array
     */
    public function current(\cm_info $cm): array {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/lesson/locallib.php');
        $record = $DB->get_record('lesson', ['id' => $cm->instance], '*', MUST_EXIST);
        $values = [
            'time_limit_minutes' => intdiv((int) $record->timelimit, 60),
            'max_attempts' => (int) $record->maxattempts,
            'retake' => !empty($record->retake),
            'grade' => max(0, (int) $record->grade),
            'completion_end_reached' => !empty($record->completionendreached),
        ];
        $lesson = new \lesson($record, $cm->get_course_module_record(), $cm->get_course());
        $relative = [LESSON_NEXTPAGE => 'next', LESSON_PREVIOUSPAGE => 'previous', LESSON_EOL => 'end'];
        $pages = [];
        $loaded = $lesson->load_all_pages();
        foreach ($loaded as $page) {
            if ((int) $page->qtype !== self::CONTENT_PAGE) {
                return $values;
            }
        }
        foreach ($loaded as $page) {
            $buttons = [];
            foreach ($page->get_answers() as $answer) {
                $jump = (int) $answer->jumpto;
                if (isset($relative[$jump])) {
                    $target = $relative[$jump];
                } else if ($jump > 0 && isset($loaded[$jump])) {
                    $target = 'page-' . $jump;
                } else if ($jump === 0) {
                    $target = 'page-' . (int) $page->id;
                } else {
                    return $values;
                }
                $buttons[] = ['label' => (string) $answer->answer, 'jump' => $target];
            }
            // The stored values: the magic getter of the contents formats them for the page being displayed.
            $properties = $page->properties();
            $item = ['ref' => 'page-' . (int) $properties->id, 'title' => (string) $properties->title,
                'content' => (string) $properties->contents];
            if ($buttons) {
                $item['buttons'] = array_slice($buttons, 0, self::MAX_BUTTONS);
            }
            $pages[] = $item;
        }
        $values['pages'] = array_slice($pages, 0, self::MAX_PAGES);
        return $values;
    }

    /**
     * Whether learners have used the lesson: attempts, pages seen, grades or timers.
     *
     * @param \cm_info $cm Course module.
     * @return bool
     */
    public function has_user_data(\cm_info $cm): bool {
        global $DB;
        foreach (['lesson_attempts', 'lesson_branch', 'lesson_grades', 'lesson_timer'] as $table) {
            if ($DB->record_exists($table, ['lessonid' => $cm->instance])) {
                return true;
            }
        }
        return false;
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
     * Plain text on one line written by the caller, safe to store and to show.
     *
     * @param string $text Text.
     * @return string
     */
    private static function plain(string $text): string {
        $text = (string) preg_replace('/\s+/u', ' ', $text);
        return trim(clean_param(\local_pluginiaconnect\local\guardrail\text_sanitizer::clean_plain($text, 255), PARAM_TEXT));
    }

    /**
     * Validation error with the path of the setting.
     *
     * @param string $name Setting name or path below 'settings'.
     * @param string $message English message.
     * @return tool_exception
     */
    private static function invalid(string $name, string $message): tool_exception {
        return new tool_exception('validation_error', "{$name}: {$message}");
    }
}
