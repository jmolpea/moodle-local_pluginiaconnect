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

use local_pluginiaconnect\local\http\request;
use local_pluginiaconnect\local\mcp\call_pipeline;
use local_pluginiaconnect\local\mcp\server;
use local_pluginiaconnect\local\mcp\tool_registry;
use local_pluginiaconnect\local\oauth\authorization_request;
use local_pluginiaconnect\local\oauth\code_service;
use local_pluginiaconnect\local\oauth\metadata_endpoint;
use local_pluginiaconnect\local\oauth\oauth_exception;
use local_pluginiaconnect\local\oauth\server_metadata;
use local_pluginiaconnect\local\oauth\token_service;
use local_pluginiaconnect\local\policy\profile;
use local_pluginiaconnect\local\policy\scope;
use local_pluginiaconnect\local\policy\site_policy;
use local_pluginiaconnect\local\urls;
use local_pluginiaconnect\local\user_session;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/local/pluginiaconnect/tests/fixtures/mcp_fixture.php');
require_once(__DIR__ . '/fixtures/oauth_helper.php');

#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\mcp\server::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\mcp\tool_registry::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\urls::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\oauth\server_metadata::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\read\get_pending_action_status::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\read\get_extended_action_status::class)]
/**
 * The complete connection: a third MCP endpoint, with its own OAuth resource, that serves the tools of the standard
 * and the extended connections together.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_pluginiaconnect\local\mcp\server
 * @covers     \local_pluginiaconnect\local\mcp\tool_registry
 * @covers     \local_pluginiaconnect\local\urls
 * @covers     \local_pluginiaconnect\local\oauth\server_metadata
 * @covers     \local_pluginiaconnect\local\tool\read\get_pending_action_status
 * @covers     \local_pluginiaconnect\local\tool\read\get_extended_action_status
 */
final class mcp_full_endpoint_test extends \advanced_testcase {
    use oauth_helper;

    /** @var \stdClass Course. */
    private \stdClass $course;
    /** @var \stdClass Student of the course, manually enrolled. */
    private \stdClass $student;
    /** @var \stdClass Page of the course. */
    private \stdClass $page;

    /**
     * Connector on, every tool switched on for every profile, one course with a student and a page.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        \local_pluginiaconnect_mcp_fixture::enable();
        foreach (array_keys(tool_registry::all()) as $name) {
            foreach (profile::all() as $profile) {
                set_config("tool_{$name}_{$profile}", 1, 'local_pluginiaconnect');
            }
        }
        $generator = $this->getDataGenerator();
        $this->course = $generator->create_course();
        $this->student = $generator->create_and_enrol($this->course, 'student');
        $this->page = $generator->create_module('page', ['course' => $this->course->id]);
    }

    /**
     * An administrator connection with every scope, issued for one endpoint.
     *
     * @param string $endpoint One of the urls::ENDPOINT_* constants.
     * @return array [token, grant context]
     */
    private function admin_grant(string $endpoint): array {
        return \local_pluginiaconnect_mcp_fixture::grant(
            (int) get_admin()->id,
            'admin',
            scope::max_for_profile('admin'),
            ['resource' => urls::resource_for($endpoint)]
        );
    }

    /**
     * Sends a legacy-era message to one endpoint.
     *
     * @param string $endpoint Endpoint that receives the request.
     * @param string|null $token Bearer token.
     * @param array $message JSON-RPC message.
     * @return \local_pluginiaconnect\local\http\response
     */
    private function send(string $endpoint, ?string $token, array $message) {
        $request = \local_pluginiaconnect_mcp_fixture::request($message, $token, ['MCP-Protocol-Version' => '2025-11-25']);
        return server::handle($request, \local_pluginiaconnect_mcp_fixture::authenticator(), 'req-full', $endpoint);
    }

    /**
     * Names listed by tools/list on one endpoint.
     *
     * @param string $endpoint Endpoint.
     * @param string $token Token.
     * @return string[]
     */
    private function listed(string $endpoint, string $token): array {
        $response = $this->send($endpoint, $token, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']);
        $this->assertSame(200, $response->status);
        return array_column($response->decoded()['result']['tools'], 'name');
    }

    /**
     * Runs a tool through the pipeline on a grant.
     *
     * @param \local_pluginiaconnect\local\oauth\grant_context $grant Grant.
     * @param string $tool Tool.
     * @param array $args Arguments.
     * @return \local_pluginiaconnect\local\mcp\pipeline_result
     */
    private function run_tool($grant, string $tool, array $args) {
        return call_pipeline::run($grant, user_session::load($grant), $tool, $args, \core\uuid::generate(), '192.0.2.7');
    }

    public function test_urls_and_metadata_of_the_complete_endpoint(): void {
        global $CFG;
        $this->assertSame($CFG->wwwroot . '/local/pluginiaconnect/mcp_full.php', urls::resource_full());
        $this->assertSame(urls::issuer() . '/resource-metadata-full', urls::resource_metadata_full());
        $this->assertSame(urls::resource_full(), urls::resource_for(urls::ENDPOINT_FULL));
        $this->assertSame(urls::resource_metadata_full(), urls::resource_metadata_for(urls::ENDPOINT_FULL));
        $this->assertSame(urls::ENDPOINT_FULL, urls::endpoint_of(urls::resource_full()));
        $this->assertSame(urls::ENDPOINT_FULL, urls::endpoint_of(urls::resource_full() . '/'));
        $this->assertNull(urls::endpoint_of(urls::resource_full() . '/extra'));
        $this->assertNull(urls::endpoint_of('https://other.example/local/pluginiaconnect/mcp_full.php'));
        $this->assertTrue(urls::is_own_resource(urls::resource_full()));
        foreach ([urls::ENDPOINT_BASE, urls::ENDPOINT_EXTENDED] as $other) {
            $this->assertFalse(urls::is_endpoint_resource(urls::resource_full(), $other));
            $this->assertFalse(urls::is_endpoint_resource(urls::resource_for($other), urls::ENDPOINT_FULL));
        }

        $full = server_metadata::protected_resource_full();
        $this->assertSame(urls::resource_full(), $full['resource']);
        $this->assertSame([urls::issuer()], $full['authorization_servers']);
        // The scopes of both connections.
        $this->assertSame(site_policy::advertised_scopes(urls::ENDPOINT_FULL), $full['scopes_supported']);
        $union = array_unique(array_merge(
            site_policy::advertised_scopes(urls::ENDPOINT_BASE),
            site_policy::advertised_scopes(urls::ENDPOINT_EXTENDED),
            site_policy::advertised_scopes(urls::ENDPOINT_BUILD)
        ));
        sort($union);
        $scopes = $full['scopes_supported'];
        sort($scopes);
        $this->assertSame($union, $scopes);
        $response = metadata_endpoint::handle(new request('GET'), '/resource-metadata-full');
        $this->assertSame(200, $response->status);
        $this->assertSame(urls::resource_full(), $response->decoded()['resource']);

        $challenge = $this->send(urls::ENDPOINT_FULL, null, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize']);
        $this->assertSame(401, $challenge->status);
        $this->assertStringContainsString(
            'resource_metadata="' . urls::resource_metadata_full() . '"',
            $challenge->headers['WWW-Authenticate']
        );
    }

    public function test_a_token_never_crosses_to_or_from_the_complete_endpoint(): void {
        $message = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize'];
        $tokens = [];
        foreach (urls::ENDPOINTS as $endpoint) {
            [$tokens[$endpoint]] = $this->admin_grant($endpoint);
        }
        foreach (urls::ENDPOINTS as $endpoint) {
            foreach ($tokens as $issuedfor => $token) {
                $status = $this->send($endpoint, $token, $message)->status;
                $this->assertSame($issuedfor === $endpoint ? 200 : 401, $status, "{$issuedfor} token on {$endpoint}");
            }
        }
    }

    public function test_the_complete_endpoint_lists_the_union(): void {
        [$full] = $this->admin_grant(urls::ENDPOINT_FULL);
        [$base] = $this->admin_grant(urls::ENDPOINT_BASE);
        [$extended] = $this->admin_grant(urls::ENDPOINT_EXTENDED);
        [$build] = $this->admin_grant(urls::ENDPOINT_BUILD);
        $listedfull = $this->listed(urls::ENDPOINT_FULL, $full);
        $listedbase = $this->listed(urls::ENDPOINT_BASE, $base);
        $listedextended = $this->listed(urls::ENDPOINT_EXTENDED, $extended);
        $listedbuild = $this->listed(urls::ENDPOINT_BUILD, $build);
        $this->assertSame([], array_intersect($listedbase, $listedextended));
        $this->assertSame([], array_intersect($listedbase, $listedbuild));
        $this->assertSame([], array_intersect($listedextended, $listedbuild));
        $expected = array_merge($listedbase, $listedextended, $listedbuild);
        sort($expected);
        $sorted = $listedfull;
        sort($sorted);
        $this->assertSame($expected, $sorted);
        // Every available tool of the site: the base catalogue (70 on Moodle 4.5, without the AI usage report), its
        // extension tools and the extended ones. Over the ceiling of 71 of the other two: the documented exception.
        $this->assertCount(count(tool_registry::all()), $listedfull);
        $this->assertGreaterThan(tool_registry::MAX_PER_CONNECTION, count($listedfull));
        $standard = count(tool_registry::all_for_endpoint(urls::ENDPOINT_BASE));
        $extendedcount = count(tool_registry::all_for_endpoint(urls::ENDPOINT_EXTENDED));
        $buildcount = count(tool_registry::all_for_endpoint(urls::ENDPOINT_BUILD));
        $this->assertSame(
            $standard + $extendedcount + $buildcount,
            count(tool_registry::all_for_endpoint(urls::ENDPOINT_FULL))
        );
        $this->assertContains('list_my_courses', $listedfull);
        $this->assertContains('create_group', $listedfull);
        $this->assertContains('get_pending_action_status', $listedfull);
        $this->assertContains('get_extended_action_status', $listedfull);

        // The layers still apply: a teacher sees only teacher tools, and only those switched on.
        $teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
        set_config('tool_create_group_teacher', 0, 'local_pluginiaconnect');
        [$token] = \local_pluginiaconnect_mcp_fixture::grant(
            (int) $teacher->id,
            'teacher',
            scope::max_for_profile('teacher'),
            ['resource' => urls::resource_full()]
        );
        $teachertools = $this->listed(urls::ENDPOINT_FULL, $token);
        $this->assertContains('list_my_courses', $teachertools);
        $this->assertContains('get_student_grade_report', $teachertools);
        $this->assertNotContains('create_group', $teachertools);
        $this->assertNotContains('get_cron_status', $teachertools);
        $this->assertNotContains('list_scheduled_tasks', $teachertools);
    }

    public function test_each_tool_keeps_its_own_step_on_the_complete_endpoint(): void {
        global $DB;
        [, $grant] = $this->admin_grant(urls::ENDPOINT_FULL);

        // A write of the standard connection keeps its two-step confirmation.
        $first = $this->run_tool($grant, 'set_activity_visibility', ['activity_id' => (int) $this->page->cmid, 'visible' => false]);
        $this->assertFalse($first->iserror, json_encode($first->envelope));
        $this->assertSame('confirmation_required', $first->envelope['status']);
        $this->assertSame(1, (int) $DB->get_field('course_modules', 'visible', ['id' => $this->page->cmid]));

        // A write of the standard connection that needs approval keeps it, and its status tool sees it.
        $base = $this->run_tool($grant, 'set_enrolment_status', ['course_id' => (int) $this->course->id,
            'user_ids' => [(int) $this->student->id], 'status' => 'suspended']);
        $this->assertFalse($base->iserror, json_encode($base->envelope));
        $this->assertSame('approval_pending', $base->envelope['status']);
        $baseaction = (int) $base->envelope['data']['action_id'];

        // A write of the extended connection keeps its approval on the site.
        $groups = $DB->count_records('groups');
        $extended = $this->run_tool($grant, 'create_group', ['course_id' => (int) $this->course->id, 'name' => 'Lab B']);
        $this->assertFalse($extended->iserror, json_encode($extended->envelope));
        $this->assertSame('approval_pending', $extended->envelope['status']);
        $this->assertSame($groups, $DB->count_records('groups'));
        $extendedaction = (int) $extended->envelope['data']['action_id'];

        // Each status tool reports the actions of its own connection, on the same grant.
        $status = $this->run_tool($grant, 'get_pending_action_status', ['action_id' => $baseaction]);
        $this->assertFalse($status->iserror, json_encode($status->envelope));
        $this->assertSame('pending', $status->envelope['data']['state']);
        $this->assertSame('set_enrolment_status', $status->envelope['data']['tool']);
        $status = $this->run_tool($grant, 'get_extended_action_status', ['action_id' => $extendedaction]);
        $this->assertFalse($status->iserror, json_encode($status->envelope));
        $this->assertSame('pending', $status->envelope['data']['state']);
        $this->assertSame('create_group', $status->envelope['data']['tool']);
        $wrong = $this->run_tool($grant, 'get_pending_action_status', ['action_id' => $extendedaction]);
        $this->assertSame('not_found', $wrong->error_code());
        $wrong = $this->run_tool($grant, 'get_extended_action_status', ['action_id' => $baseaction]);
        $this->assertSame('not_found', $wrong->error_code());

        // Another grant of the same user, of the complete or the extended connection, sees none of them.
        [, $other] = $this->admin_grant(urls::ENDPOINT_FULL);
        $wrong = $this->run_tool($other, 'get_extended_action_status', ['action_id' => $extendedaction]);
        $this->assertSame('not_found', $wrong->error_code());
        $wrong = $this->run_tool($other, 'get_pending_action_status', ['action_id' => $baseaction]);
        $this->assertSame('not_found', $wrong->error_code());
    }

    public function test_the_registry_serves_every_tool_on_the_complete_endpoint(): void {
        [, $grant] = $this->admin_grant(urls::ENDPOINT_FULL);
        $this->assertSame(urls::ENDPOINT_FULL, tool_registry::endpoint_of_grant($grant));
        foreach (tool_registry::all() as $name => $class) {
            $this->assertSame($class, tool_registry::get_for_grant($name, $grant), $name);
            $this->assertTrue(tool_registry::serves(urls::ENDPOINT_FULL, $class), $name);
            // A tool still belongs to the standard or the extended connection, never to the complete one.
            $this->assertNotSame(urls::ENDPOINT_FULL, tool_registry::endpoint_of($class), $name);
        }
        $this->assertNull(tool_registry::get_for_grant('no_such_tool', $grant));
        $this->assertSame(array_keys(tool_registry::all()), array_keys(tool_registry::all_for_endpoint(urls::ENDPOINT_FULL)));
        $admin = site_policy::usable_tools('admin', scope::all(), null, urls::ENDPOINT_FULL);
        $this->assertSame(array_keys(tool_registry::all()), array_keys($admin));
    }

    public function test_connection_name_of_the_complete_endpoint(): void {
        $this->assertSame(
            'Complete connection: all the tools of the standard, extended and course-building connections',
            get_string('connection_endpoint_' . urls::ENDPOINT_FULL, 'local_pluginiaconnect')
        );
        $this->admin_grant(urls::ENDPOINT_FULL);
        $kinds = array_column(local\connections::for_user((int) get_admin()->id), 'endpoint');
        $this->assertSame([urls::ENDPOINT_FULL], $kinds);
    }

    public function test_authorization_for_the_complete_resource_stays_bound_to_it(): void {
        global $DB;
        $this->enable_direct_mode();
        [$client] = $this->make_client();
        $user = $this->make_teacher();
        $verifier = $this->make_verifier();
        $request = authorization_request::from_params(
            $this->request_params($client, $verifier, ['resource' => urls::resource_full()])
        );
        $this->assertSame(urls::ENDPOINT_FULL, $request->endpoint);
        $code = code_service::create($request, (int) $user->id, 'teacher', ['profile', 'courses.read', 'offline_access']);
        $this->assertSame(
            urls::resource_full(),
            $DB->get_field('local_pluginiaconnect_authcode', 'resource', ['codehash' => hash('sha256', $code)])
        );
        foreach ([urls::resource(), urls::resource_extended()] as $other) {
            try {
                code_service::exchange($code, $client, $client->redirecturis[0], $other, $verifier);
                $this->fail('A code for the complete connection was redeemed for another one.');
            } catch (oauth_exception $e) {
                $this->assertSame('invalid_grant', $e->error);
            }
        }

        $verifier = $this->make_verifier();
        $request = authorization_request::from_params(
            $this->request_params($client, $verifier, ['resource' => urls::resource_full()])
        );
        $code = code_service::create($request, (int) $user->id, 'teacher', ['profile', 'courses.read', 'offline_access']);
        $tokens = code_service::exchange($code, $client, $client->redirecturis[0], urls::resource_full(), $verifier);
        $this->assertSame(urls::resource_full(), token_service::authenticate($tokens['access_token'], null)->resource);
        foreach ([urls::resource(), urls::resource_extended()] as $other) {
            try {
                token_service::refresh($tokens['refresh_token'], $client, $other);
                $this->fail('A connection for the complete resource was refreshed for another one.');
            } catch (oauth_exception $e) {
                $this->assertSame('invalid_target', $e->error);
            }
        }
        $this->assertArrayHasKey('access_token', token_service::refresh($tokens['refresh_token'], $client, urls::resource_full()));

        // A code for the extended connection cannot be redeemed for the complete one either.
        $verifier = $this->make_verifier();
        $request = authorization_request::from_params(
            $this->request_params($client, $verifier, ['resource' => urls::resource_extended()])
        );
        $code = code_service::create($request, (int) $user->id, 'teacher', ['profile', 'courses.read', 'offline_access']);
        try {
            code_service::exchange($code, $client, $client->redirecturis[0], urls::resource_full(), $verifier);
            $this->fail('A code for the extended connection was redeemed for the complete one.');
        } catch (oauth_exception $e) {
            $this->assertSame('invalid_grant', $e->error);
        }
    }
}
