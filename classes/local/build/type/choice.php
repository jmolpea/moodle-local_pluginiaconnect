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
use local_pluginiaconnect\local\guardrail\text_sanitizer;
use local_pluginiaconnect\local\tool\tool_exception;

/**
 * Choice (mod_choice) as a type of the course-building connection (amendment 4, section 3.2).
 *
 * The values end up in choice_add_instance() / choice_update_instance() as the activity form sends them: the options in
 * option[] with their limits in limit[] and, on an update, the ids of the existing options in optionid[]. The options of
 * a choice that already has answers are never replaced (that would delete answers); on an update without options, the
 * stored ones are sent back unchanged. Verified against Moodle 4.5 and 5.3 (same functions in both).
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class choice extends \local_pluginiaconnect\extension\activity_type {
    /** @var int Fewest options. */
    public const MIN_OPTIONS = 2;
    /** @var int Most options. */
    public const MAX_OPTIONS = 50;
    /** @var int Longest option text. */
    private const MAX_OPTION = 255;

    /** @var int[] Results name => CHOICE_SHOWRESULTS_* (not, after answer, after close, always). */
    private const RESULTS = ['never' => 0, 'after_answer' => 1, 'after_close' => 2, 'always' => 3];

    /** @var int[] Publish name => CHOICE_PUBLISH_* (anonymous, names). */
    private const PUBLISH = ['anonymous' => 0, 'names' => 1];

    /**
     * Module name.
     *
     * @return string
     */
    public static function modname(): string {
        return 'choice';
    }

    /**
     * Short English title.
     *
     * @return string
     */
    public static function title(): string {
        return 'Choice';
    }

    /**
     * English guidance for an instructional designer.
     *
     * @return string
     */
    public static function purpose(): string {
        return 'A single question with a list of options that each student picks from: quick polls, checking prior '
            . 'knowledge, choosing a topic or a time slot (with a limit of places per option). It is not graded; use a '
            . 'quiz to assess and a feedback activity for a survey with several questions.';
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
                'options' => [
                    'type' => 'array', 'minItems' => self::MIN_OPTIONS, 'maxItems' => self::MAX_OPTIONS,
                    'description' => 'The options, in order. On a change they replace the current ones, which is only '
                        . 'possible while nobody has answered.',
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['text'],
                        'properties' => [
                            'text' => [
                                'type' => 'string', 'minLength' => 1, 'maxLength' => self::MAX_OPTION,
                                'description' => 'Text of the option, plain text.',
                            ],
                            'limit' => [
                                'type' => 'integer', 'minimum' => 0, 'maximum' => 100000,
                                'description' => 'Most students who can pick it (0 or left out = no limit).',
                            ],
                        ],
                    ],
                ],
                'allow_update' => [
                    'type' => 'boolean',
                    'description' => 'Students can change their answer. Default false.',
                ],
                'show_results' => [
                    'type' => 'string', 'enum' => array_keys(self::RESULTS),
                    'description' => 'When students see the results: never (default), after_answer, after_close or '
                        . 'always.',
                ],
                'publish' => [
                    'type' => 'string', 'enum' => array_keys(self::PUBLISH),
                    'description' => 'Results shown to students without names (anonymous, the default) or with them.',
                ],
                'open' => [
                    'type' => 'string', 'maxLength' => 40,
                    'description' => 'Students can answer from this date-time (ISO 8601 with time zone). Empty string '
                        . 'for no limit.',
                ],
                'close' => [
                    'type' => 'string', 'maxLength' => 40,
                    'description' => 'Students can answer until this date-time (ISO 8601 with time zone), after open. '
                        . 'Empty string for no limit.',
                ],
                'completion_submit' => [
                    'type' => 'boolean',
                    'description' => "Completion condition (mode 'auto'): the student answers.",
                ],
            ],
        ];
    }

    /**
     * Names of the required settings.
     *
     * @return string[]
     */
    public static function required_settings(): array {
        return ['options'];
    }

    /**
     * Checks the options and the dates.
     *
     * @param array $settings Settings sent.
     * @param \stdClass $course Course.
     * @return void
     */
    public function validate(array $settings, \stdClass $course): void {
        foreach (array_values((array) ($settings['options'] ?? [])) as $index => $option) {
            if (self::option_text((string) ($option['text'] ?? '')) === '') {
                throw new tool_exception('validation_error', "options[{$index}].text: cannot be empty.");
            }
        }
        $open = array_key_exists('open', $settings) ? dates::parse((string) $settings['open'], 'open') : 0;
        $close = array_key_exists('close', $settings) ? dates::parse((string) $settings['close'], 'close') : 0;
        if ($open && $close && $close <= $open) {
            throw new tool_exception('validation_error', 'close: must be after open.');
        }
    }

    /**
     * Writes the settings into the data of choice_add_instance() / choice_update_instance().
     *
     * @param array $settings Settings sent.
     * @param \stdClass $moduleinfo Module data.
     * @param \stdClass $course Course.
     * @param \cm_info|null $cm Existing module on an update.
     * @return void
     */
    public function to_moduleinfo(array $settings, \stdClass $moduleinfo, \stdClass $course, ?\cm_info $cm): void {
        global $DB;
        $existing = [];
        if ($cm) {
            $record = $DB->get_record('choice', ['id' => $cm->instance], '*', MUST_EXIST);
            foreach ((array) $record as $field => $value) {
                if (
                    !in_array($field, ['id', 'course', 'name', 'intro', 'introformat', 'timemodified'], true)
                        && !property_exists($moduleinfo, $field)
                ) {
                    $moduleinfo->$field = $value;
                }
            }
            $existing = array_values($DB->get_records(
                'choice_options',
                ['choiceid' => $cm->instance],
                'id ASC',
                'id, text, maxanswers'
            ));
        } else {
            $defaults = ['publish' => 0, 'showresults' => 0, 'display' => 0, 'allowupdate' => 0, 'allowmultiple' => 0,
                'showunanswered' => 0, 'includeinactive' => 0, 'limitanswers' => 0, 'timeopen' => 0, 'timeclose' => 0,
                'showpreview' => 0, 'completionsubmit' => 0, 'showavailable' => 0];
            foreach ($defaults as $field => $value) {
                if (!property_exists($moduleinfo, $field)) {
                    $moduleinfo->$field = $value;
                }
            }
        }

        if (array_key_exists('options', $settings)) {
            if ($cm && $DB->record_exists('choice_answers', ['choiceid' => $cm->instance])) {
                throw new tool_exception('conflict', 'Students have already answered this choice, so its options cannot '
                    . 'be replaced.');
            }
            $options = array_values($settings['options']);
            $moduleinfo->option = [];
            $moduleinfo->limit = [];
            $moduleinfo->optionid = [];
            foreach ($options as $index => $option) {
                $moduleinfo->option[$index] = self::option_text((string) $option['text']);
                $moduleinfo->limit[$index] = (int) ($option['limit'] ?? 0);
                $moduleinfo->optionid[$index] = isset($existing[$index]) ? (int) $existing[$index]->id : 0;
            }
            // Existing options beyond the new ones are sent empty: choice_update_instance() deletes them.
            for ($index = count($options); $index < count($existing); $index++) {
                $moduleinfo->option[$index] = '';
                $moduleinfo->limit[$index] = 0;
                $moduleinfo->optionid[$index] = (int) $existing[$index]->id;
            }
            $moduleinfo->limitanswers = max($moduleinfo->limit) > 0 ? 1 : 0;
        } else if ($cm) {
            $moduleinfo->option = [];
            $moduleinfo->limit = [];
            $moduleinfo->optionid = [];
            foreach ($existing as $index => $option) {
                $moduleinfo->option[$index] = (string) $option->text;
                $moduleinfo->limit[$index] = (int) $option->maxanswers;
                $moduleinfo->optionid[$index] = (int) $option->id;
            }
        }
        if (array_key_exists('allow_update', $settings)) {
            $moduleinfo->allowupdate = $settings['allow_update'] ? 1 : 0;
        }
        if (array_key_exists('show_results', $settings)) {
            $moduleinfo->showresults = self::RESULTS[$settings['show_results']];
        }
        if (array_key_exists('publish', $settings)) {
            $moduleinfo->publish = self::PUBLISH[$settings['publish']];
        }
        if (array_key_exists('open', $settings)) {
            $moduleinfo->timeopen = dates::parse((string) $settings['open'], 'open');
        }
        if (array_key_exists('close', $settings)) {
            $moduleinfo->timeclose = dates::parse((string) $settings['close'], 'close');
        }
        if (!empty($moduleinfo->timeopen) && !empty($moduleinfo->timeclose) && $moduleinfo->timeclose <= $moduleinfo->timeopen) {
            throw new tool_exception('validation_error', 'close: must be after open.');
        }
        if (array_key_exists('completion_submit', $settings)) {
            $moduleinfo->completionsubmit = $settings['completion_submit'] ? 1 : 0;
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
        if (!empty($settings['options']) && is_array($settings['options'])) {
            $options = [];
            foreach ($settings['options'] as $option) {
                $options[] = self::option_text((string) ($option['text'] ?? ''))
                    . (!empty($option['limit']) ? ' (up to ' . (int) $option['limit'] . ')' : '');
            }
            $list = implode('; ', $options);
            $lines[] = 'Options: ' . (\core_text::strlen($list) > 600 ? \core_text::substr($list, 0, 597) . '...' : $list);
        }
        if (isset($settings['allow_update'])) {
            $lines[] = 'Students can change their answer: ' . ($settings['allow_update'] ? 'yes' : 'no') . '.';
        }
        if (isset($settings['show_results'])) {
            $lines[] = 'Results shown to students: ' . str_replace('_', ' ', (string) $settings['show_results']) . '.';
        }
        if (isset($settings['publish'])) {
            $lines[] = 'Results ' . ($settings['publish'] === 'names' ? 'with' : 'without') . ' names.';
        }
        foreach (['open' => 'Opens', 'close' => 'Closes'] as $setting => $label) {
            if (isset($settings[$setting])) {
                try {
                    $lines[] = $label . ': ' . dates::shown(dates::parse((string) $settings[$setting], $setting)) . '.';
                } catch (tool_exception $e) {
                    $lines[] = $label . ': not a valid date.';
                }
            }
        }
        if (!empty($settings['completion_submit'])) {
            $lines[] = 'Completed when the student answers.';
        }
        return $lines;
    }

    /**
     * Current values of the settings.
     *
     * @param \cm_info $cm Course module.
     * @return array
     */
    public function current(\cm_info $cm): array {
        global $DB;
        $record = $DB->get_record('choice', ['id' => $cm->instance], '*', MUST_EXIST);
        $options = [];
        foreach ($DB->get_records('choice_options', ['choiceid' => $cm->instance], 'id ASC', 'id, text, maxanswers') as $option) {
            $item = ['text' => text_sanitizer::clean_plain((string) $option->text, self::MAX_OPTION)];
            if (!empty($record->limitanswers) && (int) $option->maxanswers > 0) {
                $item['limit'] = (int) $option->maxanswers;
            }
            $options[] = $item;
        }
        $current = [
            'options' => $options,
            'allow_update' => !empty($record->allowupdate),
            'open' => (string) dates::iso((int) $record->timeopen),
            'close' => (string) dates::iso((int) $record->timeclose),
            'completion_submit' => !empty($record->completionsubmit),
        ];
        $results = array_search((int) $record->showresults, self::RESULTS, true);
        if ($results !== false) {
            $current['show_results'] = $results;
        }
        $publish = array_search((int) $record->publish, self::PUBLISH, true);
        if ($publish !== false) {
            $current['publish'] = $publish;
        }
        return $current;
    }

    /**
     * Whether any student answered.
     *
     * @param \cm_info $cm Course module.
     * @return bool
     */
    public function has_user_data(\cm_info $cm): bool {
        global $DB;
        return $DB->record_exists('choice_answers', ['choiceid' => $cm->instance]);
    }

    /**
     * Text of an option as it will be stored.
     *
     * @param string $text Text sent.
     * @return string
     */
    private static function option_text(string $text): string {
        $text = text_sanitizer::clean_plain((string) preg_replace('/\s+/u', ' ', $text), self::MAX_OPTION);
        return trim(clean_param($text, PARAM_TEXT));
    }
}
