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
 * Upgrade steps.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Runs the upgrade steps from an older version of the plugin.
 *
 * @param int $oldversion Version the site is upgrading from.
 * @return bool
 */
function xmldb_local_pluginiaconnect_upgrade($oldversion) {
    if ($oldversion < 2026112500) {
        // New message provider (connection created) and observer of the plugin's own event:
        // both are loaded from db/messages.php and db/events.php when the version changes.
        upgrade_plugin_savepoint(true, 2026112500, 'local', 'pluginiaconnect');
    }

    if ($oldversion < 2026112600) {
        // Write tools, confirmation and approval. The nine write tools arrive switched off: their cells of
        // the tool matrix have no stored value, and an unset cell of a write tool means off. A new message
        // provider (change waiting for approval) is loaded from db/messages.php.
        upgrade_plugin_savepoint(true, 2026112600, 'local', 'pluginiaconnect');
    }

    if ($oldversion < 2026112601) {
        // New observers (capabilities of a role changed, role edited or deleted) that drop the cached
        // profiles: they are loaded from db/events.php when the version changes. Nothing stored changes.
        upgrade_plugin_savepoint(true, 2026112601, 'local', 'pluginiaconnect');
    }

    if ($oldversion < 2026112602) {
        global $DB;
        // The action that removed enrolments was replaced, before any release, by "set_enrolment_status",
        // which suspends or reactivates and removes nothing. What a development site stored under the old
        // name is cleared: its cells of the tool matrix and its approval mode. The new action arrives
        // switched off, like every action that changes something. A change still waiting under the old
        // name can no longer be applied, so it is closed as expired; the audit record is left as it is.
        $old = 'unenrol_users_from_course';
        foreach (['student', 'teacher', 'manager', 'admin'] as $profile) {
            unset_config("tool_{$old}_{$profile}", 'local_pluginiaconnect');
        }
        unset_config("approval_{$old}", 'local_pluginiaconnect');
        $DB->set_field_select(
            'local_pluginiaconnect_action',
            'timeresolved',
            time(),
            "tool = :tool AND status = :status",
            ['tool' => $old, 'status' => 'pending']
        );
        $DB->set_field('local_pluginiaconnect_action', 'status', 'expired', ['tool' => $old, 'status' => 'pending']);
        $DB->delete_records('local_pluginiaconnect_idem', ['tool' => $old]);
        upgrade_plugin_savepoint(true, 2026112602, 'local', 'pluginiaconnect');
    }

    if ($oldversion < 2026112603) {
        // New setting "advertisedscopes": which scopes an assistant is told to ask for when it connects.
        // Upgraded sites get the factory value, like new ones: every scope with an action switched on.
        if (get_config('local_pluginiaconnect', 'advertisedscopes') === false) {
            set_config('advertisedscopes', 'active', 'local_pluginiaconnect');
        }
        upgrade_plugin_savepoint(true, 2026112603, 'local', 'pluginiaconnect');
    }

    if ($oldversion < 2026121400) {
        global $DB;
        // Amendment 4, E4-11: provenance of the sections, activities and enrolment methods the connector creates. The
        // fourteen tools of the course-building connection arrive switched off (D23), like every tool added after
        // version 1.0; a new observer (course deleted) is loaded from db/events.php.
        $dbman = $DB->get_manager();
        $table = new xmldb_table('local_pluginiaconnect_built');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('objecttype', XMLDB_TYPE_CHAR, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('objectid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('courseid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('actionid', XMLDB_TYPE_INTEGER, '10', null, null, null, null);
        $table->add_field('toolname', XMLDB_TYPE_CHAR, '64', null, XMLDB_NOTNULL, null, null);
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('courseid', XMLDB_KEY_FOREIGN, ['courseid'], 'course', ['id']);
        $table->add_index('objecttype-objectid', XMLDB_INDEX_UNIQUE, ['objecttype', 'objectid']);
        $table->add_index('userid', XMLDB_INDEX_NOTUNIQUE, ['userid']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }
        upgrade_plugin_savepoint(true, 2026121400, 'local', 'pluginiaconnect');
    }

    if ($oldversion < 2026122900) {
        global $DB;
        // 0.6.0: optional warning before a connection ends (setting "expirynotice", off unless the site switches it
        // on). The end date a connection was last warned about is kept in the connection itself. A new message
        // provider (connectionexpiring) and a new scheduled task (notify_expiring) are loaded from db/messages.php
        // and db/tasks.php. No stored value changes: the new column starts empty.
        $dbman = $DB->get_manager();
        $table = new xmldb_table('local_pluginiaconnect_grant');
        $field = new xmldb_field('timeexpirynotified', XMLDB_TYPE_INTEGER, '10', null, null, null, null, 'timeabsoluteexpiry');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_plugin_savepoint(true, 2026122900, 'local', 'pluginiaconnect');
    }

    return true;
}
