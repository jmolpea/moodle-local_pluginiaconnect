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

namespace local_pluginiaconnect\task;

use local_pluginiaconnect\local\config;
use local_pluginiaconnect\local\expiry_notice;

/**
 * Hourly: warns the owners of the connections that are about to end, when the site switched that on (0.6.0).
 *
 * With the setting off (the factory value) the task does nothing at all.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class notify_expiring extends \core\task\scheduled_task {
    /**
     * Task name.
     *
     * @return string
     */
    public function get_name() {
        return get_string('task_notify_expiring', config::COMPONENT);
    }

    /**
     * Sends the warnings that are due.
     *
     * @return void
     */
    public function execute() {
        $sent = expiry_notice::run(time());
        if ($sent) {
            mtrace("Warnings about connections that are about to end: {$sent}.");
        }
    }
}
