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

namespace local_pluginiaconnect\local;

use local_pluginiaconnect\local\oauth\client_repository;
use local_pluginiaconnect\local\oauth\token_service;

/**
 * Optional warning to the owner of a connection that is about to end (0.6.0). Off unless the site switches on the
 * setting 'expirynotice'; with it off nothing is read, written or sent.
 *
 * A connection ends by itself in two ways, and each has its own text:
 * - 'date': the date of the connection arrives (setting 'grantabsolutettl'); the person has to approve it again;
 * - 'idle': it went unused until its refresh token ran out (setting 'refreshidlettl'); using it before that date
 *   keeps it.
 *
 * Rules:
 * - the warning is sent once the end is WINDOW seconds away or less, by the scheduled task (hourly);
 * - one warning for each connection and end date: the end date warned about is kept in the connection
 *   ('timeexpirynotified') and a later end date (the connection was used again, so its idle date moved on) may be
 *   warned about again; the date of the connection never moves, so it is warned about once;
 * - when both ends fall inside the window only the date of the connection is announced;
 * - a connection, or a refresh token, whose whole life is not longer than WINDOW gets no warning: it would arrive
 *   with the connection itself;
 * - only connections that can still be used ({@see token_service::usable_sql()}) of users who are neither deleted
 *   nor suspended, and only while the connector is switched on;
 * - at most MAX_PER_RUN warnings in one run, the nearest ends first; the rest go in the next run;
 * - one attempt: the end date is noted even when the message could not be sent.
 *
 * The warning is a notification of the site (message provider 'connectionexpiring'): how it reaches the person, and
 * whether it does, is up to their notification preferences.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class expiry_notice {
    /** @var int Seconds before the end at which the warning is sent. */
    public const WINDOW = 7 * DAYSECS;
    /** @var int Most warnings sent in one run of the task. */
    public const MAX_PER_RUN = 200;
    /** @var string The date of the connection arrives. */
    public const REASON_DATE = 'date';
    /** @var string The connection went unused. */
    public const REASON_IDLE = 'idle';

    /**
     * Sends the warnings that are due.
     *
     * @param int $now Current time.
     * @return int Number of warnings attempted.
     */
    public static function run(int $now): int {
        global $DB;
        if (!config::bool('enabled') || !config::bool('expirynotice')) {
            return 0;
        }
        $sent = 0;
        foreach (self::due($now) as $item) {
            if ($sent >= self::MAX_PER_RUN) {
                break;
            }
            // Noted first: a failure while sending must not make the task send it again every hour.
            $DB->set_field('local_pluginiaconnect_grant', 'timeexpirynotified', $item->end, ['id' => $item->grantid]);
            self::send($item);
            $sent++;
        }
        return $sent;
    }

    /**
     * The connections to warn about now, the nearest end first, one entry for each connection.
     *
     * @param int $now Current time.
     * @return \stdClass[] Each with grantid, userid, clientid, end (timestamp) and reason.
     */
    public static function due(int $now): array {
        global $DB;
        $limit = $now + self::WINDOW;
        $user = 'JOIN {user} u ON u.id = g.userid AND u.deleted = 0 AND u.suspended = 0';
        $due = [];

        // The date of the connection.
        [$usable, $params] = token_service::usable_sql('g', 'dt', $now);
        $sql = "SELECT g.id, g.userid, g.clientid, g.timeabsoluteexpiry AS endtime
                  FROM {local_pluginiaconnect_grant} g
                  $user
                 WHERE g.status = 1 AND g.timeabsoluteexpiry > :now AND g.timeabsoluteexpiry <= :limit
                       AND g.timeabsoluteexpiry - g.timecreated > :window
                       AND (g.timeexpirynotified IS NULL OR g.timeexpirynotified < g.timeabsoluteexpiry)
                       AND $usable";
        $params += ['now' => $now, 'limit' => $limit, 'window' => self::WINDOW];
        foreach ($DB->get_records_sql($sql, $params) as $record) {
            $due[(int) $record->id] = self::item($record, self::REASON_DATE);
        }

        // Lack of use: the refresh token that keeps the connection alive runs out before the date of the connection.
        $sql = "SELECT t.id AS tokenid, g.id, g.userid, g.clientid, t.timeexpires AS endtime
                  FROM {local_pluginiaconnect_grant} g
                  $user
                  JOIN {local_pluginiaconnect_token} t ON t.grantid = g.id
                 WHERE g.status = 1 AND g.timeabsoluteexpiry > :limit
                       AND t.type = 'refresh' AND t.timerevoked IS NULL AND (t.timeused IS NULL OR t.timeused = 0)
                       AND t.timeexpires > :now AND t.timeexpires <= :tokenlimit
                       AND t.timeexpires - t.timecreated > :window
                       AND (g.timeexpirynotified IS NULL OR g.timeexpirynotified < t.timeexpires)";
        $params = ['now' => $now, 'limit' => $limit, 'tokenlimit' => $limit, 'window' => self::WINDOW];
        foreach ($DB->get_records_sql($sql, $params) as $record) {
            $grantid = (int) $record->id;
            // Should a connection ever hold two such tokens, the one that lasts longer decides when it ends.
            if (!isset($due[$grantid]) || $due[$grantid]->end < (int) $record->endtime) {
                $due[$grantid] = self::item($record, self::REASON_IDLE);
            }
        }

        usort($due, static fn(\stdClass $a, \stdClass $b): int => [$a->end, $a->grantid] <=> [$b->end, $b->grantid]);
        return $due;
    }

    /**
     * One connection to warn about.
     *
     * @param \stdClass $record Row with id, userid, clientid and endtime.
     * @param string $reason REASON_DATE or REASON_IDLE.
     * @return \stdClass
     */
    private static function item(\stdClass $record, string $reason): \stdClass {
        return (object) [
            'grantid' => (int) $record->id,
            'userid' => (int) $record->userid,
            'clientid' => (int) $record->clientid,
            'end' => (int) $record->endtime,
            'reason' => $reason,
        ];
    }

    /**
     * Sends one warning, in the language and the time zone of the person.
     *
     * @param \stdClass $item Entry of {@see self::due()}.
     * @return void
     */
    private static function send(\stdClass $item): void {
        $user = \core_user::get_user($item->userid);
        if (!$user || !empty($user->deleted)) {
            return;
        }
        $client = client_repository::get_by_id($item->clientid);
        $manager = get_string_manager();
        $lang = $user->lang ?? null;
        $url = new \moodle_url('/local/pluginiaconnect/connections.php');
        $a = (object) [
            'client' => $client ? $client->name : $manager->get_string(
                'message_connectioncreated_unknownclient',
                config::COMPONENT,
                null,
                $lang
            ),
            'date' => userdate(
                $item->end,
                $manager->get_string('strftimedatetimeshort', 'langconfig', null, $lang),
                \core_date::get_user_timezone($user)
            ),
            'url' => $url->out(false),
        ];
        $text = $manager->get_string('message_connectionexpiring_' . $item->reason . '_body', config::COMPONENT, $a, $lang);

        $message = new \core\message\message();
        $message->component = config::COMPONENT;
        $message->name = 'connectionexpiring';
        $message->userfrom = \core_user::get_noreply_user();
        $message->userto = $user;
        $message->subject = $manager->get_string('message_connectionexpiring_subject', config::COMPONENT, $a, $lang);
        $message->fullmessage = $text;
        $message->fullmessageformat = FORMAT_PLAIN;
        $message->fullmessagehtml = \html_writer::tag('p', s($text));
        $message->smallmessage = $manager->get_string(
            'message_connectionexpiring_' . $item->reason . '_small',
            config::COMPONENT,
            $a,
            $lang
        );
        $message->notification = 1;
        $message->contexturl = $url->out(false);
        $message->contexturlname = $manager->get_string('myconnections', config::COMPONENT, null, $lang);
        try {
            message_send($message);
        } catch (\Throwable $e) {
            debugging('The warning about a connection that is about to end could not be sent.', DEBUG_DEVELOPER);
        }
    }
}
