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
 * The one account an administrator write of the extended connection acts on (amendment 3, C.5): a local account of
 * this site, never the caller, never an administrator, never the guest.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class site_user_target {
    /**
     * The account, or 'not_found' with the same answer for a missing account, the caller and an administrator.
     *
     * @param int $userid User id sent by the caller.
     * @param \stdClass $caller User the call runs as.
     * @return \stdClass
     */
    public static function account(int $userid, \stdClass $caller): \stdClass {
        global $CFG, $DB;
        $user = $DB->get_record('user', ['id' => $userid, 'deleted' => 0]);
        if (
            !$user || $userid === (int) $caller->id || is_siteadmin($user) || isguestuser($user)
            || (int) $user->mnethostid !== (int) $CFG->mnet_localhost_id
        ) {
            throw new tool_exception('not_found', 'No account with this id that can be changed through the connector was found.');
        }
        return $user;
    }

    /**
     * Name and user name of the account, for a summary.
     *
     * @param \stdClass $user User.
     * @return string
     */
    public static function label(\stdClass $user): string {
        $name = people::name($user, \context_system::instance());
        $username = html_entity_decode(strip_tags((string) $user->username), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return "{$name} (user name: " . \local_pluginiaconnect\local\guardrail\text_sanitizer::clean_plain($username, 100) . ')';
    }
}
