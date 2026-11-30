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

namespace local_pluginiaconnect\local\tool\read;

use local_pluginiaconnect\local\policy\profile;
use local_pluginiaconnect\local\tool\base_tool;
use local_pluginiaconnect\local\tool\call_context;
use local_pluginiaconnect\local\tool\people;
use local_pluginiaconnect\local\tool\tool_definition;
use local_pluginiaconnect\local\tool\tool_exception;
use local_pluginiaconnect\local\tool\tool_requirement;
use local_pluginiaconnect\local\tool\tool_result;

/**
 * Amendment 3, C.4: security state of one account, for an administrator.
 *
 * Extended connection (D31). Needs moodle/user:update in the system context. Yes/no answers and counts only:
 * suspended, confirmed, locked out after failed logins (the rule of login_is_lockedout(), read without it), number of
 * failed logins, whether a password change is forced, whether its authentication method is enabled, number of open
 * sessions and of active MFA factors. Never a session identifier, the lockout secret, an MFA secret nor the password.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class get_user_security_state extends base_tool {
    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'get_user_security_state';
    }

    /**
     * Endpoint of the tool (amendment 3, D31).
     *
     * @return string
     */
    public static function endpoint(): string {
        return 'extended';
    }

    /**
     * Tool definition.
     *
     * @return tool_definition
     */
    public static function definition(): tool_definition {
        return new tool_definition(
            self::name(),
            'Get user security state',
            'Returns the security state of one account for an administrator: suspended, confirmed, locked out after '
                . 'failed logins, number of failed logins, forced password change, whether its authentication method is '
                . 'enabled, and the number of open sessions and active multi-factor methods. Never any secret.',
            [
                'user_id' => [
                    'type' => 'integer', 'minimum' => 1,
                    'description' => "User, as returned by 'find_users'.",
                ],
            ],
            ['user_id'],
            [
                'type' => 'object',
                'properties' => [
                    'user_id' => ['type' => 'integer'],
                    'full_name' => ['type' => 'string'],
                    'suspended' => ['type' => 'boolean'],
                    'confirmed' => ['type' => 'boolean'],
                    'locked_out' => ['type' => 'boolean'],
                    'failed_logins' => ['type' => 'integer'],
                    'must_change_password' => ['type' => 'boolean'],
                    'auth_enabled' => ['type' => 'boolean'],
                    'open_sessions' => ['type' => 'integer'],
                    'mfa_factors' => ['type' => 'integer'],
                    'url' => ['type' => 'string', 'format' => 'uri'],
                ],
            ]
        );
    }

    /**
     * Requirements.
     *
     * @return tool_requirement
     */
    public static function requirement(): tool_requirement {
        return new tool_requirement(profile::ADMIN, 'users.read', ['moodle/user:update']);
    }

    /**
     * The account is another user's.
     *
     * @return bool
     */
    public static function returns_third_party_data(): bool {
        return true;
    }

    /**
     * The site.
     *
     * @param array $args Validated arguments.
     * @return \context
     */
    public function resolve_context(array $args): \context {
        return \context_system::instance();
    }

    /**
     * Runs the tool.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call data.
     * @return tool_result
     */
    public function execute(array $args, call_context $call): tool_result {
        global $CFG, $DB;
        require_once($CFG->libdir . '/authlib.php');
        $user = $DB->get_record('user', ['id' => (int) $args['user_id'], 'deleted' => 0]);
        if (!$user || isguestuser($user)) {
            throw new tool_exception('not_found', 'The user was not found.');
        }
        $mfa = $DB->get_manager()->table_exists('tool_mfa')
            ? $DB->count_records('tool_mfa', ['userid' => $user->id, 'revoked' => 0]) : 0;
        $result = new tool_result([
            'user_id' => (int) $user->id,
            'full_name' => people::name($user, \context_system::instance()),
            'suspended' => !empty($user->suspended),
            'confirmed' => !empty($user->confirmed),
            'locked_out' => self::locked_out($user),
            'failed_logins' => (int) get_user_preferences('login_failed_count', 0, $user),
            'must_change_password' => (bool) get_user_preferences('auth_forcepasswordchange', 0, $user),
            'auth_enabled' => is_enabled_auth($user->auth),
            'open_sessions' => self::open_sessions((int) $user->id),
            'mfa_factors' => $mfa,
            'url' => (new \moodle_url('/user/editadvanced.php', ['id' => $user->id]))->out(false),
        ], 1);
        $result->thirdparty = 1;
        return $result;
    }

    /**
     * Whether the account is locked out after failed logins, by the rule of login_is_lockedout() but without its
     * side effect: core unlocks an account whose lockout expired (and clears its failed logins) when it checks it.
     * A read changes nothing.
     *
     * @param \stdClass $user User record.
     * @return bool
     */
    private static function locked_out(\stdClass $user): bool {
        global $CFG;
        if ((int) $user->mnethostid !== (int) $CFG->mnet_localhost_id || empty($CFG->lockoutthreshold)) {
            return false;
        }
        if (get_user_preferences('login_lockout_ignored', 0, $user)) {
            return false;
        }
        $locked = (int) get_user_preferences('login_lockout', 0, $user);
        if (!$locked) {
            return false;
        }
        return empty($CFG->lockoutduration) || time() - $locked < (int) $CFG->lockoutduration;
    }

    /**
     * Open sessions of a user, from the session handler of the site (the sessions table is empty with Redis).
     *
     * @param int $userid User id.
     * @return int
     */
    private static function open_sessions(int $userid): int {
        global $DB;
        try {
            return count(\core\session\manager::get_sessions_by_userid($userid));
        } catch (\Throwable $e) {
            return $DB->count_records('sessions', ['userid' => $userid]);
        }
    }

    /**
     * Output fields.
     *
     * @param string $profile Profile of the token.
     * @return array
     */
    public static function output_fields(string $profile): array {
        if (!profile::at_least($profile, profile::ADMIN)) {
            return [];
        }
        return ['user_id', 'full_name', 'suspended', 'confirmed', 'locked_out', 'failed_logins', 'must_change_password',
            'auth_enabled', 'open_sessions', 'mfa_factors', 'url'];
    }
}
