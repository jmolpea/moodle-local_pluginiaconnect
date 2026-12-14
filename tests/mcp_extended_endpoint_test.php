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

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/local/pluginiaconnect/tests/fixtures/mcp_fixture.php');
require_once($CFG->dirroot . '/local/pluginiaconnect/tests/fixtures/mcp_extended_tools.php');
require_once(__DIR__ . '/fixtures/oauth_helper.php');

#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\mcp\server::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\mcp\tool_registry::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\urls::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\oauth\authorization_request::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\oauth\code_service::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\oauth\server_metadata::class)]
/**
 * The extended connection (amendment 3, D31): a second MCP endpoint with its own OAuth resource and its own tools.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_pluginiaconnect\local\mcp\server
 * @covers     \local_pluginiaconnect\local\mcp\tool_registry
 * @covers     \local_pluginiaconnect\local\urls
 * @covers     \local_pluginiaconnect\local\oauth\authorization_request
 * @covers     \local_pluginiaconnect\local\oauth\code_service
 * @covers     \local_pluginiaconnect\local\oauth\server_metadata
 */
final class mcp_extended_endpoint_test extends \advanced_testcase {
    use oauth_helper;

    /** @var string[] Scopes of the teacher connections of these tests. */
    private const SCOPES = ['profile', 'courses.read', 'participants.read'];

    /** @var \stdClass Course. */
    private \stdClass $course;
    /** @var \stdClass Editing teacher of the course. */
    private \stdClass $teacher;

    /**
     * Connector on, the extended probe registered and switched on, one course with a teacher.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $settings = [];
        foreach (profile::all() as $profile) {
            $settings["tool_extended_probe_{$profile}"] = 1;
        }
        \local_pluginiaconnect_mcp_fixture::enable($settings);
        tool_registry::set_test_tools([
            'teacher_probe' => \local_pluginiaconnect_teacher_probe::class,
            'extended_probe' => \local_pluginiaconnect_extended_probe::class,
        ]);
        $generator = $this->getDataGenerator();
        $this->course = $generator->create_course();
        $this->teacher = $generator->create_and_enrol($this->course, 'editingteacher');
    }

    /**
     * Removes the probe tools.
     */
    protected function tearDown(): void {
        tool_registry::set_test_tools([]);
        parent::tearDown();
    }

    /**
     * A teacher connection issued for one endpoint.
     *
     * @param string $endpoint urls::ENDPOINT_BASE or urls::ENDPOINT_EXTENDED.
     * @return string Access token.
     */
    private function token_for(string $endpoint): string {
        [$token] = \local_pluginiaconnect_mcp_fixture::grant(
            $this->teacher->id,
            'teacher',
            self::SCOPES,
            ['resource' => urls::resource_for($endpoint)]
        );
        return $token;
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
        return server::handle($request, \local_pluginiaconnect_mcp_fixture::authenticator(), 'req-ext', $endpoint);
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
     * tools/call of one tool on one endpoint.
     *
     * @param string $endpoint Endpoint.
     * @param string $token Token.
     * @param string $name Tool name.
     * @return \local_pluginiaconnect\local\http\response
     */
    private function call(string $endpoint, string $token, string $name) {
        return $this->send($endpoint, $token, [
            'jsonrpc' => '2.0',
            'id' => 2,
            'method' => 'tools/call',
            'params' => ['name' => $name, 'arguments' => ['course_id' => (int) $this->course->id]],
        ]);
    }

    public function test_urls_of_the_two_endpoints(): void {
        global $CFG;
        $this->assertSame($CFG->wwwroot . '/local/pluginiaconnect/mcp_extended.php', urls::resource_extended());
        $this->assertSame(urls::issuer() . '/resource-metadata-extended', urls::resource_metadata_extended());
        $this->assertSame(urls::ENDPOINT_BASE, urls::endpoint_of(urls::resource()));
        $this->assertSame(urls::ENDPOINT_EXTENDED, urls::endpoint_of(urls::resource_extended()));
        $this->assertSame(urls::ENDPOINT_EXTENDED, urls::endpoint_of(urls::resource_extended() . '/'));
        $this->assertNull(urls::endpoint_of(urls::resource_extended() . '/extra'));
        $this->assertNull(urls::endpoint_of('https://other.example/local/pluginiaconnect/mcp_extended.php'));
        $this->assertTrue(urls::is_own_resource(urls::resource_extended()));
        $this->assertTrue(urls::is_endpoint_resource(urls::resource(), urls::ENDPOINT_BASE));
        $this->assertFalse(urls::is_endpoint_resource(urls::resource(), urls::ENDPOINT_EXTENDED));
        $this->assertFalse(urls::is_endpoint_resource(urls::resource_extended(), urls::ENDPOINT_BASE));
    }

    public function test_metadata_of_both_endpoints(): void {
        $base = server_metadata::protected_resource();
        $extended = server_metadata::protected_resource_extended();
        $this->assertSame(urls::resource(), $base['resource']);
        $this->assertSame(urls::resource_extended(), $extended['resource']);
        // Each resource advertises the scopes of its own switched-on tools (review R5); the rest is the same.
        $this->assertSame(site_policy::advertised_scopes(urls::ENDPOINT_BASE), $base['scopes_supported']);
        $this->assertSame(site_policy::advertised_scopes(urls::ENDPOINT_EXTENDED), $extended['scopes_supported']);
        unset($base['resource'], $extended['resource'], $base['scopes_supported'], $extended['scopes_supported']);
        $this->assertSame($base, $extended);

        $get = new request('GET');
        $this->assertSame(urls::resource(), metadata_endpoint::handle($get, '/resource-metadata')->decoded()['resource']);
        $response = metadata_endpoint::handle($get, '/resource-metadata-extended');
        $this->assertSame(200, $response->status);
        $this->assertSame(urls::resource_extended(), $response->decoded()['resource']);
    }

    public function test_each_challenge_points_to_its_own_metadata(): void {
        $message = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize'];
        $base = $this->send(urls::ENDPOINT_BASE, null, $message);
        $extended = $this->send(urls::ENDPOINT_EXTENDED, null, $message);
        $this->assertSame(401, $base->status);
        $this->assertSame(401, $extended->status);
        $this->assertStringContainsString(
            'resource_metadata="' . urls::resource_metadata() . '"',
            $base->headers['WWW-Authenticate']
        );
        $this->assertStringContainsString(
            'resource_metadata="' . urls::resource_metadata_extended() . '"',
            $extended->headers['WWW-Authenticate']
        );
    }

    public function test_a_token_only_works_on_its_own_endpoint(): void {
        $message = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize'];
        $base = $this->token_for(urls::ENDPOINT_BASE);
        $extended = $this->token_for(urls::ENDPOINT_EXTENDED);

        $this->assertSame(200, $this->send(urls::ENDPOINT_BASE, $base, $message)->status);
        $this->assertSame(200, $this->send(urls::ENDPOINT_EXTENDED, $extended, $message)->status);

        foreach ([[urls::ENDPOINT_EXTENDED, $base], [urls::ENDPOINT_BASE, $extended]] as [$endpoint, $token]) {
            $response = $this->send($endpoint, $token, $message);
            $this->assertSame(401, $response->status, $endpoint);
            $this->assertSame('invalid_token', $response->decoded()['error'], $endpoint);
            $this->assertStringContainsString('error="invalid_token"', $response->headers['WWW-Authenticate']);
            $this->assertStringContainsString(
                'resource_metadata="' . urls::resource_metadata_for($endpoint) . '"',
                $response->headers['WWW-Authenticate']
            );
        }

        // A resource of another site is still refused by both.
        [$foreign] = \local_pluginiaconnect_mcp_fixture::grant(
            $this->teacher->id,
            'teacher',
            self::SCOPES,
            ['resource' => 'https://other.example/local/pluginiaconnect/mcp_extended.php']
        );
        $this->assertSame(401, $this->send(urls::ENDPOINT_BASE, $foreign, $message)->status);
        $this->assertSame(401, $this->send(urls::ENDPOINT_EXTENDED, $foreign, $message)->status);
    }

    public function test_tools_are_partitioned_by_endpoint(): void {
        $base = $this->token_for(urls::ENDPOINT_BASE);
        $extended = $this->token_for(urls::ENDPOINT_EXTENDED);

        $baselist = $this->listed(urls::ENDPOINT_BASE, $base);
        $this->assertContains('teacher_probe', $baselist);
        $this->assertContains('list_my_courses', $baselist);
        $this->assertNotContains('extended_probe', $baselist);

        $this->assertSame(['extended_probe'], $this->listed(urls::ENDPOINT_EXTENDED, $extended));

        // Each endpoint runs its own tools.
        $ok = $this->call(urls::ENDPOINT_EXTENDED, $extended, 'extended_probe');
        $this->assertSame(200, $ok->status);
        $this->assertFalse($ok->decoded()['result']['isError']);
        $ok = $this->call(urls::ENDPOINT_BASE, $base, 'teacher_probe');
        $this->assertSame(200, $ok->status);
        $this->assertFalse($ok->decoded()['result']['isError']);

        // A tool of the other endpoint answers exactly like a tool that does not exist.
        foreach ([[urls::ENDPOINT_BASE, $base, 'extended_probe'], [urls::ENDPOINT_EXTENDED, $extended, 'teacher_probe']] as $case) {
            [$endpoint, $token, $name] = $case;
            $other = $this->call($endpoint, $token, $name);
            $missing = $this->call($endpoint, $token, 'no_such_tool');
            $this->assertSame($missing->status, $other->status, $name);
            $this->assertSame($missing->decoded(), $other->decoded(), $name);
            $this->assertSame('Unknown tool.', $other->decoded()['error']['message'], $name);
        }
    }

    public function test_registry_and_policy_count_each_endpoint_apart(): void {
        $this->assertSame(urls::ENDPOINT_EXTENDED, tool_registry::endpoint_of(\local_pluginiaconnect_extended_probe::class));
        $this->assertSame(urls::ENDPOINT_BASE, tool_registry::endpoint_of(\local_pluginiaconnect_teacher_probe::class));
        $this->assertArrayHasKey('extended_probe', tool_registry::all_for_endpoint(urls::ENDPOINT_EXTENDED));
        $this->assertArrayNotHasKey('extended_probe', tool_registry::all_for_endpoint(urls::ENDPOINT_BASE));
        $this->assertArrayNotHasKey('list_my_courses', tool_registry::all_for_endpoint(urls::ENDPOINT_EXTENDED));
        $this->assertSame(
            count(tool_registry::all()),
            count(tool_registry::all_for_endpoint(urls::ENDPOINT_BASE))
                + count(tool_registry::all_for_endpoint(urls::ENDPOINT_EXTENDED))
                + count(tool_registry::all_for_endpoint(urls::ENDPOINT_BUILD))
        );

        $extended = site_policy::usable_tools('admin', scope::all(), null, urls::ENDPOINT_EXTENDED);
        $base = site_policy::usable_tools('admin', scope::all(), null, urls::ENDPOINT_BASE);
        $this->assertArrayHasKey('extended_probe', $extended);
        $this->assertArrayNotHasKey('extended_probe', $base);
        // D21 per endpoint: neither passes 71.
        $this->assertLessThanOrEqual(tool_registry::MAX_PER_CONNECTION, count($extended));
        $this->assertLessThanOrEqual(tool_registry::MAX_PER_CONNECTION, count($base));
        // Without an endpoint, every endpoint: callers that only need scopes or titles keep working.
        $this->assertArrayHasKey('extended_probe', site_policy::usable_tools('admin', scope::all()));
    }

    public function test_connection_names_match_the_gateway(): void {
        $this->assertSame(
            'Standard connection: courses, activities, grades, forums, reports and Pluginia plugins',
            get_string('connection_endpoint_' . urls::ENDPOINT_BASE, 'local_pluginiaconnect')
        );
        $this->assertSame(
            'Extended connection: teacher reports, management, administration and messages',
            get_string('connection_endpoint_' . urls::ENDPOINT_EXTENDED, 'local_pluginiaconnect')
        );
        // The page of connections says which one each is.
        $this->token_for(urls::ENDPOINT_EXTENDED);
        $this->token_for(urls::ENDPOINT_BASE);
        $kinds = array_column(local\connections::for_user((int) $this->teacher->id), 'endpoint');
        sort($kinds);
        $this->assertSame([urls::ENDPOINT_BASE, urls::ENDPOINT_EXTENDED], $kinds);
    }

    public function test_the_standard_catalogue_file_does_not_change(): void {
        // Standard tools never carry the field, so their part of the file stays byte for byte as before.
        foreach (tool_registry::catalog()['tools'] as $entry) {
            $class = tool_registry::base()[$entry['name']];
            if (tool_registry::endpoint_of($class) === urls::ENDPOINT_BASE) {
                $this->assertArrayNotHasKey('endpoint', $entry['x-pluginia'], $entry['name']);
            } else {
                // Extended or, since amendment 4, course-building.
                $this->assertSame(tool_registry::endpoint_of($class), $entry['x-pluginia']['endpoint'], $entry['name']);
                $this->assertContains($entry['x-pluginia']['endpoint'], [urls::ENDPOINT_EXTENDED, urls::ENDPOINT_BUILD]);
            }
        }
        $entry = tool_registry::catalog_entry(\local_pluginiaconnect_extended_probe::class);
        $this->assertSame(urls::ENDPOINT_EXTENDED, $entry['x-pluginia']['endpoint']);
    }

    public function test_authorization_for_the_extended_resource_stores_it(): void {
        global $DB;
        $this->enable_direct_mode();
        [$client] = $this->make_client();
        $user = $this->make_teacher();

        $verifier = $this->make_verifier();
        $request = authorization_request::from_params(
            $this->request_params($client, $verifier, ['resource' => urls::resource_extended()])
        );
        $this->assertSame(urls::ENDPOINT_EXTENDED, $request->endpoint);
        $code = code_service::create($request, (int) $user->id, 'teacher', ['profile', 'courses.read', 'offline_access']);
        $this->assertSame(
            urls::resource_extended(),
            $DB->get_field('local_pluginiaconnect_authcode', 'resource', ['codehash' => hash('sha256', $code)])
        );

        // The code cannot be redeemed for the other resource.
        try {
            code_service::exchange($code, $client, $client->redirecturis[0], urls::resource(), $verifier);
            $this->fail('A code for the extended connection was redeemed for the standard one.');
        } catch (oauth_exception $e) {
            $this->assertSame('invalid_grant', $e->error);
        }

        // A fresh code, redeemed for its own resource: the grant keeps it, and refreshing for the other one fails.
        $verifier = $this->make_verifier();
        $request = authorization_request::from_params(
            $this->request_params($client, $verifier, ['resource' => urls::resource_extended()])
        );
        $code = code_service::create($request, (int) $user->id, 'teacher', ['profile', 'courses.read', 'offline_access']);
        $tokens = code_service::exchange($code, $client, $client->redirecturis[0], urls::resource_extended(), $verifier);
        $grant = token_service::authenticate($tokens['access_token'], null);
        $this->assertSame(urls::resource_extended(), $grant->resource);
        try {
            token_service::refresh($tokens['refresh_token'], $client, urls::resource());
            $this->fail('A connection for the extended resource was refreshed for the standard one.');
        } catch (oauth_exception $e) {
            $this->assertSame('invalid_target', $e->error);
        }
        $refreshed = token_service::refresh($tokens['refresh_token'], $client, urls::resource_extended());
        $this->assertArrayHasKey('access_token', $refreshed);
    }

    public function test_authorization_for_the_standard_resource_is_unchanged(): void {
        global $DB;
        $this->enable_direct_mode();
        [$client] = $this->make_client();
        $user = $this->make_teacher();
        $verifier = $this->make_verifier();
        $code = $this->make_code($client, $user, $verifier);
        $this->assertSame(
            urls::resource(),
            $DB->get_field('local_pluginiaconnect_authcode', 'resource', ['codehash' => hash('sha256', $code)])
        );
        try {
            authorization_request::from_params(
                $this->request_params($client, $verifier, ['resource' => urls::base() . '/mcp_other.php'])
            );
            $this->fail('An unknown resource was accepted.');
        } catch (oauth_exception $e) {
            $this->assertSame('invalid_target', $e->error);
        }
    }
}
