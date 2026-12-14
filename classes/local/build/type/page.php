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
 * Page (mod_page) as a type of the course-building connection (amendment 4, section 3.2).
 *
 * The values end up in page_add_instance() / page_update_instance(), as from the activity form. The content is HTML
 * cleaned by Moodle; it never brings files (E4-10), and the files a page already has stay where they are. How the page
 * opens follows the defaults of the site. Verified against Moodle 4.5 and 5.3 (same functions in both).
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class page extends \local_pluginiaconnect\extension\activity_type {
    /**
     * Module name.
     *
     * @return string
     */
    public static function modname(): string {
        return 'page';
    }

    /**
     * Short English title.
     *
     * @return string
     */
    public static function title(): string {
        return 'Page';
    }

    /**
     * English guidance for an instructional designer.
     *
     * @return string
     */
    public static function purpose(): string {
        return 'A web page of content written in the course: explanations, readings, worked examples, embedded videos '
            . 'from https addresses. Choose it for content students read or watch inside the course; a book is better '
            . 'when the content runs to several chapters, and a text and media area when a short text should sit on the '
            . 'course page itself.';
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
                    'description' => 'Content of the page (HTML). Images and embedded media only from https addresses.',
                ],
                'display_description' => [
                    'type' => 'boolean',
                    'description' => 'Show the description of the activity above the content. Default: the setting of '
                        . 'the site.',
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
     * Checks what the schema cannot express.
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
     * Writes the settings into the data of page_add_instance() / page_update_instance().
     *
     * @param array $settings Settings sent.
     * @param \stdClass $moduleinfo Module data.
     * @param \stdClass $course Course.
     * @param \cm_info|null $cm Existing module on an update.
     * @return void
     */
    public function to_moduleinfo(array $settings, \stdClass $moduleinfo, \stdClass $course, ?\cm_info $cm): void {
        global $CFG, $DB;
        require_once($CFG->libdir . '/resourcelib.php');
        $config = get_config('page');
        if ($cm) {
            // Start from what is stored: page_update_instance() rewrites every field from the data it receives.
            $record = $DB->get_record('page', ['id' => $cm->instance], '*', MUST_EXIST);
            foreach (['content', 'contentformat', 'display', 'displayoptions', 'revision', 'legacyfiles'] as $field) {
                if (!property_exists($moduleinfo, $field)) {
                    $moduleinfo->$field = $record->$field;
                }
            }
            $options = (array) (unserialize_array((string) $record->displayoptions) ?: []);
            $moduleinfo->printintro = $options['printintro'] ?? ($config->printintro ?? 0);
            $moduleinfo->printlastmodified = $options['printlastmodified'] ?? ($config->printlastmodified ?? 1);
            $moduleinfo->popupwidth = $options['popupwidth'] ?? ($config->popupwidth ?? 620);
            $moduleinfo->popupheight = $options['popupheight'] ?? ($config->popupheight ?? 450);
        } else {
            $moduleinfo->display = (int) ($config->display ?? RESOURCELIB_DISPLAY_OPEN);
            $moduleinfo->popupwidth = (int) ($config->popupwidth ?? 620);
            $moduleinfo->popupheight = (int) ($config->popupheight ?? 450);
            $moduleinfo->printintro = (int) ($config->printintro ?? 0);
            $moduleinfo->printlastmodified = (int) ($config->printlastmodified ?? 1);
            $moduleinfo->revision = 1;
            $moduleinfo->legacyfiles = 0;
        }
        if (array_key_exists('content', $settings)) {
            $moduleinfo->content = html::clean((string) $settings['content'], 'content');
            $moduleinfo->contentformat = FORMAT_HTML;
        }
        if (array_key_exists('display_description', $settings)) {
            $moduleinfo->printintro = $settings['display_description'] ? 1 : 0;
        }
        // The editor element of the form: with item 0 the files of the content area are not touched.
        $moduleinfo->page = [
            'text' => (string) ($moduleinfo->content ?? ''),
            'format' => (int) ($moduleinfo->contentformat ?? FORMAT_HTML),
            'itemid' => 0,
        ];
    }

    /**
     * Plain-text summary of the settings sent.
     *
     * @param array $settings Settings sent.
     * @return string[]
     */
    public function describe(array $settings): array {
        $lines = [];
        if (isset($settings['content'])) {
            $text = trim((string) preg_replace('/\s+/u', ' ', text_sanitizer::to_plain((string) $settings['content'])));
            $lines[] = 'Content (' . \core_text::strlen($text) . ' characters of text): '
                . (\core_text::strlen($text) > 300 ? \core_text::substr($text, 0, 297) . '...' : $text);
        }
        if (isset($settings['display_description'])) {
            $lines[] = 'Description shown above the content: ' . ($settings['display_description'] ? 'yes' : 'no') . '.';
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
        $record = $DB->get_record('page', ['id' => $cm->instance], '*', MUST_EXIST);
        $options = (array) (unserialize_array((string) $record->displayoptions) ?: []);
        $content = file_rewrite_pluginfile_urls(
            (string) $record->content,
            'pluginfile.php',
            $cm->context->id,
            'mod_page',
            'content',
            (int) $record->revision
        );
        return [
            'content' => (int) $record->contentformat === FORMAT_HTML ? $content
                : format_text($content, (int) $record->contentformat, ['context' => $cm->context, 'filter' => false]),
            'display_description' => !empty($options['printintro']),
        ];
    }

    /**
     * A page keeps nothing of its students.
     *
     * @param \cm_info $cm Course module.
     * @return bool
     */
    public function has_user_data(\cm_info $cm): bool {
        return false;
    }
}
