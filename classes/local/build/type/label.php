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
use local_pluginiaconnect\local\build\limits;
use local_pluginiaconnect\local\guardrail\text_sanitizer;
use local_pluginiaconnect\local\tool\tool_exception;

/**
 * Text and media area (mod_label) as a type of the course-building connection (amendment 4, section 3.2).
 *
 * The content of a label is the description of the module: it is written as the introduction editor of the form, so
 * the common 'intro' does not apply. Without a name, label_add_instance() takes one from the content (get_label_name());
 * when the content changes and the name was the one taken from the old content, the name follows the new content.
 * Verified against Moodle 4.5 and 5.3 (same functions in both).
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class label extends \local_pluginiaconnect\extension\activity_type {
    /**
     * Module name.
     *
     * @return string
     */
    public static function modname(): string {
        return 'label';
    }

    /**
     * Short English title.
     *
     * @return string
     */
    public static function title(): string {
        return 'Text and media area';
    }

    /**
     * English guidance for an instructional designer.
     *
     * @return string
     */
    public static function purpose(): string {
        return 'Text, images or embedded media shown directly on the course page, between activities. Choose it for '
            . 'short instructions, transitions, headings inside a section or a welcome message; it has no page of its '
            . 'own, so longer content belongs in a page.';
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
                'content' => [
                    'type' => 'string', 'minLength' => 1, 'maxLength' => limits::MAX_HTML_CHARS,
                    'description' => 'What the area shows on the course page (HTML). Images and embedded media only from '
                        . 'https addresses.',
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
        return ['content'];
    }

    /**
     * Checks that the content is not empty once cleaned.
     *
     * @param array $settings Settings sent.
     * @param \stdClass $course Course.
     * @return void
     */
    public function validate(array $settings, \stdClass $course): void {
        if (array_key_exists('content', $settings) && html::clean((string) $settings['content'], 'content') === '') {
            throw new tool_exception('validation_error', 'content: cannot be empty.');
        }
    }

    /**
     * Writes the content as the description of the module.
     *
     * @param array $settings Settings sent.
     * @param \stdClass $moduleinfo Module data.
     * @param \stdClass $course Course.
     * @param \cm_info|null $cm Existing module on an update.
     * @return void
     */
    public function to_moduleinfo(array $settings, \stdClass $moduleinfo, \stdClass $course, ?\cm_info $cm): void {
        global $CFG, $DB;
        // The form of a label always shows its content on the course page.
        $moduleinfo->showdescription = 1;
        if (!array_key_exists('content', $settings)) {
            return;
        }
        $moduleinfo->introeditor = [
            'text' => html::clean((string) $settings['content'], 'content'),
            'format' => FORMAT_HTML,
            // On an update, the draft area of get_moduleinfo_data() keeps the files of the current content.
            'itemid' => (int) ($moduleinfo->introeditor['itemid'] ?? 0),
        ];
        if ($cm && isset($moduleinfo->name) && $moduleinfo->name === $cm->name) {
            require_once($CFG->dirroot . '/mod/label/lib.php');
            $record = $DB->get_record('label', ['id' => $cm->instance], 'id, name, intro, introformat', MUST_EXIST);
            $probe = (object) ['name' => '', 'intro' => $record->intro, 'introformat' => $record->introformat,
                'coursemodule' => $cm->id];
            if (get_label_name($probe) === (string) $record->name) {
                // The name came from the old content: label_update_instance() takes a new one from the new content.
                $moduleinfo->name = '';
            }
        }
    }

    /**
     * Plain-text summary of the settings sent.
     *
     * @param array $settings Settings sent.
     * @return string[]
     */
    public function describe(array $settings): array {
        if (!isset($settings['content'])) {
            return [];
        }
        $text = trim((string) preg_replace('/\s+/u', ' ', text_sanitizer::to_plain((string) $settings['content'])));
        return ['Content: ' . (\core_text::strlen($text) > 300 ? \core_text::substr($text, 0, 297) . '...' : $text)];
    }

    /**
     * Current values of the settings.
     *
     * @param \cm_info $cm Course module.
     * @return array
     */
    public function current(\cm_info $cm): array {
        global $DB;
        $record = $DB->get_record('label', ['id' => $cm->instance], 'id, intro, introformat', MUST_EXIST);
        $content = file_rewrite_pluginfile_urls(
            (string) $record->intro,
            'pluginfile.php',
            $cm->context->id,
            'mod_label',
            'intro',
            null
        );
        return [
            'content' => (int) $record->introformat === FORMAT_HTML ? $content
                : format_text($content, (int) $record->introformat, ['context' => $cm->context, 'filter' => false]),
        ];
    }

    /**
     * A label keeps nothing of its students.
     *
     * @param \cm_info $cm Course module.
     * @return bool
     */
    public function has_user_data(\cm_info $cm): bool {
        return false;
    }
}
