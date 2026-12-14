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
 * Dates of a course plan and of the course-building tools: strict ISO 8601 with a time zone, with the same rules as
 * write_tool::timestamp(), and a message that names the field by its path.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class dates {
    /** @var string Strict ISO 8601 date-time with a time zone. */
    private const PATTERN = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2})?(\.\d{1,6})?(Z|[+-]\d{2}:\d{2})$/';
    /** @var int Earliest accepted moment (2000-01-01). */
    private const MIN = 946684800;
    /** @var int Latest accepted moment (2100-01-01). */
    private const MAX = 4102444800;

    /**
     * Timestamp of a date-time sent by the caller.
     *
     * @param string|null $value Value sent by the caller; '' or null mean "not set".
     * @param string $path Path of the field for error messages, e.g. 'sections[0].availability.from'.
     * @return int Timestamp, or 0 when not set.
     * @throws tool_exception validation_error when the value is not a real date-time with a time zone in range.
     */
    public static function parse(?string $value, string $path): int {
        if ($value === null || $value === '') {
            return 0;
        }
        $prefix = $path === '' ? '' : $path . ': ';
        $date = preg_match(self::PATTERN, $value) ? date_create_immutable($value) : false;
        $errors = \DateTimeImmutable::getLastErrors();
        if (!$date || ($errors && ($errors['warning_count'] || $errors['error_count']))) {
            throw new tool_exception(
                'validation_error',
                $prefix . 'must be an ISO 8601 date-time with a time zone, for example 2027-03-01T23:59:00+01:00.'
            );
        }
        $timestamp = $date->getTimestamp();
        if ($timestamp < self::MIN || $timestamp > self::MAX) {
            throw new tool_exception('validation_error', $prefix . 'is outside the accepted range of dates.');
        }
        return $timestamp;
    }

    /**
     * Date shown in a summary, in the time zone of the current user.
     *
     * @param int $timestamp Timestamp; 0 means not set.
     * @return string
     */
    public static function shown(int $timestamp): string {
        return $timestamp ? userdate($timestamp, get_string('strftimedatetimeshort', 'langconfig')) : 'not set';
    }

    /**
     * ISO 8601 date-time in UTC of a stored timestamp, for results; null when not set.
     *
     * @param int $timestamp Timestamp.
     * @return string|null
     */
    public static function iso(int $timestamp): ?string {
        return $timestamp ? gmdate('Y-m-d\TH:i:s\Z', $timestamp) : null;
    }
}
