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

/**
 * Canonical URLs of the plugin endpoints.
 *
 * The issuer and the resource are exact strings: they are used identically in
 * every metadata document, in the "iss" response parameter and in audience checks.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class urls {
    /** @var string Redirect URI of the Pluginia Connect gateway. */
    public const GATEWAY_REDIRECT = 'https://connect.pluginia.es/oauth/site/callback';

    /** @var string Client identifier of the Pluginia Connect gateway. */
    public const GATEWAY_CLIENT_ID = 'https://connect.pluginia.es/oauth/client.json';

    /**
     * @var string Redirect address shared by every Microsoft 365 Copilot plugin of every publisher.
     *      It does not identify a client, so it is never accepted in direct mode.
     */
    public const TEAMS_REDIRECT = 'https://teams.microsoft.com/api/platform/v1.0/oAuthRedirect';

    /** @var string Public documentation. */
    public const DOCUMENTATION = 'https://pluginia.es/connect/docs';

    /**
     * @var string Configuration manual for site administrators. This is the only place the address
     *      is written: every link to the manual reads this constant.
     */
    public const MANUAL = 'https://claude.ai/artifact/XSFJRPaBcavfAJyFBo7K2Y';

    /** @var string The standard connection: the MCP endpoint every existing grant was issued for. */
    public const ENDPOINT_BASE = 'base';

    /** @var string The extended connection (amendment 3, D31): a second MCP endpoint with its own tools. */
    public const ENDPOINT_EXTENDED = 'extended';

    /**
     * @var string The complete connection: a third MCP endpoint that serves the tools of the standard and the extended
     *      connections together, for assistants that connect one MCP server per application. It is the documented
     *      exception to the ceiling of 71 tools per connection (D21).
     */
    public const ENDPOINT_FULL = 'full';

    /**
     * @var string The course-building connection (amendment 4, E4-5): a fourth MCP endpoint with the tools that build
     *      and edit a course from an instructional design. The complete connection serves its tools too.
     */
    public const ENDPOINT_BUILD = 'build';

    /** @var string[] Every endpoint, in a fixed order. */
    public const ENDPOINTS = [self::ENDPOINT_BASE, self::ENDPOINT_EXTENDED, self::ENDPOINT_FULL, self::ENDPOINT_BUILD];

    /**
     * Base URL of the plugin, without trailing slash.
     *
     * @return string
     */
    public static function base(): string {
        global $CFG;
        return rtrim($CFG->wwwroot, '/') . '/local/pluginiaconnect';
    }

    /**
     * OAuth issuer identifier.
     *
     * @return string
     */
    public static function issuer(): string {
        return self::base() . '/oauth.php';
    }

    /**
     * Canonical URL of the MCP endpoint. It is the OAuth resource (audience).
     *
     * @return string
     */
    public static function resource(): string {
        return self::base() . '/mcp.php';
    }

    /**
     * URL of the protected resource metadata document.
     *
     * @return string
     */
    public static function resource_metadata(): string {
        return self::issuer() . '/resource-metadata';
    }

    /**
     * Canonical URL of the extended MCP endpoint (amendment 3, D31). It is an OAuth resource of its own.
     *
     * @return string
     */
    public static function resource_extended(): string {
        return self::base() . '/mcp_extended.php';
    }

    /**
     * URL of the protected resource metadata document of the extended endpoint.
     *
     * @return string
     */
    public static function resource_metadata_extended(): string {
        return self::issuer() . '/resource-metadata-extended';
    }

    /**
     * Canonical URL of the complete MCP endpoint (standard and extended tools together). It is an OAuth resource of
     * its own.
     *
     * @return string
     */
    public static function resource_full(): string {
        return self::base() . '/mcp_full.php';
    }

    /**
     * URL of the protected resource metadata document of the complete endpoint.
     *
     * @return string
     */
    public static function resource_metadata_full(): string {
        return self::issuer() . '/resource-metadata-full';
    }

    /**
     * Canonical URL of the course-building MCP endpoint (amendment 4, E4-5). It is an OAuth resource of its own.
     *
     * @return string
     */
    public static function resource_build(): string {
        return self::base() . '/mcp_build.php';
    }

    /**
     * URL of the protected resource metadata document of the course-building endpoint.
     *
     * @return string
     */
    public static function resource_metadata_build(): string {
        return self::issuer() . '/resource-metadata-build';
    }

    /**
     * The OAuth resource of an endpoint.
     *
     * @param string $endpoint One of the ENDPOINT_* constants.
     * @return string
     */
    public static function resource_for(string $endpoint): string {
        return match ($endpoint) {
            self::ENDPOINT_EXTENDED => self::resource_extended(),
            self::ENDPOINT_FULL => self::resource_full(),
            self::ENDPOINT_BUILD => self::resource_build(),
            default => self::resource(),
        };
    }

    /**
     * The protected resource metadata document of an endpoint.
     *
     * @param string $endpoint One of the ENDPOINT_* constants.
     * @return string
     */
    public static function resource_metadata_for(string $endpoint): string {
        return match ($endpoint) {
            self::ENDPOINT_EXTENDED => self::resource_metadata_extended(),
            self::ENDPOINT_FULL => self::resource_metadata_full(),
            self::ENDPOINT_BUILD => self::resource_metadata_build(),
            default => self::resource_metadata(),
        };
    }

    /**
     * The endpoint a resource indicator designates, or null when it is not one of this site's MCP endpoints.
     *
     * @param string $resource Resource indicator or the resource stored in a grant.
     * @return string|null One of the ENDPOINT_* constants.
     */
    public static function endpoint_of(string $resource): ?string {
        $canonical = self::canonical($resource);
        if ($canonical === '') {
            return null;
        }
        foreach (self::ENDPOINTS as $endpoint) {
            if (hash_equals(self::canonical(self::resource_for($endpoint)), $canonical)) {
                return $endpoint;
            }
        }
        return null;
    }

    /**
     * Whether a resource designates exactly one given endpoint. The MCP server of each endpoint only accepts
     * grants issued for itself.
     *
     * @param string $resource Resource stored in a grant.
     * @param string $endpoint One of the ENDPOINT_* constants.
     * @return bool
     */
    public static function is_endpoint_resource(string $resource, string $endpoint): bool {
        return self::endpoint_of($resource) === $endpoint;
    }

    /**
     * Authorization endpoint.
     *
     * @return string
     */
    public static function authorize(): string {
        return self::base() . '/oauth/authorize.php';
    }

    /**
     * Token endpoint.
     *
     * @return string
     */
    public static function token(): string {
        return self::base() . '/oauth/token.php';
    }

    /**
     * Dynamic client registration endpoint.
     *
     * @return string
     */
    public static function register(): string {
        return self::base() . '/oauth/register.php';
    }

    /**
     * Revocation endpoint.
     *
     * @return string
     */
    public static function revoke(): string {
        return self::base() . '/oauth/revoke.php';
    }

    /**
     * Canonical form of a resource URL: lower-case scheme and host, no default
     * port, no trailing slash, no fragment. Returns an empty string when the
     * value is not an absolute http(s) URL.
     *
     * @param string $url URL to normalise.
     * @return string
     */
    public static function canonical(string $url): string {
        $parts = parse_url($url);
        if (
            $parts === false || empty($parts['scheme']) || empty($parts['host']) || isset($parts['user'])
                || isset($parts['pass'])
        ) {
            return '';
        }
        $scheme = strtolower($parts['scheme']);
        if ($scheme !== 'https' && $scheme !== 'http') {
            return '';
        }
        $host = strtolower($parts['host']);
        $port = '';
        if (
            isset($parts['port']) && !(($scheme === 'https' && $parts['port'] == 443)
            || ($scheme === 'http' && $parts['port'] == 80))
        ) {
            $port = ':' . $parts['port'];
        }
        $path = rtrim($parts['path'] ?? '', '/');
        $query = isset($parts['query']) ? '?' . $parts['query'] : '';
        return $scheme . '://' . $host . $port . $path . $query;
    }

    /**
     * Whether a resource indicator received from a client designates one of this site's MCP endpoints (the
     * standard, the extended, the complete or the course-building one). Use {@see self::is_endpoint_resource()} to tell them apart.
     *
     * @param string $resource Value of the "resource" parameter.
     * @return bool
     */
    public static function is_own_resource(string $resource): bool {
        return self::endpoint_of($resource) !== null;
    }
}
