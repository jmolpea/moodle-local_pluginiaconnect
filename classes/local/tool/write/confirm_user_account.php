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

namespace local_pluginiaconnect\local\tool\write;

use local_pluginiaconnect\local\policy\profile;
use local_pluginiaconnect\local\tool\call_context;
use local_pluginiaconnect\local\tool\site_user_target;
use local_pluginiaconnect\local\tool\tool_definition;
use local_pluginiaconnect\local\tool\tool_exception;
use local_pluginiaconnect\local\tool\tool_requirement;
use local_pluginiaconnect\local\tool\tool_result;
use local_pluginiaconnect\local\tool\write_tool;

/**
 * Amendment 3, C.5: confirms one account that is waiting for its e-mail confirmation.
 *
 * Extended connection (D31), scope admin.write, always with approval on the site. moodle/user:update in the system
 * context, as the user administration page. The confirmation secret never leaves the site. Never the caller, an
 * administrator or the guest, nor an account whose authentication plugin has no confirmation of its own. The summary
 * says when the person still cannot sign in (suspended account, authentication method switched off) and when an
 * external authentication plugin also records the confirmation.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class confirm_user_account extends write_tool {
    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'confirm_user_account';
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
            'Confirm user account',
            'Requests confirming one account that is still waiting for its e-mail confirmation, as the user '
                . 'administration page does, so the person can sign in.' . self::approval_text(),
            ['user_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Account to confirm.']]
                + self::control_properties(false),
            ['user_id'],
            self::result_schema(['user_id' => ['type' => 'integer'], 'confirmed' => ['type' => 'boolean']]),
            false,
            true,
            false
        );
    }

    /**
     * Requirements.
     *
     * @return tool_requirement
     */
    public static function requirement(): tool_requirement {
        return new tool_requirement(
            profile::ADMIN,
            'admin.write',
            ['moodle/user:update'],
            true,
            tool_requirement::APPROVAL_APPROVAL
        );
    }

    /**
     * Accounts are managed at site level.
     *
     * @param array $args Validated arguments.
     * @return \context
     */
    public function resolve_context(array $args): \context {
        return \context_system::instance();
    }

    /**
     * The account, which must be waiting for confirmation.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call context.
     * @return \stdClass
     */
    private static function plan(array $args, call_context $call): \stdClass {
        $user = site_user_target::account((int) $args['user_id'], $call->user);
        if (!empty($user->confirmed)) {
            throw new tool_exception('conflict', 'This account is already confirmed.');
        }
        // The core confirms through the authentication plugin of the account; the base class throws for a plugin that
        // has no confirmation of its own (nologin, for example), so such an account is refused here (review 3).
        $method = new \ReflectionMethod(get_auth_plugin($user->auth), 'user_confirm');
        if ($method->getDeclaringClass()->getName() === \auth_plugin_base::class) {
            throw new tool_exception('conflict', 'The authentication method of this account cannot confirm accounts: '
                . 'confirm it on the site.');
        }
        return $user;
    }

    /**
     * Description of the change.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call context.
     * @return string|null
     */
    public function preview(array $args, call_context $call): ?string {
        $user = self::plan($args, $call);
        $auth = get_auth_plugin($user->auth);
        $text = 'Confirm the account of ' . site_user_target::label($user) . '. Currently not confirmed; afterwards '
            . 'confirmed.';
        // Only an account that is not suspended and whose authentication method is on can sign in (review 3).
        if (!empty($user->suspended)) {
            $text .= ' The account stays suspended, so the person still cannot sign in.';
        } else if (!is_enabled_auth($user->auth)) {
            $text .= ' Its authentication method is switched off on this site, so the person still cannot sign in.';
        } else {
            $text .= ' The person will be able to sign in.';
        }
        if (!$auth->is_internal()) {
            $text .= " The account's authentication plugin (" . self::label($auth->get_title())
                . ') also records the confirmation.';
        }
        return $text;
    }

    /**
     * Applies the change the way the user administration page does.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call context.
     * @return tool_result
     */
    public function execute(array $args, call_context $call): tool_result {
        $user = self::plan($args, $call);
        require_capability('moodle/user:update', \context_system::instance());
        $result = get_auth_plugin($user->auth)->user_confirm($user->username, $user->secret);
        if ($result !== AUTH_CONFIRM_OK && $result !== AUTH_CONFIRM_ALREADY) {
            throw new tool_exception('conflict', 'The site could not confirm this account.');
        }
        return new tool_result(['user_id' => (int) $user->id, 'confirmed' => true], 1, null, 'user', (int) $user->id);
    }

    /**
     * Output fields.
     *
     * @param string $profile Profile.
     * @return array
     */
    public static function output_fields(string $profile): array {
        return ['user_id', 'confirmed'];
    }
}
