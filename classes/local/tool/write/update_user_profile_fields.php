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
 * Amendment 3, C.5: changes up to four profile fields of one account, from a closed list.
 *
 * Extended connection (D31), scope admin.write, always with approval on the site. moodle/user:update in the system
 * context. Only department, institution, city and country; never the user name, the e-mail, the authentication nor
 * the password. A field the authentication plugin locks, or locks once it has a value, is refused; when the plugin
 * copies a field from its external source at each sign-in, the summary says so. Countries are those the user form of
 * the site offers. Never the caller, an administrator or the guest.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class update_user_profile_fields extends write_tool {
    /** @var string[] The only fields the tool changes. */
    public const FIELDS = ['department', 'institution', 'city', 'country'];

    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'update_user_profile_fields';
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
            'Update user profile fields',
            'Requests changing the department, institution, city or country of one account; any field left out stays '
                . 'as it is. User name, e-mail, authentication and password are never changed.' . self::approval_text(),
            [
                'user_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Account to change.'],
                'department' => ['type' => 'string', 'maxLength' => 255, 'description' => 'Department, plain text.'],
                'institution' => ['type' => 'string', 'maxLength' => 255, 'description' => 'Institution, plain text.'],
                'city' => ['type' => 'string', 'maxLength' => 120, 'description' => 'City, plain text.'],
                'country' => [
                    'type' => 'string', 'maxLength' => 2,
                    'description' => 'Two-letter country code (ISO 3166-1), or an empty text to clear it.',
                ],
            ] + self::control_properties(false),
            ['user_id'],
            self::result_schema(['user_id' => ['type' => 'integer'], 'fields_changed' => [
                'type' => 'array', 'items' => ['type' => 'string'],
            ]]),
            false,
            true,
            true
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
     * The account and the new values, field by field.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call context.
     * @return array [user, field => [old, new], fields the authentication plugin overwrites at the next sign-in]
     */
    private static function plan(array $args, call_context $call): array {
        $user = site_user_target::account((int) $args['user_id'], $call->user);
        $auth = get_auth_plugin($user->auth);
        // The countries the user form of the core offers, which follow $CFG->allcountrycodes (review 3).
        $countries = get_string_manager()->get_list_of_countries();
        $changes = [];
        $overwritten = [];
        foreach (self::FIELDS as $field) {
            if (!array_key_exists($field, $args)) {
                continue;
            }
            $new = trim(clean_param(self::caller_text((string) $args[$field], 255), PARAM_NOTAGS));
            if ($field === 'country') {
                $new = strtoupper($new);
                if ($new !== '' && $new !== (string) $user->country && !isset($countries[$new])) {
                    throw new tool_exception('validation_error', "'country' must be a two-letter country code known to the site.");
                }
            }
            // Locked, or locked once it has a value, as the user form of the core freezes it (review 3).
            $lock = (string) ($auth->config->{"field_lock_{$field}"} ?? '');
            if ($lock === 'locked' || ($lock === 'unlockedifempty' && (string) $user->$field !== '')) {
                throw new tool_exception('conflict', "The field '{$field}' is locked by the authentication of this account.");
            }
            if ($new !== (string) $user->$field) {
                $changes[$field] = [(string) $user->$field, $new];
                // The core (update_user_record()) copies the external value over it at each sign-in.
                if (
                    $auth->is_synchronised_with_external() && $lock !== ''
                    && ($auth->config->{"field_updatelocal_{$field}"} ?? '') === 'onlogin'
                ) {
                    $overwritten[] = $field;
                }
            }
        }
        if (!$changes) {
            throw new tool_exception('validation_error', 'Nothing to change: send at least one field with a new value.');
        }
        return [$user, $changes, $overwritten];
    }

    /**
     * Description of the change, with the previous and the new value of each field.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call context.
     * @return string|null
     */
    public function preview(array $args, call_context $call): ?string {
        [$user, $changes, $overwritten] = self::plan($args, $call);
        $parts = [];
        foreach ($changes as $field => [$old, $new]) {
            $parts[] = "{$field} from '" . self::label($old) . "' to '" . self::label($new) . "'";
        }
        $text = 'Change the profile of ' . site_user_target::label($user) . ': ' . implode('; ', $parts) . '. '
            . 'These fields can open or close activities restricted by user profile.';
        if ($overwritten) {
            $text .= ' The authentication plugin of this account (' . self::label(get_auth_plugin($user->auth)->get_title())
                . ') replaces ' . implode(', ', $overwritten) . ' with its own value at the next sign-in.';
        }
        return $text;
    }

    /**
     * Applies the change with the user function of the core.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call context.
     * @return tool_result
     */
    public function execute(array $args, call_context $call): tool_result {
        global $CFG;
        [$user, $changes] = self::plan($args, $call);
        require_capability('moodle/user:update', \context_system::instance());
        $update = (object) ['id' => (int) $user->id];
        foreach ($changes as $field => [, $new]) {
            $update->$field = $new;
        }
        if (method_exists(\core\user::class, 'update_user')) {
            \core\user::update_user($update, false);
        } else {
            require_once($CFG->dirroot . '/user/lib.php');
            user_update_user($update, false);
        }
        return new tool_result(
            ['user_id' => (int) $user->id, 'fields_changed' => array_keys($changes)],
            1,
            null,
            'user',
            (int) $user->id
        );
    }

    /**
     * Output fields.
     *
     * @param string $profile Profile.
     * @return array
     */
    public static function output_fields(string $profile): array {
        return ['user_id', 'fields_changed'];
    }
}
