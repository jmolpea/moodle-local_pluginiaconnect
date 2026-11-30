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

namespace local_pluginiaconnect\local\tool;

/**
 * Table of a system report as the report defines it: the filters each person saves for themselves are left out.
 *
 * The core table applies the filters of the viewer when it builds its query, unless it is in editing mode. System
 * reports have no editing mode of their own, so the mode is set before the query is built. It has no other effect
 * on a system report table.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class system_report_rows_table extends \core_reportbuilder\table\system_report_table {
    /**
     * Constructor.
     *
     * @param string $uniqueid Unique id of the table.
     * @param array $parameters Parameters of the report.
     */
    public function __construct(string $uniqueid, array $parameters = []) {
        $this->set_report_editing(true);
        parent::__construct($uniqueid, $parameters);
    }
}
