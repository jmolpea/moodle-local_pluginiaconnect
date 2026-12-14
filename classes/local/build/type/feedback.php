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
 * Feedback (mod_feedback) as a type of the course-building connection (amendment 4, section 3.2).
 *
 * The settings end up in feedback_add_instance() / feedback_update_instance(); the questions ('items') are rows of
 * feedback_item written in after_save() with the presentation strings of each item type, exactly as the item forms of
 * mod/feedback/item/* build them (verified in 4.5 and 5.3):
 * - multichoice: "r>>>>>a|b|c" (radio, one answer) or "c>>>>>a|b|c" (checkboxes), options 'h' (hide "not selected");
 * - textfield: "size|maxlength" (30|255), textarea: "width|height" (30|5), numeric: "from|to" with '-' for no limit;
 * - label: the HTML in presentation, no value; pagebreak: typ pagebreak, empty presentation.
 * Sending 'items' replaces every question of the activity, which is refused once there are responses.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class feedback extends \local_pluginiaconnect\extension\activity_type {
    /** @var int Most items of one feedback (section 3.2). */
    public const MAX_ITEMS = 100;

    /** @var int Most options of a multiple-choice item. */
    private const MAX_OPTIONS = 50;

    /** @var int Longest label of an item; only 'label' items, which are HTML, may use more than 255. */
    private const MAX_LABEL = 20000;

    /** @var string[] Fields of the instance row an update never copies back. */
    private const NOT_COPIED = ['id', 'course', 'timemodified'];

    /** @var string[] Item types of the settings. */
    private const ITEM_TYPES = ['multichoice', 'multichoice_multiple', 'textfield', 'textarea', 'numeric', 'label',
        'pagebreak'];

    /**
     * Module name.
     *
     * @return string
     */
    public static function modname(): string {
        return 'feedback';
    }

    /**
     * Short English title.
     *
     * @return string
     */
    public static function title(): string {
        return 'Feedback';
    }

    /**
     * English guidance for an instructional designer.
     *
     * @return string
     */
    public static function purpose(): string {
        return 'A questionnaire without right answers, optionally anonymous: course evaluations, satisfaction surveys, '
            . 'needs analysis or reflection prompts, with charts of the answers for the teacher. Choose it to collect '
            . 'opinions or data from learners; use a quiz to assess knowledge and a choice for a single quick poll.';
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
                'anonymous' => [
                    'type' => 'boolean',
                    'description' => 'Responses are anonymous: teachers see the answers but not who gave them. Default true.',
                ],
                'multiple_submit' => [
                    'type' => 'boolean',
                    'description' => 'Learners may answer more than once (only for anonymous feedback). Cannot change once '
                        . 'there are responses.',
                ],
                'open' => [
                    'type' => 'string', 'maxLength' => 40,
                    'description' => "Opens at this ISO 8601 date-time with time zone; '' = always open.",
                ],
                'close' => [
                    'type' => 'string', 'maxLength' => 40,
                    'description' => "Closes at this ISO 8601 date-time with time zone, after 'open'; '' = never closes.",
                ],
                'page_after_submit' => [
                    'type' => 'string', 'maxLength' => \local_pluginiaconnect\local\build\limits::MAX_HTML_CHARS,
                    'description' => 'HTML shown to the learner after submitting (cleaned by the site). Images only from '
                        . 'https addresses.',
                ],
                'completion_submit' => [
                    'type' => 'boolean',
                    'description' => "Completion condition: the learner submits the feedback. Needs completion mode 'auto'.",
                ],
                'items' => [
                    'type' => 'array', 'maxItems' => self::MAX_ITEMS,
                    'description' => 'The questions, in order. On an update the list replaces every existing question '
                        . '(refused once there are responses).',
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['type'],
                        'properties' => [
                            'type' => [
                                'type' => 'string', 'enum' => self::ITEM_TYPES,
                                'description' => "multichoice (one answer), multichoice_multiple (several answers), "
                                    . "textfield (short text), textarea (long text), numeric, label (information text, no "
                                    . "answer) or pagebreak (starts a new page).",
                            ],
                            'label' => [
                                'type' => 'string', 'maxLength' => self::MAX_LABEL,
                                'description' => "The question as plain text (up to 255 characters); for a 'label' item, "
                                    . "the HTML to show. Not used by 'pagebreak'.",
                            ],
                            'required' => [
                                'type' => 'boolean',
                                'description' => 'An answer is required. Not for label and pagebreak.',
                            ],
                            'options' => [
                                'type' => 'array', 'minItems' => 2, 'maxItems' => self::MAX_OPTIONS,
                                'items' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255],
                                'description' => "Choices of a multichoice or multichoice_multiple item (2 to 50), without '|'.",
                            ],
                            'min' => [
                                'type' => 'number', 'minimum' => -1000000000, 'maximum' => 1000000000,
                                'description' => 'Lowest accepted value of a numeric item.',
                            ],
                            'max' => [
                                'type' => 'number', 'minimum' => -1000000000, 'maximum' => 1000000000,
                                'description' => 'Highest accepted value of a numeric item.',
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
        $open = isset($settings['open']) ? dates::parse($settings['open'], 'open') : 0;
        $close = isset($settings['close']) ? dates::parse($settings['close'], 'close') : 0;
        if ($open && $close && $close < $open) {
            throw self::invalid('close', "must not be earlier than 'open'.");
        }
        if (isset($settings['page_after_submit'])) {
            html::clean($settings['page_after_submit'], 'page_after_submit');
        }
        $previous = null;
        $items = array_values((array) ($settings['items'] ?? []));
        foreach ($items as $index => $item) {
            $path = "items[{$index}]";
            $type = $item['type'];
            $label = (string) ($item['label'] ?? '');
            if ($type === 'pagebreak') {
                if (
                    isset($item['label']) || isset($item['options']) || isset($item['min']) || isset($item['max'])
                        || !empty($item['required'])
                ) {
                    throw self::invalid($path, 'a pagebreak takes no other field.');
                }
                if ($previous === null || $previous === 'pagebreak' || $index === count($items) - 1) {
                    throw self::invalid($path, 'a pagebreak must be between two other items.');
                }
            } else if ($type === 'label') {
                if (trim(content_to_text(html::clean($label, "{$path}.label"), FORMAT_HTML)) === '') {
                    throw self::invalid("{$path}.label", 'must contain some text.');
                }
                if (!empty($item['required']) || isset($item['options']) || isset($item['min']) || isset($item['max'])) {
                    throw self::invalid($path, "a label takes only 'label'.");
                }
            } else {
                if (\core_text::strlen($label) > 255 || self::plain($label, 255) === '') {
                    throw self::invalid("{$path}.label", 'must be a question of 1 to 255 characters of plain text.');
                }
                $choice = in_array($type, ['multichoice', 'multichoice_multiple'], true);
                if ($choice !== isset($item['options'])) {
                    throw self::invalid("{$path}.options", $choice ? 'is required for a multiple-choice item.'
                        : 'is only for multiple-choice items.');
                }
                if ($type !== 'numeric' && (isset($item['min']) || isset($item['max']))) {
                    throw self::invalid($path, "'min' and 'max' are only for numeric items.");
                }
                if (isset($item['min'], $item['max']) && $item['min'] > $item['max']) {
                    throw self::invalid("{$path}.max", "must not be lower than 'min'.");
                }
                foreach (array_values((array) ($item['options'] ?? [])) as $o => $option) {
                    $text = self::plain((string) $option, 255);
                    if (
                        $text === '' || strpbrk($text, '|') !== false || str_contains($text, '>>>>>')
                            || str_contains($text, '<<<<<')
                    ) {
                        throw self::invalid("{$path}.options[{$o}]", "must be some text without '|'.");
                    }
                }
            }
            $previous = $type;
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
        require_once($CFG->dirroot . '/mod/feedback/lib.php');

        if ($cm) {
            $record = $DB->get_record('feedback', ['id' => $cm->instance], '*', MUST_EXIST);
            foreach ((array) $record as $field => $value) {
                if (!in_array($field, self::NOT_COPIED, true) && !property_exists($moduleinfo, $field)) {
                    $moduleinfo->$field = $value;
                }
            }
            if (!property_exists($moduleinfo, 'instance')) {
                $moduleinfo->instance = $cm->instance;
            }
            if ($this->has_user_data($cm)) {
                if (array_key_exists('items', $settings)) {
                    throw new tool_exception('conflict', 'settings.items: the feedback already has responses, so its '
                        . 'questions cannot be replaced.');
                }
                if (isset($settings['multiple_submit']) && (int) $settings['multiple_submit'] !== (int) $record->multiple_submit) {
                    throw new tool_exception('conflict', 'settings.multiple_submit: cannot change, the feedback already has '
                        . 'responses.');
                }
            }
            if (array_key_exists('items', $settings)) {
                require_capability('mod/feedback:edititems', $cm->context);
            }
        } else {
            // The defaults of the activity form.
            $defaults = ['anonymous' => 1, 'multiple_submit' => 0, 'email_notification' => 0, 'autonumbering' => 0,
                'publish_stats' => 0, 'site_after_submit' => '', 'page_after_submit' => '',
                'page_after_submitformat' => FORMAT_HTML, 'timeopen' => 0, 'timeclose' => 0, 'completionsubmit' => 0];
            foreach ($defaults as $field => $value) {
                if (!property_exists($moduleinfo, $field)) {
                    $moduleinfo->$field = $value;
                }
            }
        }

        if (array_key_exists('anonymous', $settings)) {
            $moduleinfo->anonymous = $settings['anonymous'] ? 1 : 2;
        }
        if (array_key_exists('multiple_submit', $settings)) {
            $moduleinfo->multiple_submit = $settings['multiple_submit'] ? 1 : 0;
        }
        if (array_key_exists('open', $settings)) {
            $moduleinfo->timeopen = dates::parse($settings['open'], 'open');
        }
        if (array_key_exists('close', $settings)) {
            $moduleinfo->timeclose = dates::parse($settings['close'], 'close');
        }
        if (array_key_exists('page_after_submit', $settings)) {
            $moduleinfo->page_after_submit = html::clean($settings['page_after_submit'], 'page_after_submit');
            $moduleinfo->page_after_submitformat = FORMAT_HTML;
        }
        // The instance functions read the editor; with itemid 0 they keep the text set above as it is.
        $moduleinfo->page_after_submit_editor = ['text' => (string) $moduleinfo->page_after_submit,
            'format' => (int) $moduleinfo->page_after_submitformat, 'itemid' => 0];
        if (array_key_exists('completion_submit', $settings)) {
            $moduleinfo->completionsubmit = $settings['completion_submit'] ? 1 : 0;
        }
        if (!self::automatic_completion($moduleinfo, $cm)) {
            if (!empty($settings['completion_submit'])) {
                throw self::invalid('completion_submit', "needs the completion mode 'auto'.");
            }
            if (property_exists($moduleinfo, 'completion')) {
                $moduleinfo->completionsubmit = 0;
            }
        }
        if ($moduleinfo->timeopen && $moduleinfo->timeclose && $moduleinfo->timeclose < $moduleinfo->timeopen) {
            throw self::invalid('close', "must not be earlier than 'open'.");
        }
    }

    /**
     * Writes the questions: replaces every item of the feedback with the ones sent.
     *
     * @param array $settings Settings sent.
     * @param \cm_info $cm The module.
     * @param bool $created Whether it was just created.
     */
    public function after_save(array $settings, \cm_info $cm, bool $created): void {
        global $CFG, $DB;
        if (!array_key_exists('items', $settings)) {
            return;
        }
        require_once($CFG->dirroot . '/mod/feedback/lib.php');
        require_capability('mod/feedback:edititems', $cm->context);
        if (!$created) {
            if ($this->has_user_data($cm)) {
                throw new tool_exception('conflict', 'settings.items: the feedback already has responses, so its questions '
                    . 'cannot be replaced.');
            }
            foreach ($DB->get_records('feedback_item', ['feedback' => $cm->instance], 'position', 'id') as $old) {
                feedback_delete_item($old->id, false);
            }
        }
        $position = 0;
        foreach (array_values($settings['items']) as $index => $item) {
            $position++;
            $DB->insert_record('feedback_item', self::item_record($item, (int) $cm->instance, $position, $index));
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
        if (isset($settings['anonymous'])) {
            $lines[] = 'Anonymous responses: ' . ($settings['anonymous'] ? 'yes' : 'no (teachers see who answered)');
        }
        if (isset($settings['multiple_submit'])) {
            $lines[] = 'Multiple submissions: ' . ($settings['multiple_submit'] ? 'yes' : 'no');
        }
        foreach (['open' => 'Opens', 'close' => 'Closes'] as $name => $label) {
            if (isset($settings[$name])) {
                $lines[] = $label . ': ' . dates::shown(dates::parse($settings[$name], $name));
            }
        }
        if (isset($settings['page_after_submit'])) {
            $lines[] = 'Page after submitting: ' . self::excerpt(content_to_text(
                html::clean($settings['page_after_submit'], 'page_after_submit'),
                FORMAT_HTML
            ), 200);
        }
        if (!empty($settings['completion_submit'])) {
            $lines[] = 'Completion: the learner submits the feedback';
        }
        if (isset($settings['items'])) {
            $counts = [];
            foreach ($settings['items'] as $item) {
                $counts[$item['type']] = ($counts[$item['type']] ?? 0) + 1;
            }
            $parts = [];
            foreach ($counts as $type => $count) {
                $parts[] = $count . ' ' . str_replace('_', ' ', $type);
            }
            $lines[] = 'Questions: ' . count($settings['items']) . ($parts ? ' (' . implode(', ', $parts) . ')' : '')
                . ' — they replace the current ones';
            foreach (array_values($settings['items']) as $index => $item) {
                if ($item['type'] !== 'pagebreak' && $item['type'] !== 'label') {
                    $lines[] = '  ' . ($index + 1) . '. ' . self::excerpt(self::plain((string) ($item['label'] ?? ''), 255), 120);
                }
            }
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
        global $DB;
        $record = $DB->get_record('feedback', ['id' => $cm->instance], '*', MUST_EXIST);
        $items = [];
        foreach ($DB->get_records('feedback_item', ['feedback' => $record->id], 'position, id') as $row) {
            $item = self::item_from_record($row);
            if ($item !== null) {
                $items[] = $item;
            }
        }
        return [
            'anonymous' => (int) $record->anonymous === 1,
            'multiple_submit' => !empty($record->multiple_submit),
            'open' => dates::iso((int) $record->timeopen) ?? '',
            'close' => dates::iso((int) $record->timeclose) ?? '',
            'page_after_submit' => (string) $record->page_after_submit,
            'completion_submit' => !empty($record->completionsubmit),
            'items' => $items,
        ];
    }

    /**
     * Whether anybody answered the feedback, even without finishing.
     *
     * @param \cm_info $cm Course module.
     * @return bool
     */
    public function has_user_data(\cm_info $cm): bool {
        global $DB;
        return $DB->record_exists('feedback_completed', ['feedback' => $cm->instance])
            || $DB->record_exists('feedback_completedtmp', ['feedback' => $cm->instance]);
    }

    /**
     * Row of feedback_item for an item of the settings, with the presentation the item form would build.
     *
     * @param array $item Item sent.
     * @param int $feedbackid Feedback id.
     * @param int $position Position, from 1.
     * @param int $index Index in the list, for messages.
     * @return \stdClass
     */
    private static function item_record(array $item, int $feedbackid, int $position, int $index): \stdClass {
        $record = (object) [
            'feedback' => $feedbackid, 'template' => 0, 'name' => '', 'label' => '', 'presentation' => '',
            'typ' => $item['type'], 'hasvalue' => 1, 'position' => $position, 'required' => empty($item['required']) ? 0 : 1,
            'dependitem' => 0, 'dependvalue' => '', 'options' => '',
        ];
        $name = self::plain((string) ($item['label'] ?? ''), 255);
        switch ($item['type']) {
            case 'multichoice':
            case 'multichoice_multiple':
                $options = array_map(static fn($o) => self::plain((string) $o, 255), array_values($item['options']));
                $record->typ = 'multichoice';
                $record->name = $name;
                $record->presentation = ($item['type'] === 'multichoice' ? 'r' : 'c') . '>>>>>' . implode('|', $options);
                $record->options = 'h';
                break;
            case 'textfield':
                $record->name = $name;
                $record->presentation = '30|255';
                break;
            case 'textarea':
                $record->name = $name;
                $record->presentation = '30|5';
                break;
            case 'numeric':
                $record->name = $name;
                $from = isset($item['min']) ? self::number($item['min']) : '-';
                $to = isset($item['max']) ? self::number($item['max']) : '-';
                $record->presentation = $from . '|' . $to;
                break;
            case 'label':
                $record->name = 'label';
                $record->presentation = html::clean((string) $item['label'], "items[{$index}].label");
                $record->hasvalue = 0;
                $record->required = 0;
                break;
            case 'pagebreak':
                $record->hasvalue = 0;
                $record->required = 0;
                break;
        }
        return $record;
    }

    /**
     * Item of the settings for a stored row, or null for item types this connector does not write.
     *
     * @param \stdClass $row Row of feedback_item.
     * @return array|null
     */
    private static function item_from_record(\stdClass $row): ?array {
        $presentation = (string) $row->presentation;
        switch ($row->typ) {
            case 'multichoice':
                $parts = explode('>>>>>', $presentation, 2);
                $values = explode('<<<<<', $parts[1] ?? '', 2)[0];
                return [
                    'type' => $parts[0] === 'c' ? 'multichoice_multiple' : 'multichoice',
                    'label' => (string) $row->name,
                    'required' => !empty($row->required),
                    'options' => array_values(array_filter(explode('|', $values), static fn($o) => $o !== '')),
                ];
            case 'textfield':
            case 'textarea':
                return ['type' => $row->typ, 'label' => (string) $row->name, 'required' => !empty($row->required)];
            case 'numeric':
                $item = ['type' => 'numeric', 'label' => (string) $row->name, 'required' => !empty($row->required)];
                [$from, $to] = array_pad(explode('|', $presentation, 2), 2, '-');
                if (is_numeric($from)) {
                    $item['min'] = (float) $from;
                }
                if (is_numeric($to)) {
                    $item['max'] = (float) $to;
                }
                return $item;
            case 'label':
                return ['type' => 'label', 'label' => $presentation];
            case 'pagebreak':
                return ['type' => 'pagebreak'];
            default:
                return null;
        }
    }

    /**
     * A number as the numeric item stores it (dot as decimal separator, no exponent).
     *
     * @param int|float $value Value.
     * @return string
     */
    private static function number($value): string {
        if (is_int($value) || floor((float) $value) == $value) {
            return (string) (int) $value;
        }
        return rtrim(rtrim(sprintf('%.6F', (float) $value), '0'), '.');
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
     * Plain text written by the caller, safe to store and to show.
     *
     * @param string $text Text.
     * @param int $max Maximum length.
     * @return string
     */
    private static function plain(string $text, int $max): string {
        $text = (string) preg_replace('/\s+/u', ' ', $text);
        return trim(clean_param(\local_pluginiaconnect\local\guardrail\text_sanitizer::clean_plain($text, $max), PARAM_TEXT));
    }

    /**
     * First characters of a text on one line.
     *
     * @param string $text Text.
     * @param int $max Maximum length.
     * @return string
     */
    private static function excerpt(string $text, int $max): string {
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));
        return \core_text::strlen($text) > $max ? rtrim(\core_text::substr($text, 0, $max - 1)) . '…' : $text;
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
