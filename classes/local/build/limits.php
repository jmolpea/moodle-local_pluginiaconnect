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

/**
 * Limits of a course plan and of the course-building tools (amendment 4, section 3). Above any of them the call fails
 * with validation_error.
 *
 * The HTTP body of the endpoints that serve these tools may reach request::MAX_BODY_BUILD (4 MB), so that 2 MB of
 * arguments still fit once escaped in JSON; the tools check MAX_ARGS_BYTES on the arguments themselves.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class limits {
    /** @var int Sections in one plan. */
    public const MAX_SECTIONS = 60;
    /** @var int Activities in one plan. */
    public const MAX_ACTIVITIES = 400;
    /** @var int Questions in one plan or one call of add_quiz_questions. */
    public const MAX_QUESTIONS = 1000;
    /** @var int Characters of one HTML field. */
    public const MAX_HTML_CHARS = 200000;
    /** @var int Bytes of the arguments of one call, as JSON with unescaped Unicode and slashes. */
    public const MAX_ARGS_BYTES = 2097152;

    /**
     * Size of the arguments of a call as counted against MAX_ARGS_BYTES.
     *
     * @param array $args Arguments.
     * @return int Bytes.
     */
    public static function args_bytes(array $args): int {
        return strlen((string) json_encode($args, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
}
