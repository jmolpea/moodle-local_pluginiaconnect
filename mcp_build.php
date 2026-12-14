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
 * Course-building MCP endpoint (amendment 4, E4-5): the same server as mcp.php with its own OAuth resource and its own
 * tools, which build and edit a course from an instructional design.
 *
 * Only tokens issued for this address are accepted here, and tokens issued for it are refused by every other endpoint.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// Same bootstrap as the core session-less scripts (webservice/pluginfile.php).
define('NO_MOODLE_COOKIES', true);
define('NO_DEBUG_DISPLAY', true);
define('AJAX_SCRIPT', true);

// From Moodle 5.1 this resolves to public/config.php, a core file that loads the real one.
// phpcs:ignore moodle.Files.RequireLogin.Missing
require(__DIR__ . '/../../config.php');

use local_pluginiaconnect\local\http\endpoint;
use local_pluginiaconnect\local\http\origin_guard;
use local_pluginiaconnect\local\http\request;
use local_pluginiaconnect\local\mcp\server;
use local_pluginiaconnect\local\urls;

// A whole course plan may be larger than the usual limit; the server still applies that limit to every request that
// is not a call of one of the tools of this connection.
$request = endpoint::bootstrap(request::MAX_BODY_BUILD);

$refused = origin_guard::check($request);
if ($refused !== null) {
    $refused->send();
}

server::handle($request, null, endpoint::request_id(), urls::ENDPOINT_BUILD)->send();
