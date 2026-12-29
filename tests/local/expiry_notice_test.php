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

use local_pluginiaconnect\fixtures\integration_records;
use local_pluginiaconnect\task\notify_expiring;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../fixtures/integration_records.php');

#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\expiry_notice::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\task\notify_expiring::class)]
/**
 * Tests of the optional warning before a connection ends (0.6.0).
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_pluginiaconnect\local\expiry_notice
 * @covers     \local_pluginiaconnect\task\notify_expiring
 */
final class expiry_notice_test extends \advanced_testcase {
    /** @var string Grant table. */
    private const GRANT = 'local_pluginiaconnect_grant';
    /** @var string Token table. */
    private const TOKEN = 'local_pluginiaconnect_token';

    /**
     * Each test starts clean, with the connector on.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        set_config('enabled', 1, 'local_pluginiaconnect');
    }

    /**
     * A connection of a user with chosen dates.
     *
     * @param int $userid Owner.
     * @param int $created When the connection and its tokens were created.
     * @param int $expiry Date of the connection.
     * @param int|null $refresh Expiry of the refresh token; null for a connection without one.
     * @param int|null $clientid Application; a new one when null.
     * @return int Grant id.
     */
    private function connection(int $userid, int $created, int $expiry, ?int $refresh, ?int $clientid = null): int {
        global $DB;
        $grantid = integration_records::grant($userid, $clientid);
        $DB->update_record(self::GRANT, (object) ['id' => $grantid, 'timecreated' => $created, 'timeabsoluteexpiry' => $expiry]);
        $DB->set_field(self::TOKEN, 'timecreated', $created, ['grantid' => $grantid]);
        if ($refresh === null) {
            $DB->delete_records(self::TOKEN, ['grantid' => $grantid, 'type' => 'refresh']);
        } else {
            $DB->set_field(self::TOKEN, 'timeexpires', $refresh, ['grantid' => $grantid, 'type' => 'refresh']);
        }
        return $grantid;
    }

    /**
     * The factory value is off, and with it off nothing is sent or written, whatever is about to end.
     */
    public function test_off_by_default_sends_and_writes_nothing(): void {
        global $DB;
        $this->assertSame(0, config::DEFAULTS['expirynotice']);
        $this->assertFalse(config::bool('expirynotice'));
        $now = time();
        $user = $this->getDataGenerator()->create_user();
        $this->connection((int) $user->id, $now - 100 * DAYSECS, $now + DAYSECS, $now + DAYSECS);
        $this->connection((int) $user->id, $now - 28 * DAYSECS, $now + 100 * DAYSECS, $now + 2 * DAYSECS);
        $before = $DB->get_records(self::GRANT, null, 'id');
        $sink = $this->redirectMessages();

        $this->assertSame(0, expiry_notice::run($now));
        (new notify_expiring())->execute();

        $this->assertCount(0, $sink->get_messages());
        $this->assertEquals($before, $DB->get_records(self::GRANT, null, 'id'));
        $this->assertSame(0, $DB->count_records_select(self::GRANT, 'timeexpirynotified IS NOT NULL'));
        $sink->close();

        // Switched on, but with the connector off: nothing either.
        set_config('expirynotice', 1, 'local_pluginiaconnect');
        set_config('enabled', 0, 'local_pluginiaconnect');
        $this->assertSame(0, expiry_notice::run($now));
        $this->assertEquals($before, $DB->get_records(self::GRANT, null, 'id'));
    }

    /**
     * Which connections are due, why, and in which order.
     */
    public function test_due_connections(): void {
        global $DB;
        set_config('expirynotice', 1, 'local_pluginiaconnect');
        $generator = $this->getDataGenerator();
        $ana = (int) $generator->create_user()->id;
        $now = time();
        $window = expiry_notice::WINDOW;
        $this->assertSame(7 * DAYSECS, $window);
        $old = $now - 100 * DAYSECS;

        // The date of the connection is inside the window: due, at the limit too; one second outside, not yet.
        $date = $this->connection($ana, $old, $now + 3 * DAYSECS, $now + 3 * DAYSECS);
        $atlimit = $this->connection($ana, $old, $now + $window, $now + $window);
        $outside = $this->connection($ana, $old, $now + $window + 1, $now + $window + 1);
        // Unused: the refresh token runs out in two days and the date of the connection is months away.
        $idle = $this->connection($ana, $now - 28 * DAYSECS, $now + 100 * DAYSECS, $now + 2 * DAYSECS);
        // Both inside the window: the one that comes first is announced, which is the lack of use.
        $both = $this->connection($ana, $old, $now + 5 * DAYSECS, $now + DAYSECS);
        // In use: its refresh token is fresh.
        $inuse = $this->connection($ana, $now - HOURSECS, $now + 100 * DAYSECS, $now + 30 * DAYSECS);
        // A connection that lasts a week or less, and a refresh token that does, get no warning.
        $short = $this->connection($ana, $now - DAYSECS, $now - DAYSECS + $window, $now - DAYSECS + $window);
        $shorttoken = $this->connection($ana, $now - DAYSECS, $now + 100 * DAYSECS, $now + DAYSECS);
        // An idle lifetime of eight days and somebody who used the assistant two days ago: the refresh token runs
        // out inside the window, but the connection is not unused. It is, once a week has passed without use.
        $everyotherday = $this->connection($ana, $now - 2 * DAYSECS, $now + 100 * DAYSECS, $now + 6 * DAYSECS);
        // Already over, revoked, or with no key left: nothing to warn about.
        $over = $this->connection($ana, $old, $now, $now);
        $revoked = $this->connection($ana, $old, $now + DAYSECS, $now + DAYSECS);
        $DB->set_field(self::GRANT, 'status', 0, ['id' => $revoked]);
        $dead = $this->connection($ana, $old, $now + DAYSECS, $now + DAYSECS);
        $DB->set_field(self::TOKEN, 'timeexpires', $now - 5, ['grantid' => $dead]);
        // Without permission to renew: its access token lasts an hour, so nothing either.
        $accessonly = $this->connection($ana, $now - 60, $now + 100 * DAYSECS, null);
        // Somebody suspended and somebody deleted are not warned.
        $suspended = $generator->create_user(['suspended' => 1]);
        $this->connection((int) $suspended->id, $old, $now + DAYSECS, $now + DAYSECS);
        $deleted = $generator->create_user();
        $this->connection((int) $deleted->id, $old, $now + DAYSECS, $now + DAYSECS);
        $DB->set_field('user', 'deleted', 1, ['id' => $deleted->id]);

        $due = expiry_notice::due($now);
        $this->assertSame(
            [[$both, 'idle', $now + DAYSECS], [$idle, 'idle', $now + 2 * DAYSECS], [$date, 'date', $now + 3 * DAYSECS],
                [$atlimit, 'date', $now + $window]],
            array_map(static fn(\stdClass $item): array => [$item->grantid, $item->reason, $item->end], $due)
        );
        foreach ([$outside, $inuse, $short, $shorttoken, $everyotherday, $over, $revoked, $dead, $accessonly] as $grantid) {
            $this->assertNotContains($grantid, array_column($due, 'grantid'));
        }
        // A second later the one that was just outside is due as well.
        $this->assertContains($outside, array_column(expiry_notice::due($now + 1), 'grantid'));
        // Lack of use is real once the refresh token has gone a week without being renewed: one second before it is
        // not, at that second it is.
        $week = array_column(expiry_notice::due($now + 5 * DAYSECS - 1), 'grantid');
        $this->assertNotContains($everyotherday, $week);
        $later = array_column(expiry_notice::due($now + 5 * DAYSECS), 'reason', 'grantid');
        $this->assertSame('idle', $later[$everyotherday] ?? null);
    }

    /**
     * When lack of use would close the connection before its date, the lack of use is what is announced, with its
     * own text; the date is announced only once the connection has been used again.
     */
    public function test_the_end_that_comes_first_is_announced(): void {
        global $DB;
        set_config('expirynotice', 1, 'local_pluginiaconnect');
        $user = $this->getDataGenerator()->create_user();
        $now = time();
        $grantid = $this->connection((int) $user->id, $now - 100 * DAYSECS, $now + 5 * DAYSECS, $now + DAYSECS);
        $this->preventResetByRollback();
        $sink = $this->redirectMessages();

        $this->assertSame(1, expiry_notice::run($now));
        $messages = $sink->get_messages();
        $this->assertCount(1, $messages);
        $this->assertStringContainsString('lack of use', reset($messages)->fullmessage);
        $this->assertStringNotContainsString('do not have to do anything now', reset($messages)->fullmessage);
        $this->assertEquals($now + DAYSECS, $DB->get_field(self::GRANT, 'timeexpirynotified', ['id' => $grantid]));
        $sink->clear();
        // Not used: nothing else is announced; the connection will be closed on the date already given.
        $this->assertSame(0, expiry_notice::run($now + HOURSECS));
        $this->assertCount(0, $sink->get_messages());

        // Used again: the new refresh token lasts until the date of the connection, which is announced now.
        $DB->set_field(self::TOKEN, 'timeused', $now + 2 * HOURSECS, ['grantid' => $grantid, 'type' => 'refresh']);
        $DB->insert_record(self::TOKEN, (object) [
            'grantid' => $grantid, 'type' => 'refresh', 'tokenhash' => hash('sha256', random_string(40)),
            'timeexpires' => $now + 5 * DAYSECS, 'timecreated' => $now + 2 * HOURSECS, 'timelastused' => 0,
        ]);
        $this->assertSame(1, expiry_notice::run($now + 3 * HOURSECS));
        $messages = $sink->get_messages();
        $this->assertCount(1, $messages);
        $this->assertStringContainsString('approved again', reset($messages)->fullmessage);
        $this->assertEquals($now + 5 * DAYSECS, $DB->get_field(self::GRANT, 'timeexpirynotified', ['id' => $grantid]));
        $sink->close();
    }

    /**
     * Somebody who connected the same assistant again keeps the old connection, never used again, until it runs out.
     * Nothing is said about it: the advice to use it could not be followed, the assistant uses the new one.
     */
    public function test_a_replaced_connection_is_not_warned_about(): void {
        global $DB;
        set_config('expirynotice', 1, 'local_pluginiaconnect');
        $generator = $this->getDataGenerator();
        $ana = (int) $generator->create_user()->id;
        $ben = (int) $generator->create_user()->id;
        $now = time();
        $client = integration_records::client();
        $other = integration_records::client();
        $unused = fn(int $userid, int $clientid): int =>
            $this->connection($userid, $now - 28 * DAYSECS, $now + 100 * DAYSECS, $now + 2 * DAYSECS, $clientid);
        $fresh = fn(int $userid, int $clientid): int =>
            $this->connection($userid, $now - DAYSECS, $now + 100 * DAYSECS, $now + 29 * DAYSECS, $clientid);

        // Replaced: same person, application, address and assistant, and the new one can be used.
        $replaced = $unused($ana, $client);
        $new = $fresh($ana, $client);
        // The same goes for the one that reaches its date, here with a third application.
        $third = integration_records::client();
        $replaceddate = $this->connection($ana, $now - 177 * DAYSECS, $now + 3 * DAYSECS, $now + 3 * DAYSECS, $third);
        $newdate = $fresh($ana, $third);
        // Not replaced: the newer connection is of another application, of another person, to another address (the
        // extended connection is a different one), of another assistant, or it can no longer be used.
        $otherclient = $unused($ana, $other);
        $otherperson = $unused($ben, $client);
        $otheraddress = $unused($ana, $client);
        $DB->set_field(self::GRANT, 'resource', 'https://www.example.com/moodle/local/pluginiaconnect/mcp_extended.php', [
            'id' => $otheraddress,
        ]);
        $otherassistant = $unused($ana, $client);
        $DB->set_field(self::GRANT, 'actorid', 'chatgpt', ['id' => $otherassistant]);

        $due = array_column(expiry_notice::due($now), 'reason', 'grantid');
        $this->assertArrayNotHasKey($replaced, $due);
        $this->assertArrayNotHasKey($replaceddate, $due);
        $this->assertArrayNotHasKey($new, $due);
        $this->assertArrayNotHasKey($newdate, $due);
        $this->assertSame(
            [$otherclient => 'idle', $otherperson => 'idle', $otheraddress => 'idle', $otherassistant => 'idle'],
            array_intersect_key($due, array_flip([$otherclient, $otherperson, $otheraddress, $otherassistant]))
        );
        $this->assertCount(4, $due);

        // The new connections are disconnected: the old ones are the ones left, and they are warned about.
        $DB->set_field_select(self::GRANT, 'status', 0, 'id IN (?, ?)', [$new, $newdate]);
        $due = array_column(expiry_notice::due($now), 'reason', 'grantid');
        $this->assertSame('idle', $due[$replaced] ?? null);
        $this->assertSame('date', $due[$replaceddate] ?? null);
        // The same when they are still open but have no key left.
        $DB->set_field_select(self::GRANT, 'status', 1, 'id IN (?, ?)', [$new, $newdate]);
        $DB->set_field_select(self::TOKEN, 'timeexpires', $now - 5, 'grantid IN (?, ?)', [$new, $newdate]);
        $due = array_column(expiry_notice::due($now), 'reason', 'grantid');
        $this->assertSame('idle', $due[$replaced] ?? null);
        $this->assertSame('date', $due[$replaceddate] ?? null);
    }

    /**
     * Switched on: one notification of the site for each connection and end date, to the owner, with the name of the
     * application, the date and the page of their connections. A connection used again may be warned about again.
     */
    public function test_warnings_are_sent_once_for_each_end_date(): void {
        global $DB;
        set_config('expirynotice', 1, 'local_pluginiaconnect');
        $generator = $this->getDataGenerator();
        $ana = $generator->create_user();
        $ben = $generator->create_user();
        $client = integration_records::client();
        $now = time();
        $date = $this->connection((int) $ana->id, $now - 100 * DAYSECS, $now + 3 * DAYSECS, $now + 3 * DAYSECS, $client);
        $idle = $this->connection((int) $ben->id, $now - 28 * DAYSECS, $now + 100 * DAYSECS, $now + 2 * DAYSECS, $client);
        // In use, with another application (with the same one it would replace the unused connection).
        $untouched = $this->connection((int) $ben->id, $now - HOURSECS, $now + 100 * DAYSECS, $now + 60 * DAYSECS);
        $this->preventResetByRollback();
        $sink = $this->redirectMessages();

        $this->assertSame(2, expiry_notice::run($now));
        $messages = $sink->get_messages();
        $this->assertCount(2, $messages);
        $byuser = [];
        foreach ($messages as $message) {
            $this->assertSame('local_pluginiaconnect', $message->component);
            $this->assertSame('connectionexpiring', $message->eventtype);
            $this->assertEquals(1, $message->notification);
            $this->assertStringContainsString('Test assistant', $message->subject);
            $this->assertStringContainsString('/local/pluginiaconnect/connections.php', $message->fullmessage);
            $this->assertStringNotContainsString('[[', $message->subject . $message->fullmessage . $message->smallmessage);
            $byuser[(int) $message->useridto] = $message;
        }
        $shown = static fn(int $time, \stdClass $user): string => userdate(
            $time,
            get_string('strftimedatetimeshort', 'langconfig'),
            \core_date::get_user_timezone($user)
        );
        $this->assertStringContainsString($shown($now + 3 * DAYSECS, $ana), $byuser[(int) $ana->id]->fullmessage);
        $this->assertStringContainsString('approved again', $byuser[(int) $ana->id]->fullmessage);
        $this->assertStringContainsString($shown($now + 2 * DAYSECS, $ben), $byuser[(int) $ben->id]->fullmessage);
        $this->assertStringContainsString('lack of use', $byuser[(int) $ben->id]->fullmessage);
        // The end date warned about is kept in the connection; the others stay empty.
        $this->assertEquals($now + 3 * DAYSECS, $DB->get_field(self::GRANT, 'timeexpirynotified', ['id' => $date]));
        $this->assertEquals($now + 2 * DAYSECS, $DB->get_field(self::GRANT, 'timeexpirynotified', ['id' => $idle]));
        $this->assertNull($DB->get_field(self::GRANT, 'timeexpirynotified', ['id' => $untouched]));
        $sink->clear();

        // The next runs send nothing more: the same end dates.
        $this->assertSame(0, expiry_notice::run($now + HOURSECS));
        (new notify_expiring())->execute();
        $this->assertCount(0, $sink->get_messages());

        // Ben uses the connection again: its refresh token is replaced and the end for lack of use moves on. When
        // that new date comes near, a new warning is due. The date of the connection of Ana never moves: no more.
        $DB->set_field(self::TOKEN, 'timeused', $now + DAYSECS, ['grantid' => $idle, 'type' => 'refresh']);
        $DB->insert_record(self::TOKEN, (object) [
            'grantid' => $idle, 'type' => 'refresh', 'tokenhash' => hash('sha256', random_string(40)),
            'timeexpires' => $now + 31 * DAYSECS, 'timecreated' => $now + DAYSECS, 'timelastused' => 0,
        ]);
        $this->assertSame(0, expiry_notice::run($now + 2 * DAYSECS));
        $this->assertSame(1, expiry_notice::run($now + 25 * DAYSECS));
        $again = $sink->get_messages();
        $this->assertCount(1, $again);
        $this->assertEquals($ben->id, reset($again)->useridto);
        $this->assertEquals($now + 31 * DAYSECS, $DB->get_field(self::GRANT, 'timeexpirynotified', ['id' => $idle]));
        $sink->close();

        // The provider exists, so each person can switch the notification off in their preferences.
        $providers = array_column(message_get_providers_for_user($ana->id), 'name');
        $this->assertContains('connectionexpiring', $providers);
    }

    /**
     * The task is registered, has a name and the warnings of one run are capped.
     */
    public function test_task_and_cap(): void {
        global $DB;
        $task = \core\task\manager::get_scheduled_task('\\' . notify_expiring::class);
        $this->assertInstanceOf(notify_expiring::class, $task);
        $this->assertNotEmpty($task->get_name());
        $this->assertSame(200, expiry_notice::MAX_PER_RUN);

        set_config('expirynotice', 1, 'local_pluginiaconnect');
        $now = time();
        $user = (int) $this->getDataGenerator()->create_user()->id;
        $client = integration_records::client();
        $first = $this->connection($user, $now - 100 * DAYSECS, $now + DAYSECS, $now + DAYSECS, $client);
        // 200 more rows with the same dates, written directly: the nearest end goes first, the last one waits. Each
        // one is of a different assistant, so that none replaces another.
        $grant = $DB->get_record(self::GRANT, ['id' => $first], '*', MUST_EXIST);
        $token = $DB->get_record(self::TOKEN, ['grantid' => $first, 'type' => 'refresh'], '*', MUST_EXIST);
        unset($grant->id, $token->id);
        $grant->timeabsoluteexpiry = $now + 2 * DAYSECS;
        $token->timeexpires = $now + 2 * DAYSECS;
        $last = 0;
        for ($i = 0; $i < expiry_notice::MAX_PER_RUN; $i++) {
            $grant->actorid = 'assistant' . $i;
            $last = (int) $DB->insert_record(self::GRANT, $grant);
            $token->grantid = $last;
            $token->tokenhash = hash('sha256', 'cap' . $i);
            $DB->insert_record(self::TOKEN, $token);
        }
        $this->preventResetByRollback();
        $sink = $this->redirectMessages();
        $this->assertSame(expiry_notice::MAX_PER_RUN, expiry_notice::run($now));
        $this->assertCount(expiry_notice::MAX_PER_RUN, $sink->get_messages());
        $this->assertNotNull($DB->get_field(self::GRANT, 'timeexpirynotified', ['id' => $first]));
        $this->assertNull($DB->get_field(self::GRANT, 'timeexpirynotified', ['id' => $last]));
        // The one left goes in the next run.
        $this->assertSame(1, expiry_notice::run($now));
        $this->assertNotNull($DB->get_field(self::GRANT, 'timeexpirynotified', ['id' => $last]));
        $sink->close();
    }
}
