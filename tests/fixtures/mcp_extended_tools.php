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

/**
 * Probe tool of the extended connection, for the tests of the second endpoint (amendment 3, D31).
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/mcp_test_tools.php');

/**
 * The teacher probe, declared as a tool of the extended connection. It exists only in the test suite.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class local_pluginiaconnect_extended_probe extends local_pluginiaconnect_teacher_probe {
    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'extended_probe';
    }

    /**
     * Endpoint the tool belongs to.
     *
     * @return string
     */
    public static function endpoint(): string {
        return \local_pluginiaconnect\local\urls::ENDPOINT_EXTENDED;
    }
}
