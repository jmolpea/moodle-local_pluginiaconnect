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
 * Amendment 3, C.5: sends the confirmation e-mail again to one account that is waiting for it.
 *
 * Extended connection (D31), scope admin.write, always with approval on the site. moodle/user:update in the system
 * context, as the user administration page. The link and its secret go only to the account's own address and never
 * appear in the summary or the result. Never the caller, an administrator or the guest.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class resend_confirmation_email extends write_tool {
    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'resend_confirmation_email';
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
            'Resend confirmation e-mail',
            'Requests sending the confirmation e-mail again to one account that is still waiting for it, to the '
                . 'address stored on the account.' . self::approval_text(),
            ['user_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Account waiting for confirmation.']]
                + self::control_properties(false),
            ['user_id'],
            self::result_schema(['user_id' => ['type' => 'integer'], 'sent' => ['type' => 'boolean']]),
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
        return 'Send the confirmation e-mail again to ' . site_user_target::label($user) . ', at the address stored on '
            . 'the account. The account stays not confirmed until the person opens the link.';
    }

    /**
     * Sends the e-mail with the function of the core.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call context.
     * @return tool_result
     */
    public function execute(array $args, call_context $call): tool_result {
        $user = self::plan($args, $call);
        require_capability('moodle/user:update', \context_system::instance());
        // The e-mail goes out at once: email_to_user() is not part of the transaction the call pipeline opens around
        // this method, and the core has no queue for this e-mail. So it is the last step here, after every check.
        // Residual risk (review 3): if the audit row or the state of the action cannot be written afterwards, the
        // transaction is rolled back and the action counts as not applied although the e-mail was sent. That only
        // repeats the confirmation link to the account's own address, and the account is not changed.
        $sent = (bool) send_confirmation_email($user);
        if (!$sent) {
            throw new tool_exception('conflict', 'The site could not send the confirmation e-mail.');
        }
        return new tool_result(['user_id' => (int) $user->id, 'sent' => true], 1, null, 'user', (int) $user->id);
    }

    /**
     * Output fields.
     *
     * @param string $profile Profile.
     * @return array
     */
    public static function output_fields(string $profile): array {
        return ['user_id', 'sent'];
    }
}
