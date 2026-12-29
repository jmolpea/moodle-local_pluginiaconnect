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

namespace local_pluginiaconnect;

use local_pluginiaconnect\fixtures\integration_records;
use local_pluginiaconnect\local\audit\report;
use local_pluginiaconnect\local\connections;
use local_pluginiaconnect\local\mcp\tool_registry;
use local_pluginiaconnect\local\oauth\token_service;
use local_pluginiaconnect\local\policy\site_policy;
use local_pluginiaconnect\local\tool\tool_requirement;
use local_pluginiaconnect\local\tools_matrix;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/local/pluginiaconnect/tests/fixtures/integration_records.php');
require_once($CFG->dirroot . '/local/pluginiaconnect/tests/fixtures/mcp_fixture.php');
require_once($CFG->dirroot . '/local/pluginiaconnect/tests/fixtures/mcp_test_tools.php');
require_once($CFG->libdir . '/adminlib.php');

#[\PHPUnit\Framework\Attributes\CoversClass(connections::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(report::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(tools_matrix::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(observer::class)]
/**
 * Tests of what the user and administrator pages rely on: listing and revoking
 * connections, the audit report, the tool matrix, page permissions and the
 * notification of a new connection.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_pluginiaconnect\local\connections
 * @covers     \local_pluginiaconnect\local\audit\report
 * @covers     \local_pluginiaconnect\local\tools_matrix
 * @covers     \local_pluginiaconnect\observer
 */
final class phase2_pages_test extends \advanced_testcase {
    /**
     * Each test starts clean.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
    }

    /**
     * Removes the probe tools registered by a test.
     */
    protected function tearDown(): void {
        tool_registry::set_test_tools([]);
        parent::tearDown();
    }

    /**
     * A user sees their own connections only, with profile, access level and dates, and no secret.
     */
    public function test_own_connections_list(): void {
        global $DB;
        $generator = $this->getDataGenerator();
        $ana = $generator->create_user(['firstname' => 'Ana', 'lastname' => 'Pérez']);
        $other = $generator->create_user();
        $readgrant = integration_records::grant($ana->id);
        [, $context] = \local_pluginiaconnect_mcp_fixture::grant(
            $ana->id,
            'teacher',
            ['profile', 'courses.read', 'grades.write'],
            ['clienttype' => 'gateway', 'actor' => 'Copilot <b>Cowork</b>', 'actorid' => 'copilot-cowork']
        );
        integration_records::grant($other->id);
        $revoked = integration_records::grant($ana->id);
        token_service::revoke_grant($revoked, 'user');

        $rows = connections::for_user($ana->id);
        $this->assertCount(2, $rows);
        $byid = array_column($rows, null, 'id');

        $read = $byid[$readgrant];
        $this->assertSame('Ana Pérez', $read['userfullname']);
        $this->assertFalse($read['write']);
        $this->assertSame(get_string('level_read', 'local_pluginiaconnect'), $read['levelname']);
        $this->assertSame(get_string('profile_student', 'local_pluginiaconnect'), $read['profilename']);
        $this->assertFalse($read['hasactor']);

        $write = $byid[$context->grantid];
        $this->assertTrue($write['write']);
        $this->assertSame(get_string('level_write', 'local_pluginiaconnect'), $write['levelname']);
        $this->assertTrue($write['isgateway']);
        // The assistant name declared by the gateway is plain text for the template to escape.
        $this->assertSame('Copilot <b>Cowork</b>', $write['actor']);

        // Nothing that could act as a credential is in the rows.
        $encoded = json_encode($rows);
        foreach ($DB->get_fieldset_select('local_pluginiaconnect_token', 'tokenhash', '1 = 1') as $hash) {
            $this->assertStringNotContainsString($hash, $encoded);
        }
        $this->assertStringNotContainsString('pc_at_', $encoded);
    }

    /**
     * A user can revoke their own connection and nobody else's; the token dies at once.
     */
    public function test_revoke_own(): void {
        global $DB;
        $generator = $this->getDataGenerator();
        $ana = $generator->create_user();
        $eve = $generator->create_user();
        [$token, $context] = \local_pluginiaconnect_mcp_fixture::grant($ana->id, 'student', ['profile', 'courses.read']);
        $this->assertNotNull(token_service::authenticate($token));

        $this->assertFalse(connections::revoke_own($context->grantid, (int) $eve->id), 'Another user cannot revoke it');
        $this->assertNotNull(token_service::authenticate($token));
        $this->assertFalse(connections::revoke_own(987654, (int) $ana->id));

        $sink = $this->redirectEvents();
        $this->assertTrue(connections::revoke_own($context->grantid, (int) $ana->id));
        $events = $sink->get_events();
        $sink->close();
        $this->assertNull(token_service::authenticate($token));
        $this->assertSame('user', $DB->get_field('local_pluginiaconnect_grant', 'revokedby', ['id' => $context->grantid]));
        $this->assertCount(1, $events);
        $this->assertInstanceOf(\local_pluginiaconnect\event\connection_revoked::class, reset($events));
        $this->assertSame([], connections::for_user($ana->id));
    }

    /**
     * A connection past the date it ends by itself is not active, even before the clean-up task marks it
     * (audit BUG-01): the user's list, the administrator's total and rows, the filter of applications and
     * the preferences link apply the rule every call of an assistant is checked with. Reading changes no row.
     */
    public function test_expired_connections_are_not_shown_as_active(): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/local/pluginiaconnect/lib.php');
        $generator = $this->getDataGenerator();
        $ana = $generator->create_user();
        $ben = $generator->create_user();
        $clienta = integration_records::client();
        $clientb = integration_records::client();
        $now = 1800000000;
        $expiring = static function (int $userid, int $clientid, int $expiry) use ($DB): int {
            $grantid = integration_records::grant($userid, $clientid);
            $DB->set_field('local_pluginiaconnect_grant', 'timeabsoluteexpiry', $expiry, ['id' => $grantid]);
            return $grantid;
        };
        $past = $expiring((int) $ana->id, $clientb, $now - DAYSECS);
        $atlimit = $expiring((int) $ana->id, $clienta, $now);
        $future = $expiring((int) $ana->id, $clienta, $now + DAYSECS);
        // Ben has one connection, with the second application, and it is past its date.
        $benpast = $expiring((int) $ben->id, $clientb, $now - 1);
        // A token that expired does not end a connection that is still within its date.
        $DB->set_field('local_pluginiaconnect_token', 'timeexpires', $now - HOURSECS, ['grantid' => $future, 'type' => 'access']);
        $before = $DB->get_records('local_pluginiaconnect_grant', null, 'id');

        // One second before the limit two connections are active; at the limit and after it, one.
        $this->assertEqualsCanonicalizing(
            [$atlimit, $future],
            array_column(connections::for_user((int) $ana->id, $now - 1), 'id')
        );
        foreach ([$now, $now + 1] as $when) {
            $this->assertSame([$future], array_column(connections::for_user((int) $ana->id, $when), 'id'));
            $this->assertSame(1, connections::count(null, null, $when));
            $this->assertSame(1, connections::count((int) $ana->id, null, $when));
            $this->assertSame(0, connections::count((int) $ben->id, null, $when));
            $this->assertSame(0, connections::count(null, $clientb, $when));
            $this->assertSame([$future], array_column(connections::search(null, null, 0, 0, $when), 'id'));
            // The application whose connections are all past their date is not offered in the filter.
            $this->assertSame([$clienta], array_keys(connections::clients_in_use($when)));
        }
        $this->assertEqualsCanonicalizing([$clienta, $clientb], array_keys(connections::clients_in_use($now - DAYSECS - 1)));
        // Total and rows agree page by page.
        $this->assertSame(2, connections::count(null, null, $now - 1));
        $this->assertCount(1, connections::search(null, null, 0, 1, $now - 1));
        $this->assertCount(1, connections::search(null, null, 1, 1, $now - 1));
        $this->assertCount(0, connections::search(null, null, 2, 1, $now - 1));
        // Nothing was written by reading.
        $this->assertEquals($before, $DB->get_records('local_pluginiaconnect_grant', null, 'id'));

        // With the real clock (all four dates are in the past or the future of today in the same way).
        $DB->set_field('local_pluginiaconnect_grant', 'timeabsoluteexpiry', time() + DAYSECS, ['id' => $future]);
        $DB->set_field('local_pluginiaconnect_grant', 'timeabsoluteexpiry', time() - 5, ['id' => $atlimit]);
        $DB->set_field('local_pluginiaconnect_grant', 'timeabsoluteexpiry', time() - 5, ['id' => $past]);
        $DB->set_field('local_pluginiaconnect_grant', 'timeabsoluteexpiry', time() - 5, ['id' => $benpast]);
        $this->assertTrue(connections::has_active((int) $ana->id));
        $this->assertFalse(connections::has_active((int) $ben->id));
        $this->assertFalse(connections::has_active(0));

        // The preferences link, with the connector off, is for who still has something to disconnect.
        $link = static function (\stdClass $user): bool {
            $course = get_site();
            $node = \navigation_node::create('Account', null, \navigation_node::TYPE_CONTAINER);
            local_pluginiaconnect_extend_navigation_user_settings(
                $node,
                $user,
                \context_user::instance($user->id),
                $course,
                \context_course::instance($course->id)
            );
            return (bool) $node->get('local_pluginiaconnect_connections');
        };
        set_config('enabled', 0, 'local_pluginiaconnect');
        $this->setUser($ana);
        $this->assertTrue($link($ana));
        $this->setUser($ben);
        $this->assertFalse($link($ben));

        // The clean-up task then marks them, and the lists stay the same.
        $this->assertSame(1, connections::count(null, null));
        token_service::cleanup_expired();
        $this->assertSame(1, connections::count(null, null));
        $this->assertSame([$future], array_column(connections::search(null, null), 'id'));
        $this->assertEquals(0, $DB->get_field('local_pluginiaconnect_grant', 'status', ['id' => $past]));
        $this->assertSame('system', $DB->get_field('local_pluginiaconnect_grant', 'revokedby', ['id' => $atlimit]));
    }

    /**
     * A connection whose keys all ran out is over, although its date has not come: the assistant can neither call
     * with it nor renew it. It is not listed as active and the clean-up task closes it as it closes the ones past
     * their date. A connection that can still be used or renewed, or that has a change waiting for the approval of
     * the user, is left alone.
     */
    public function test_connections_without_a_usable_key_are_not_active(): void {
        global $DB;
        $ana = $this->getDataGenerator()->create_user();
        $client = integration_records::client();
        $now = time();
        $token = 'local_pluginiaconnect_token';
        $make = static function (?int $access, ?int $refresh) use ($DB, $ana, $client, $token): int {
            $grantid = integration_records::grant((int) $ana->id, $client);
            foreach (['access' => $access, 'refresh' => $refresh] as $type => $expires) {
                if ($expires === null) {
                    $DB->delete_records($token, ['grantid' => $grantid, 'type' => $type]);
                } else {
                    $DB->set_field($token, 'timeexpires', $expires, ['grantid' => $grantid, 'type' => $type]);
                }
            }
            return $grantid;
        };
        // Usable: fresh; access token run out but renewable; access token alone and alive.
        $fresh = $make($now + HOURSECS, $now + 30 * DAYSECS);
        $renewable = $make($now - HOURSECS, $now + DAYSECS);
        $accessonly = $make($now + 600, null);
        // Not usable: both run out (the cut is the very second, as in the token endpoint); the refresh token already
        // exchanged and nothing newer; everything revoked; no token left (the clean-up removed them).
        $idle = $make($now - 31 * DAYSECS, $now);
        $exchanged = $make($now - HOURSECS, $now + DAYSECS);
        $DB->set_field($token, 'timeused', $now - HOURSECS, ['grantid' => $exchanged, 'type' => 'refresh']);
        $revoked = $make($now + HOURSECS, $now + DAYSECS);
        $DB->set_field($token, 'timerevoked', $now - 60, ['grantid' => $revoked]);
        $empty = $make(null, null);
        // No key left, but a change waits for the approval of the user in the site: it stays until that is over.
        // A change that waits for a confirmation of the assistant does not keep a connection: confirming needs a key.
        $waiting = $make($now - HOURSECS, null);
        $approval = integration_records::action((int) $ana->id, $waiting, 'pending', $now + 600);
        $DB->set_field('local_pluginiaconnect_action', 'mode', 'approval', ['id' => $approval]);
        $confirming = $make($now - HOURSECS, null);
        integration_records::action((int) $ana->id, $confirming, 'pending', $now + 600);
        $before = $DB->get_records('local_pluginiaconnect_grant', null, 'id');

        $active = [$fresh, $renewable, $accessonly, $waiting];
        $this->assertEqualsCanonicalizing($active, array_column(connections::for_user((int) $ana->id, $now), 'id'));
        $this->assertSame(4, connections::count(null, $client, $now));
        $this->assertSame([$client], array_keys(connections::clients_in_use($now)));
        $this->assertNull(connections::get($idle, $now));
        $this->assertNotNull(connections::get($renewable, $now));
        // One second earlier the refresh token of the idle one was still good.
        $this->assertNotNull(connections::get($idle, $now - 1));
        // When the last access token runs out, and when the wait for the approval is over, those two end as well.
        $this->assertNull(connections::get($accessonly, $now + 600));
        $this->assertNotNull(connections::get($waiting, $now + 600));
        $this->assertNull(connections::get($waiting, $now + 601));
        // Reading changes nothing.
        $this->assertEquals($before, $DB->get_records('local_pluginiaconnect_grant', null, 'id'));

        // The clean-up task closes the ones that cannot be used, as expired (by the system), and only those. It waits
        // a minute after the last key ran out (a renewal may be on its way): the idle one is past that.
        $DB->set_field($token, 'timeexpires', $now - token_service::CLOSE_MARGIN - 1, ['grantid' => $idle, 'type' => 'refresh']);
        $sink = $this->redirectEvents();
        token_service::cleanup_expired();
        $closed = [];
        foreach ($sink->get_events() as $event) {
            if ($event instanceof \local_pluginiaconnect\event\connection_revoked) {
                $closed[] = (int) $event->objectid;
                $this->assertSame('system', $event->other['revokedby']);
            }
        }
        $sink->close();
        $this->assertEqualsCanonicalizing([$idle, $exchanged, $revoked, $empty, $confirming], $closed);
        foreach ([$idle, $exchanged, $revoked, $empty, $confirming] as $grantid) {
            $grant = $DB->get_record('local_pluginiaconnect_grant', ['id' => $grantid], '*', MUST_EXIST);
            $this->assertEquals(0, $grant->status);
            $this->assertSame('system', $grant->revokedby);
            $this->assertGreaterThanOrEqual($now, (int) $grant->timerevoked);
        }
        foreach ($active as $grantid) {
            $this->assertEquals(1, $DB->get_field('local_pluginiaconnect_grant', 'status', ['id' => $grantid]));
        }
        $this->assertEqualsCanonicalizing($active, array_column(connections::for_user((int) $ana->id), 'id'));
        $this->assertSame(4, connections::count((int) $ana->id, null));
        // A second run closes nothing else.
        $sink = $this->redirectEvents();
        token_service::cleanup_expired();
        $this->assertCount(0, array_filter(
            $sink->get_events(),
            static fn($event): bool => $event instanceof \local_pluginiaconnect\event\connection_revoked
        ));
        $sink->close();
    }

    /**
     * Disconnecting everything of a user or of an application reports the active connections it closed,
     * the number the confirmation page announced, and also closes the ones already past their date.
     */
    public function test_revoking_all_reports_the_active_connections(): void {
        global $DB;
        $generator = $this->getDataGenerator();
        $ana = $generator->create_user();
        $ben = $generator->create_user();
        $client = integration_records::client();
        $live = integration_records::grant($ana->id, $client);
        $stale = integration_records::grant($ana->id, $client);
        $DB->set_field('local_pluginiaconnect_grant', 'timeabsoluteexpiry', time() - 10, ['id' => $stale]);
        $benlive = integration_records::grant($ben->id, $client);
        $benstale = integration_records::grant($ben->id, $client);
        $DB->set_field('local_pluginiaconnect_grant', 'timeabsoluteexpiry', time() - 10, ['id' => $benstale]);

        $this->assertSame(1, connections::count((int) $ana->id, null));
        $this->assertSame(1, connections::revoke_user((int) $ana->id));
        foreach ([$live, $stale] as $grantid) {
            $this->assertEquals(0, $DB->get_field('local_pluginiaconnect_grant', 'status', ['id' => $grantid]));
        }
        $this->assertSame(0, connections::revoke_user((int) $ana->id));

        $this->assertSame(1, connections::count(null, $client));
        $this->assertSame(1, connections::revoke_client($client));
        foreach ([$benlive, $benstale] as $grantid) {
            $this->assertEquals(0, $DB->get_field('local_pluginiaconnect_grant', 'status', ['id' => $grantid]));
        }
    }

    /**
     * The page that asks an administrator to confirm reads one active connection with its names; a
     * connection that was closed or is past its date is not found, so nothing is offered for it.
     */
    public function test_one_connection_for_the_confirmation(): void {
        global $DB;
        $ana = $this->getDataGenerator()->create_user(['firstname' => 'Ana', 'lastname' => 'Pérez']);
        $client = integration_records::client();
        $live = integration_records::grant($ana->id, $client);
        $closed = integration_records::grant($ana->id, $client);
        token_service::revoke_grant($closed, 'user');
        $stale = integration_records::grant($ana->id, $client);
        $DB->set_field('local_pluginiaconnect_grant', 'timeabsoluteexpiry', time() - 10, ['id' => $stale]);

        $row = connections::get($live);
        $this->assertSame($live, $row['id']);
        $this->assertSame('Ana Pérez', $row['userfullname']);
        $this->assertSame('Test assistant', $row['clientname']);
        $this->assertNull(connections::get($closed));
        $this->assertNull(connections::get($stale));
        $this->assertNull(connections::get(987654));
        $this->assertNull(connections::get($live, time() + 365 * DAYSECS));
    }

    /**
     * "Actions by profile" says, under each heading, how many actions the section has and how many are in
     * use, and keeps every cell of both sections in the form.
     */
    public function test_tools_form_counts_each_section(): void {
        global $PAGE;
        $this->setAdminUser();
        $PAGE->set_url('/local/pluginiaconnect/admin/tools.php');
        $rows = tools_matrix::rows();
        $url = new \moodle_url('/local/pluginiaconnect/admin/tools.php');
        $form = new \local_pluginiaconnect\form\tools_form($url, ['rows' => $rows]);
        $html = $form->render();
        foreach ([false, true] as $write) {
            $section = array_filter($rows, static fn(array $row): bool => $row['write'] === $write);
            $this->assertNotEmpty($section);
            $this->assertStringContainsString(get_string('tools_section_count', 'local_pluginiaconnect', (object) [
                'total' => count($section),
                'on' => count(array_filter($section, static fn(array $row): bool => in_array(true, $row['cells'], true))),
            ]), $html);
        }
        $cells = 0;
        foreach ($rows as $row) {
            $cells += count($row['cells']);
        }
        $this->assertSame($cells, preg_match_all('/<input[^>]*type="checkbox"[^>]*name="cell_[a-z0-9_]+"/', $html));
    }

    /**
     * Administrator list: filters, paging and the three ways of revoking.
     */
    public function test_admin_connections(): void {
        global $DB;
        $generator = $this->getDataGenerator();
        $ana = $generator->create_user();
        $ben = $generator->create_user();
        $clienta = integration_records::client();
        $clientb = integration_records::client();
        $a1 = integration_records::grant($ana->id, $clienta);
        $a2 = integration_records::grant($ana->id, $clientb);
        $b1 = integration_records::grant($ben->id, $clienta);
        $b2 = integration_records::grant($ben->id, $clientb);

        $this->assertSame(4, connections::count(null, null));
        $this->assertSame(2, connections::count((int) $ana->id, null));
        $this->assertSame(2, connections::count(null, $clienta));
        $this->assertSame(1, connections::count((int) $ben->id, $clientb));
        $this->assertCount(3, connections::search(null, null, 1, 3));
        $this->assertSame([$b2], array_column(connections::search((int) $ben->id, $clientb), 'id'));
        $this->assertEqualsCanonicalizing([$clienta, $clientb], array_keys(connections::clients_in_use()));

        $this->assertTrue(connections::revoke_one($a1));
        $this->assertFalse(connections::revoke_one(987654));
        $this->assertSame('admin', $DB->get_field('local_pluginiaconnect_grant', 'revokedby', ['id' => $a1]));
        $this->assertSame(1, connections::revoke_user((int) $ana->id));
        $this->assertEquals(0, $DB->get_field('local_pluginiaconnect_grant', 'status', ['id' => $a2]));
        $this->assertSame(1, connections::revoke_client($clienta));
        $this->assertEquals(0, $DB->get_field('local_pluginiaconnect_grant', 'status', ['id' => $b1]));
        $this->assertSame([$b2], array_column(connections::search(null, null), 'id'));
        $this->assertSame([$clientb], array_keys(connections::clients_in_use()));
        $this->assertSame(0, $DB->count_records_select(
            'local_pluginiaconnect_token',
            'grantid <> :keep AND timerevoked IS NULL',
            ['keep' => $b2]
        ));
    }

    /**
     * Audit report: filters, counting, summary of refusals, the user's own list and the export.
     */
    public function test_audit_report(): void {
        global $DB;
        $generator = $this->getDataGenerator();
        $ana = $generator->create_user(['firstname' => 'Ana', 'lastname' => 'Pérez']);
        $ben = $generator->create_user();
        $course = $generator->create_course(['fullname' => 'History & Art 101']);
        $grant = integration_records::grant($ana->id);
        $now = time();

        $ok = integration_records::audit($ana->id, $grant, $now - 10);
        $denied = integration_records::audit($ana->id, $grant, $now - 20);
        $DB->update_record('local_pluginiaconnect_audit', (object) [
            'id' => $denied, 'outcome' => 'denied', 'reason' => 'permission_denied', 'tool' => 'get_my_grades',
            'courseid' => $course->id,
        ]);
        $limited = integration_records::audit($ben->id, $grant, $now - 30);
        $DB->update_record('local_pluginiaconnect_audit', (object) [
            'id' => $limited, 'outcome' => 'rate_limited', 'reason' => 'rate_limited',
        ]);
        $old = integration_records::audit($ana->id, $grant, $now - 5 * DAYSECS);

        $ids = static function (array $filters): array {
            $found = [];
            $recordset = report::rows($filters);
            foreach ($recordset as $record) {
                $found[] = (int) $record->id;
            }
            $recordset->close();
            return $found;
        };
        $this->assertSame([$ok, $denied, $limited, $old], $ids([]), 'Newest first');
        $this->assertSame(4, report::count([]));
        $this->assertSame([$ok, $denied, $old], $ids(['userid' => (int) $ana->id]));
        $this->assertSame([$denied], $ids(['tool' => 'get_my_grades']));
        $this->assertSame([$denied], $ids(['courseid' => (int) $course->id]));
        $this->assertSame([$limited], $ids(['outcome' => 'rate_limited']));
        $this->assertSame([$ok, $denied], $ids(['userid' => (int) $ana->id, 'timefrom' => $now - DAYSECS]));
        $this->assertSame([$old], $ids(['timeto' => $now - DAYSECS]));
        $this->assertSame(1, report::count(['outcome' => 'denied', 'userid' => (int) $ana->id]));

        $this->assertSame([
            ['outcome' => 'denied', 'reason' => 'permission_denied', 'total' => 1],
            ['outcome' => 'rate_limited', 'reason' => 'rate_limited', 'total' => 1],
        ], report::summary([]));
        $this->assertSame([], report::summary(['outcome' => 'ok']));

        $this->assertEqualsCanonicalizing(['list_my_courses', 'get_my_grades'], array_keys(report::tools_seen()));
        $this->assertEqualsCanonicalizing(['ok', 'denied', 'rate_limited'], array_keys(report::outcomes_seen()));

        // Filter cleaning drops anything that is not a plain value.
        $this->assertSame([], report::clean_filters([
            'userid' => -3, 'courseid' => 'abc', 'tool' => "x' OR 1=1 --", 'outcome' => '<script>', 'timefrom' => 0,
            'unknown' => 5,
        ]));
        $this->assertSame(
            ['userid' => 7, 'timeto' => 99, 'tool' => 'list_my_courses', 'outcome' => 'ok'],
            report::clean_filters(['userid' => '7', 'timeto' => 99, 'tool' => 'list_my_courses', 'outcome' => 'ok'])
        );

        // The user's own list never includes other users' calls and shows display values only.
        $own = report::recent_for_user((int) $ana->id);
        $this->assertSame([$ok, $denied, $old], array_column($own, 'id'));
        $this->assertSame('History & Art 101', $own[1]['course']);
        $this->assertTrue($own[1]['refused']);
        $this->assertSame('Ana Pérez', $own[0]['user']);

        // Neither the display rows nor the export carry the hash of the arguments.
        $hash = hash('sha256', '{}');
        $this->assertStringNotContainsString($hash, json_encode($own));
        $columns = report::export_columns();
        $this->assertArrayNotHasKey('argshash', $columns);
        $recordset = report::rows(['tool' => 'get_my_grades']);
        $exported = report::export_row($recordset->current());
        $recordset->close();
        $this->assertSame(array_keys($columns), array_keys($exported));
        $this->assertNotContains($hash, $exported);
        $this->assertSame('denied', $exported['outcome']);
        $this->assertSame((string) $course->id, $exported['courseid']);
    }

    /**
     * The own list is capped and a spreadsheet cannot be made to run a formula from the export.
     */
    public function test_audit_limits_and_csv_safety(): void {
        global $DB;
        $user = $this->getDataGenerator()->create_user(['firstname' => '=HYPERLINK("http://evil")', 'lastname' => 'X']);
        $grant = integration_records::grant($user->id);
        for ($i = 0; $i < report::OWN_LIMIT + 5; $i++) {
            integration_records::audit($user->id, $grant, time() - $i);
        }
        $this->assertCount(report::OWN_LIMIT, report::recent_for_user((int) $user->id));

        $recordset = report::rows(['userid' => (int) $user->id], 0, 1);
        $row = report::export_row($recordset->current());
        $recordset->close();
        $this->assertStringStartsWith("'=", $row['user']);

        // A deleted user and a removed client still give a readable row.
        $DB->delete_records('user', ['id' => $user->id]);
        $recordset = report::rows(['userid' => (int) $user->id], 0, 1);
        $described = report::describe($recordset->current());
        $recordset->close();
        $this->assertStringContainsString((string) $user->id, $described['user']);
        $this->assertStringNotContainsString('[[', $described['user']);
        $this->assertStringNotContainsString('[[', $described['client']);
    }

    /**
     * Tool matrix: switching cells off works at once; nothing a form sends can widen the catalogue.
     */
    public function test_tools_matrix(): void {
        tool_registry::set_test_tools(['write_probe' => \local_pluginiaconnect_write_probe::class]);
        $rows = array_column(tools_matrix::rows(), null, 'name');

        $this->assertSame(['student', 'teacher', 'manager', 'admin'], array_keys($rows['list_my_courses']['cells']));
        $this->assertTrue($rows['list_my_courses']['cells']['student']);
        $this->assertFalse($rows['list_my_courses']['write']);
        $probe = $rows['write_probe'];
        $this->assertSame(['teacher', 'manager', 'admin'], array_keys($probe['cells']), 'No cell below the minimum profile');
        $this->assertFalse($probe['cells']['teacher'], 'Write tools are off until an administrator switches them on');
        $this->assertSame(tool_requirement::APPROVAL_CONFIRM, $probe['minapproval']);
        $this->assertSame(['confirm', 'approval'], $probe['modes'], 'The mode below the minimum is not offered');

        // Build a submission equal to the current state, then change three things.
        $cells = [];
        foreach ($rows as $name => $row) {
            $cells[$name] = $row['cells'];
        }
        $this->assertSame(0, tools_matrix::save($cells, ['write_probe' => 'confirm']));

        $cells['list_my_courses']['student'] = false;
        $cells['write_probe']['teacher'] = true;
        // Attempts to widen: a cell below the minimum profile, an unknown tool, a weaker approval mode.
        $cells['write_probe']['student'] = true;
        $cells['run_sql'] = ['admin' => true];
        $this->assertSame(2, tools_matrix::save($cells, ['write_probe' => 'none', 'run_sql' => 'none']));

        $this->assertFalse(site_policy::is_tool_enabled('list_my_courses', 'student'));
        $this->assertTrue(site_policy::is_tool_enabled('list_my_courses', 'teacher'));
        $this->assertTrue(site_policy::is_tool_enabled('write_probe', 'teacher'));
        $this->assertFalse(get_config('local_pluginiaconnect', 'tool_write_probe_student'));
        $this->assertFalse(get_config('local_pluginiaconnect', 'tool_run_sql_admin'));
        $this->assertFalse(get_config('local_pluginiaconnect', 'approval_run_sql'));
        $this->assertSame(tool_requirement::APPROVAL_CONFIRM, site_policy::approval_mode('write_probe', null));

        // Tightening is accepted and survives a later attempt to go back below it by direct configuration.
        $this->assertSame(1, tools_matrix::save($cells, ['write_probe' => 'approval']));
        $this->assertSame(tool_requirement::APPROVAL_APPROVAL, site_policy::approval_mode('write_probe', null));
        set_config('approval_write_probe', 'none', 'local_pluginiaconnect');
        $this->assertSame(tool_requirement::APPROVAL_CONFIRM, site_policy::approval_mode('write_probe', null));
        $this->assertSame('confirm', array_column(tools_matrix::rows(), null, 'name')['write_probe']['approval']);
        $this->assertSame(['none', 'confirm', 'approval'], tools_matrix::allowed_modes('none'));
        $this->assertSame([], tools_matrix::allowed_modes('bogus'));
    }

    /**
     * "See what changes before saving" (0.6.0): the comparison lists exactly what saving would write, in the three
     * groups the page shows, and writes nothing. Saving afterwards changes that and nothing else.
     */
    public function test_tools_matrix_comparison_changes_nothing_and_matches_what_is_saved(): void {
        global $DB, $PAGE;
        $this->setAdminUser();
        tool_registry::set_test_tools(['write_probe' => \local_pluginiaconnect_write_probe::class]);
        $component = 'local_pluginiaconnect';
        $stored = static fn(): array => $DB->get_records_menu('config_plugins', ['plugin' => $component], 'name', 'name, value');

        // What is saved compared with itself: no change, and the same fingerprint every time.
        [$cells, $approvals] = tools_matrix::overlay();
        $this->assertSame(['cells' => [], 'approvals' => []], tools_matrix::diff($cells, $approvals));
        $basis = tools_matrix::fingerprint();
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $basis);
        $this->assertSame($basis, tools_matrix::fingerprint());
        $this->assertSame('confirm', $approvals['write_probe']);
        $this->assertArrayNotHasKey('list_my_courses', $approvals);

        // Four choices: one action off for a profile, one on for two profiles, one extra step tightened.
        $cells['list_my_courses']['student'] = false;
        $cells['write_probe']['teacher'] = true;
        $cells['write_probe']['manager'] = true;
        $approvals['write_probe'] = 'approval';
        // And what the catalogue does not allow: it is in neither the comparison nor what is saved.
        $cells['write_probe']['student'] = true;
        $cells['run_sql'] = ['admin' => true];
        $approvals['run_sql'] = 'none';
        $before = $stored();
        $diff = tools_matrix::diff($cells, $approvals);
        $this->assertEqualsCanonicalizing([
            ['tool' => 'list_my_courses', 'profile' => 'student', 'enabled' => false],
            ['tool' => 'write_probe', 'profile' => 'teacher', 'enabled' => true],
            ['tool' => 'write_probe', 'profile' => 'manager', 'enabled' => true],
        ], $diff['cells']);
        $this->assertSame([['tool' => 'write_probe', 'from' => 'confirm', 'to' => 'approval']], $diff['approvals']);
        // A weaker extra step than the action requires is not a change.
        $this->assertSame([], tools_matrix::diff($cells, ['write_probe' => 'none'] + $approvals)['approvals']);
        // Comparing wrote nothing.
        $this->assertSame($before, $stored());
        $this->assertSame($basis, tools_matrix::fingerprint());
        $this->assertTrue(site_policy::is_tool_enabled('list_my_courses', 'student'));

        // The review page carries only the changes; put back on what is saved they give the same comparison.
        $changes = tools_matrix::changes($diff);
        $this->assertSame([
            'cells' => ['list_my_courses' => ['student' => 0], 'write_probe' => ['teacher' => 1, 'manager' => 1]],
            'approvals' => ['write_probe' => 'approval'],
        ], $changes);
        [$again, $againapprovals] = tools_matrix::overlay(json_decode(json_encode($changes), true));
        $this->assertEquals($diff, tools_matrix::diff($again, $againapprovals));
        // Whatever else a request carries is dropped.
        [$odd, $oddapprovals] = tools_matrix::overlay([
            'cells' => ['run_sql' => ['admin' => 1], 'write_probe' => ['student' => 1, 'teacher' => ['x']], 'x' => 'y'],
            'approvals' => ['list_my_courses' => 'none', 'run_sql' => 'none', 'write_probe' => ['approval']],
            'other' => 1,
        ]);
        $this->assertSame(['cells' => [], 'approvals' => []], tools_matrix::diff($odd, $oddapprovals));
        $this->assertSame(tools_matrix::overlay(), tools_matrix::overlay(['cells' => 'x', 'approvals' => 5]));

        // The page: three groups, one line for each action, the two buttons, the changes and the fingerprint.
        $PAGE->set_url('/local/pluginiaconnect/admin/tools.php');
        $output = $PAGE->get_renderer('core');
        $url = new \moodle_url('/local/pluginiaconnect/admin/tools.php');
        $data = (new \local_pluginiaconnect\output\tools_review($diff, $url))->export_for_template($output);
        $this->assertSame(get_string('tools_review_intro', $component, 4), $data['intro']);
        $this->assertFalse($data['stale']);
        $this->assertCount(1, $data['on']);
        $this->assertSame('write_probe', $data['on'][0]['name']);
        $this->assertTrue($data['on'][0]['write']);
        $this->assertSame('For: Teacher, Manager', $data['on'][0]['profiles']);
        $this->assertSame(get_string('tools_review_on', $component, 1), $data['onheading']);
        $this->assertCount(1, $data['off']);
        $this->assertSame('For: Student', $data['off'][0]['profiles']);
        $this->assertFalse($data['off'][0]['write']);
        $this->assertSame('From "Confirmation in two steps" to "Approval on this site".', $data['approvals'][0]['change']);
        $this->assertSame($changes, json_decode($data['changes'], true));
        $this->assertSame($basis, $data['basis']);
        $html = $output->render_from_template('local_pluginiaconnect/tools_review', $data);
        $this->assertStringContainsString('name="review" value="apply"', $html);
        $this->assertStringContainsString('name="review" value="edit"', $html);
        $this->assertStringContainsString('name="basis" value="' . $basis . '"', $html);
        $this->assertStringContainsString(s($data['changes']), $html);
        $this->assertStringContainsString('Nothing has been saved yet', $html);
        $this->assertStringNotContainsString('alert-warning', $html);
        $this->assertStringNotContainsString('[[', $html);
        $stale = (new \local_pluginiaconnect\output\tools_review($diff, $url, true))->export_for_template($output);
        $this->assertStringContainsString(
            get_string('tools_review_stale', $component),
            $output->render_from_template('local_pluginiaconnect/tools_review', $stale)
        );
        $this->assertSame($before, $stored());

        // The form offers the comparison next to "Save changes", and shows choices that came back unsaved.
        $form = new \local_pluginiaconnect\form\tools_form(
            $url,
            ['rows' => tools_matrix::rows(), 'draft' => [$again, $againapprovals]]
        );
        $rendered = $form->render();
        $this->assertMatchesRegularExpression('/<input[^>]*name="submitbutton"[^>]*value="Save changes"/', $rendered);
        $this->assertMatchesRegularExpression(
            '/<input[^>]*name="comparebutton"[^>]*value="' . preg_quote(get_string('tools_compare', $component), '/') . '"/',
            $rendered
        );
        $this->assertLessThan(strpos($rendered, 'name="comparebutton"'), strpos($rendered, 'name="submitbutton"'));
        $checked = static function (string $html, string $cell): bool {
            preg_match('/<input[^>]*type="checkbox"[^>]*name="' . $cell . '"[^>]*>/', $html, $match);
            return str_contains($match[0] ?? '', 'checked');
        };
        $this->assertTrue($checked($rendered, 'cell_write_probe_teacher'));
        $this->assertFalse($checked($rendered, 'cell_write_probe_admin'));
        $this->assertFalse($checked($rendered, 'cell_list_my_courses_student'));
        $this->assertTrue($checked($rendered, 'cell_list_my_courses_teacher'));
        $plain = (new \local_pluginiaconnect\form\tools_form($url, ['rows' => tools_matrix::rows()]))->render();
        $this->assertFalse($checked($plain, 'cell_write_probe_teacher'));
        $this->assertTrue($checked($plain, 'cell_list_my_courses_student'));
        $this->assertSame($before, $stored());

        // Saving writes what the comparison listed: the same number, and then nothing is left to change.
        $this->assertSame(4, tools_matrix::save($again, $againapprovals));
        $this->assertFalse(site_policy::is_tool_enabled('list_my_courses', 'student'));
        $this->assertTrue(site_policy::is_tool_enabled('write_probe', 'manager'));
        $this->assertFalse(site_policy::is_tool_enabled('write_probe', 'admin'));
        $this->assertSame(tool_requirement::APPROVAL_APPROVAL, site_policy::approval_mode('write_probe', null));
        $this->assertNotSame($basis, tools_matrix::fingerprint());
        $this->assertSame(['cells' => [], 'approvals' => []], tools_matrix::diff($again, $againapprovals));
        $this->assertEqualsCanonicalizing(
            ['tool_list_my_courses_student', 'tool_write_probe_teacher', 'tool_write_probe_manager', 'approval_write_probe'],
            array_keys(array_diff_assoc($stored(), $before))
        );
    }

    /**
     * The two buttons of the review page. "Apply these changes" saves what the page showed, and only while what is
     * saved is still what it was compared with; otherwise nothing is saved and the comparison is shown again. "Go
     * back and edit" saves nothing and brings the choices back to the form.
     */
    public function test_tools_matrix_review_buttons(): void {
        global $DB, $PAGE;
        $this->setAdminUser();
        tool_registry::set_test_tools(['write_probe' => \local_pluginiaconnect_write_probe::class]);
        $component = 'local_pluginiaconnect';
        $stored = static fn(): array => $DB->get_records_menu('config_plugins', ['plugin' => $component], 'name', 'name, value');
        $before = $stored();
        [$cells, $approvals] = tools_matrix::overlay();
        $cells['list_my_courses']['student'] = false;
        $cells['write_probe']['teacher'] = true;
        $approvals['write_probe'] = 'approval';
        $diff = tools_matrix::diff($cells, $approvals);

        // What the review page sends: the changes, the fingerprint it compared with and the session key.
        $PAGE->set_url('/local/pluginiaconnect/admin/tools.php');
        $output = $PAGE->get_renderer('core');
        $url = new \moodle_url('/local/pluginiaconnect/admin/tools.php');
        $data = (new \local_pluginiaconnect\output\tools_review($diff, $url))->export_for_template($output);
        $html = $output->render_from_template('local_pluginiaconnect/tools_review', $data);
        $this->assertSame(1, substr_count($html, '<form method="post"'));
        $this->assertSame(1, substr_count($html, 'name="sesskey" value="' . sesskey() . '"'));
        $changes = (string) $data['changes'];
        $basis = (string) $data['basis'];

        // Go back and edit: nothing saved, the choices on top of what is saved, whatever the fingerprint.
        foreach ([$basis, '', 'x'] as $sent) {
            $result = tools_matrix::review_action('edit', $changes, $sent);
            $this->assertSame(tools_matrix::REVIEW_EDIT, $result['outcome']);
            $this->assertSame(0, $result['changed']);
            $this->assertSame([$cells, $approvals], [$result['cells'], $result['approvals']]);
            $this->assertSame($before, $stored());
        }

        // Apply without the fingerprint, or with one that is not the one of what is saved: nothing saved.
        foreach (['', 'x', str_repeat('0', 64), substr($basis, 1)] as $sent) {
            $result = tools_matrix::review_action('apply', $changes, $sent);
            $this->assertSame(tools_matrix::REVIEW_STALE, $result['outcome'], $sent);
            $this->assertSame(0, $result['changed']);
            $this->assertSame($before, $stored());
        }
        // Somebody else saved in the meantime, the very action this review switches on and another one: the
        // fingerprint of the page is no longer good, nothing of it is saved and the comparison is made again
        // against what is saved now, so it has one change less.
        set_config('tool_write_probe_teacher', 1, $component);
        set_config('tool_get_my_grades_student', 0, $component);
        $between = $stored();
        $result = tools_matrix::review_action('apply', $changes, $basis);
        $this->assertSame(tools_matrix::REVIEW_STALE, $result['outcome']);
        $this->assertSame($between, $stored());
        $again = tools_matrix::diff($result['cells'], $result['approvals']);
        $this->assertSame([['tool' => 'list_my_courses', 'profile' => 'student', 'enabled' => false]], $again['cells']);
        $this->assertSame([['tool' => 'write_probe', 'from' => 'confirm', 'to' => 'approval']], $again['approvals']);
        // What the other administrator switched off stays off: the review only carries its own changes.
        $this->assertFalse($result['cells']['get_my_grades']['student']);

        // Applied from the comparison shown again: exactly those two settings are written.
        $result = tools_matrix::review_action('apply', json_encode(tools_matrix::changes($again)), tools_matrix::fingerprint());
        $this->assertSame(tools_matrix::REVIEW_SAVED, $result['outcome']);
        $this->assertSame(2, $result['changed']);
        $this->assertEqualsCanonicalizing(
            ['tool_list_my_courses_student', 'approval_write_probe'],
            array_keys(array_diff_assoc($stored(), $between))
        );
        $this->assertFalse(site_policy::is_tool_enabled('list_my_courses', 'student'));
        $this->assertFalse(site_policy::is_tool_enabled('get_my_grades', 'student'));
        $this->assertSame(tool_requirement::APPROVAL_APPROVAL, site_policy::approval_mode('write_probe', null));
        // The same request sent twice (back in the browser): its fingerprint is of the state before, nothing more.
        $saved = $stored();
        $this->assertSame(tools_matrix::REVIEW_STALE, tools_matrix::review_action('apply', $changes, $basis)['outcome']);
        $this->assertSame($saved, $stored());

        // Changes that are not the JSON of a list, or that name what does not exist: nothing to save.
        foreach (['', 'not json', '"text"', '5', '{"cells":"x","approvals":5}', '{"cells":{"run_sql":{"admin":1}}}'] as $odd) {
            $result = tools_matrix::review_action('apply', $odd, tools_matrix::fingerprint());
            $this->assertSame(tools_matrix::REVIEW_SAVED, $result['outcome'], $odd);
            $this->assertSame(0, $result['changed'], $odd);
            $this->assertSame($saved, $stored());
        }
    }

    /**
     * Saving the matrix refreshes cached eligibility, because tools decide which scopes a consent can grant.
     */
    public function test_tools_matrix_purges_caches(): void {
        $cache = \cache::make('local_pluginiaconnect', 'eligibility');
        $cache->set('u12345', 'student');
        $cells = [];
        foreach (tools_matrix::rows() as $row) {
            $cells[$row['name']] = $row['cells'];
        }
        tools_matrix::save($cells, []);
        $this->assertSame('student', $cache->get('u12345'), 'Nothing changed: nothing purged');
        $cells['get_my_grades']['student'] = false;
        tools_matrix::save($cells, []);
        $this->assertFalse($cache->get('u12345'));
    }

    /**
     * Every administrator page is registered with the capability the specification gives it.
     */
    public function test_admin_pages_require_their_capability(): void {
        $this->setAdminUser();
        $root = admin_get_root(true, true);
        $expected = [
            'local_pluginiaconnect_tools' => 'moodle/site:config',
            'local_pluginiaconnect_register' => 'moodle/site:config',
            'local_pluginiaconnect_health' => 'moodle/site:config',
            'local_pluginiaconnect_connections' => 'local/pluginiaconnect:manageconnections',
            'local_pluginiaconnect_audit' => 'local/pluginiaconnect:viewaudit',
        ];
        foreach ($expected as $name => $capability) {
            $page = $root->locate($name);
            $this->assertInstanceOf(\admin_externalpage::class, $page, $name);
            $this->assertSame([$capability], $page->req_capability, $name);
        }

        // A manager reads the audit report but cannot manage connections or reach the settings.
        $manager = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->role_assign('manager', $manager->id);
        $this->setUser($manager);
        $root = admin_get_root(true, true);
        $this->assertTrue($root->locate('local_pluginiaconnect_audit')->check_access());
        $this->assertFalse($root->locate('local_pluginiaconnect_connections')->check_access());
        $this->assertNull($root->locate('local_pluginiaconnect_tools'));
        $this->assertNull($root->locate('local_pluginiaconnect_register'));

        // A student sees none of them.
        $this->setUser($this->getDataGenerator()->create_user());
        $root = admin_get_root(true, true);
        $this->assertFalse($root->locate('local_pluginiaconnect_audit')->check_access());
    }

    /**
     * A new connection sends one notification to its owner, which they can switch off.
     */
    public function test_new_connection_notification(): void {
        $user = $this->getDataGenerator()->create_user();
        $clientid = integration_records::client();
        $grantid = integration_records::grant($user->id, $clientid);
        $this->preventResetByRollback();
        $sink = $this->redirectMessages();

        token_service::notify('connection_granted', $grantid, (int) $user->id, [
            'clientid' => $clientid, 'profile' => 'teacher', 'scopes' => 'profile courses.read',
        ]);
        $messages = $sink->get_messages();
        $this->assertCount(1, $messages);
        $message = reset($messages);
        $this->assertSame('local_pluginiaconnect', $message->component);
        $this->assertSame('connectioncreated', $message->eventtype);
        $this->assertEquals($user->id, $message->useridto);
        $this->assertSame(get_string('message_connectioncreated_subject', 'local_pluginiaconnect'), $message->subject);
        $this->assertStringContainsString('/local/pluginiaconnect/connections.php', $message->fullmessage);
        $this->assertStringContainsString('teacher', $message->fullmessage);
        $this->assertStringNotContainsString('courses.read', $message->fullmessage, 'Scopes are not part of the message');
        $sink->clear();

        // The provider exists, so it shows in the notification preferences of the user.
        $providers = [];
        foreach (message_get_providers_for_user($user->id) as $provider) {
            if ($provider->component === 'local_pluginiaconnect') {
                $providers[] = $provider->name;
            }
        }
        $this->assertContains('connectioncreated', $providers);

        // An event about a user who no longer exists sends nothing and does not fail.
        token_service::notify('connection_granted', $grantid, 987654, [
            'clientid' => $clientid, 'profile' => 'teacher', 'scopes' => 'profile',
        ]);
        $this->assertCount(0, $sink->get_messages());
        $sink->close();
    }

    /**
     * The preferences link appears for the user themselves while the connector is on or they still have a connection.
     */
    public function test_preferences_link(): void {
        global $CFG, $PAGE;
        require_once($CFG->dirroot . '/local/pluginiaconnect/lib.php');
        $user = $this->getDataGenerator()->create_user();
        $other = $this->getDataGenerator()->create_user();
        $course = get_site();
        $call = static function (\stdClass $whose) use ($course): bool {
            $node = \navigation_node::create('Account', null, \navigation_node::TYPE_CONTAINER);
            local_pluginiaconnect_extend_navigation_user_settings(
                $node,
                $whose,
                \context_user::instance($whose->id),
                $course,
                \context_course::instance($course->id)
            );
            return (bool) $node->get('local_pluginiaconnect_connections');
        };

        $this->setUser($user);
        $this->assertFalse($call($user), 'Connector off and no connection');
        set_config('enabled', 1, 'local_pluginiaconnect');
        $this->assertTrue($call($user));
        $this->assertFalse($call($other), 'Never on the preferences of another user');
        set_config('enabled', 0, 'local_pluginiaconnect');
        integration_records::grant($user->id);
        $this->assertTrue($call($user), 'A user with a connection can always reach the page to remove it');
        $this->setGuestUser();
        $this->assertFalse($call(guest_user()));
    }
}
