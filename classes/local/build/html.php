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

namespace local_pluginiaconnect\local\build;

use local_pluginiaconnect\local\tool\tool_exception;

/**
 * Rich text written by the assistant for a course (amendment 4, section 3): summaries, descriptions, page contents.
 *
 * Every value goes through the HTML cleaner of Moodle (clean_text() with FORMAT_HTML, never noclean), is limited to
 * limits::MAX_HTML_CHARS characters and may only show images from https addresses (E4-10: the connector never stores
 * files, so an image cannot point to a file of the site, to a data address nor to plain http).
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class html {
    /**
     * Cleans HTML written by the assistant. An empty value is allowed and stays empty.
     *
     * @param string $html HTML sent by the caller.
     * @param string $path Path of the field for error messages, e.g. 'sections[2].summary'.
     * @return string Cleaned HTML.
     * @throws tool_exception validation_error when the value is too long or shows an image that is not https.
     */
    public static function clean(string $html, string $path): string {
        if (\core_text::strlen($html) > limits::MAX_HTML_CHARS) {
            throw new tool_exception(
                'validation_error',
                self::prefix($path) . 'must have at most ' . limits::MAX_HTML_CHARS . ' characters.'
            );
        }
        // Control characters other than tab and line breaks never belong in rich text.
        $html = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $html);
        if (trim($html) === '') {
            return '';
        }
        $clean = trim(clean_text($html, FORMAT_HTML));
        self::check_images($clean, $path);
        return $clean;
    }

    /**
     * Editor value for a moduleinfo object (introeditor, page content and the like).
     *
     * @param string $html HTML sent by the caller.
     * @param string $path Path of the field for error messages.
     * @return array ['text' => cleaned HTML, 'format' => FORMAT_HTML, 'itemid' => 0]
     */
    public static function editor(string $html, string $path): array {
        return ['text' => self::clean($html, $path), 'format' => FORMAT_HTML, 'itemid' => 0];
    }

    /**
     * Refuses an image whose address is not https once the HTML is clean.
     *
     * @param string $clean Cleaned HTML.
     * @param string $path Path of the field for error messages.
     * @return void
     */
    private static function check_images(string $clean, string $path): void {
        if (stripos($clean, '<img') === false) {
            return;
        }
        preg_match_all('~<img\b[^>]*>~i', $clean, $tags);
        foreach ($tags[0] as $tag) {
            $src = null;
            if (preg_match('~\bsrc\s*=\s*(?:"([^"]*)"|\'([^\']*)\')~i', $tag, $match)) {
                $src = html_entity_decode($match[1] !== '' ? $match[1] : ($match[2] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }
            if ($src === null || !preg_match('~^https://[^\s/?#]+~i', trim($src)) || stripos($tag, 'srcset') !== false) {
                throw new tool_exception(
                    'validation_error',
                    self::prefix($path) . 'images may only be shown from an https address; files cannot be uploaded.'
                );
            }
        }
    }

    /**
     * Start of an error message naming the field.
     *
     * @param string $path Path of the field.
     * @return string
     */
    private static function prefix(string $path): string {
        return $path === '' ? '' : $path . ': ';
    }
}
