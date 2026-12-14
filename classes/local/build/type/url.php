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

use local_pluginiaconnect\local\tool\tool_exception;

/**
 * URL (mod_url) as a type of the course-building connection (amendment 4, section 3.2).
 *
 * A link to an external web page. Only http and https addresses (never javascript:, data: nor a file of the site), and
 * the connector never fetches it (E4-10: no request from the server). The values end up in url_add_instance() /
 * url_update_instance(); the URL variables of an existing activity and the popup size are kept. Verified against
 * Moodle 4.5 and 5.3 (same functions in both).
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class url extends \local_pluginiaconnect\extension\activity_type {
    /** @var int Longest address. */
    public const MAX_URL = 2048;

    /** @var int[] Display name => RESOURCELIB_DISPLAY_* (auto, embed, open, new). */
    private const DISPLAY = ['auto' => 0, 'embed' => 1, 'open' => 5, 'new_window' => 3];

    /**
     * Module name.
     *
     * @return string
     */
    public static function modname(): string {
        return 'url';
    }

    /**
     * Short English title.
     *
     * @return string
     */
    public static function title(): string {
        return 'URL';
    }

    /**
     * English guidance for an instructional designer.
     *
     * @return string
     */
    public static function purpose(): string {
        return 'A link to a resource on another website (an article, a video, a tool, an open textbook). Choose it to '
            . 'point students to external material without copying it into the course; use a page when the content '
            . 'should live in the course.';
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
                'external_url' => [
                    'type' => 'string', 'minLength' => 10, 'maxLength' => self::MAX_URL, 'pattern' => '^https?://[^\s]+$',
                    'description' => 'Address of the web page, starting with https:// (or http://).',
                ],
                'display' => [
                    'type' => 'string', 'enum' => array_keys(self::DISPLAY),
                    'description' => "How the link opens: 'auto' (Moodle decides), 'embed' (inside the course page), "
                        . "'open' (in the same window) or 'new_window'. Only the ways the site allows. Default: the "
                        . 'setting of the site.',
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
        return ['external_url'];
    }

    /**
     * Checks the address and the display allowed on the site.
     *
     * @param array $settings Settings sent.
     * @param \stdClass $course Course.
     * @return void
     */
    public function validate(array $settings, \stdClass $course): void {
        if (array_key_exists('external_url', $settings)) {
            self::address((string) $settings['external_url']);
        }
        if (array_key_exists('display', $settings)) {
            $allowed = self::allowed_displays();
            if (!in_array($settings['display'], $allowed, true)) {
                throw new tool_exception('validation_error', 'display: this site only allows ' . implode(', ', $allowed)
                    . '.');
            }
        }
    }

    /**
     * Writes the settings into the data of url_add_instance() / url_update_instance().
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
        $config = get_config('url');
        if ($cm) {
            // The function url_update_instance() rebuilds the display options and the URL variables from the data it receives.
            $record = $DB->get_record('url', ['id' => $cm->instance], '*', MUST_EXIST);
            foreach (['externalurl', 'display', 'displayoptions', 'parameters'] as $field) {
                if (!property_exists($moduleinfo, $field)) {
                    $moduleinfo->$field = $record->$field;
                }
            }
            $options = (array) (unserialize_array((string) $record->displayoptions) ?: []);
            $moduleinfo->printintro = $options['printintro'] ?? ($config->printintro ?? 1);
            $moduleinfo->popupwidth = $options['popupwidth'] ?? ($config->popupwidth ?? 620);
            $moduleinfo->popupheight = $options['popupheight'] ?? ($config->popupheight ?? 450);
            $parameters = (array) (unserialize_array((string) $record->parameters) ?: []);
            $i = 0;
            foreach ($parameters as $parameter => $variable) {
                $moduleinfo->{"parameter_{$i}"} = $parameter;
                $moduleinfo->{"variable_{$i}"} = $variable;
                $i++;
            }
        } else {
            $moduleinfo->display = (int) ($config->display ?? RESOURCELIB_DISPLAY_AUTO);
            $moduleinfo->popupwidth = (int) ($config->popupwidth ?? 620);
            $moduleinfo->popupheight = (int) ($config->popupheight ?? 450);
            $moduleinfo->printintro = (int) ($config->printintro ?? 1);
        }
        if (array_key_exists('external_url', $settings)) {
            $moduleinfo->externalurl = self::address((string) $settings['external_url']);
        }
        if (array_key_exists('display', $settings)) {
            $moduleinfo->display = self::DISPLAY[$settings['display']];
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
        if (isset($settings['external_url'])) {
            $lines[] = 'Link to: ' . \core_text::substr(clean_param((string) $settings['external_url'], PARAM_URL), 0, 300);
        }
        if (isset($settings['display'])) {
            $lines[] = 'Opens: ' . str_replace('_', ' ', (string) $settings['display']) . '.';
        }
        return $lines;
    }

    /**
     * Current values of the settings. A display the schema does not offer (frame, popup, download) is left out.
     *
     * @param \cm_info $cm Course module.
     * @return array
     */
    public function current(\cm_info $cm): array {
        global $DB;
        $record = $DB->get_record('url', ['id' => $cm->instance], '*', MUST_EXIST);
        $current = ['external_url' => (string) $record->externalurl];
        $display = array_search((int) $record->display, self::DISPLAY, true);
        if ($display !== false) {
            $current['display'] = $display;
        }
        return $current;
    }

    /**
     * A URL keeps nothing of its students.
     *
     * @param \cm_info $cm Course module.
     * @return bool
     */
    public function has_user_data(\cm_info $cm): bool {
        return false;
    }

    /**
     * Ways of opening a link that this site allows, among those of the schema.
     *
     * @return string[]
     */
    private static function allowed_displays(): array {
        $configured = (string) (get_config('url', 'displayoptions') ?: '');
        $values = $configured === '' ? array_values(self::DISPLAY) : array_map('intval', explode(',', $configured));
        return array_keys(array_filter(self::DISPLAY, static fn(int $value): bool => in_array($value, $values, true)));
    }

    /**
     * Address as it will be stored, or a validation error.
     *
     * @param string $address Address sent.
     * @return string
     */
    private static function address(string $address): string {
        $address = trim($address);
        $parts = parse_url($address);
        $clean = clean_param($address, PARAM_URL);
        if (
            !preg_match('~^https?://[^\s]+$~i', $address) || $parts === false || empty($parts['host'])
            || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true) || $clean !== $address
            || \core_text::strlen($address) > self::MAX_URL
        ) {
            throw new tool_exception('validation_error', 'external_url: must be a complete http or https address, for '
                . 'example https://example.org/page.');
        }
        return $address;
    }
}
