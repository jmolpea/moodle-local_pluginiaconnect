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

use core_message\api;
use local_pluginiaconnect\local\guardrail\rate_limiter;
use local_pluginiaconnect\local\policy\context_filter;
use local_pluginiaconnect\local\policy\profile;
use local_pluginiaconnect\local\tool\call_context;
use local_pluginiaconnect\local\tool\tool_definition;
use local_pluginiaconnect\local\tool\tool_exception;
use local_pluginiaconnect\local\tool\tool_requirement;
use local_pluginiaconnect\local\tool\tool_result;
use local_pluginiaconnect\local\tool\write_tool;

/**
 * Amendment 3, part E (decision 12 of Julio): sends one plain text message, as the signed-in user, to the members of
 * one cohort, with a cap on recipients and approval on the site.
 *
 * Extended connection (D31), scope messages.write (the scope of the messaging tool of the standard connection: the
 * same kind of action, so the user grants it once), manager profile. Needs moodle/cohort:view in the context of the
 * cohort and moodle/site:sendmessage. Each recipient's own rules are applied, more strictly than the core does for a
 * user who may message anyone: nobody who has blocked the user and nobody whose privacy preference does not accept
 * messages from the user (contacts only, or course members without a shared course). Never the user, never a
 * suspended or deleted account. When the cohort has more than MAX_RECIPIENTS such members the call is refused, not
 * cut, before the rules of each member are read; recipients also count, once the messages are accepted, for the daily
 * number of message recipients of the connection, shared with the other messaging tools, and for the same daily number
 * of the user across all their connections. The summary says the exact number of recipients.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class send_message_to_cohort extends write_tool {
    /**
     * @var int Most recipients of one message. The same 50 as one call of send_message_to_participants, and a quarter
     *      of the daily recipients of a connection (send_message_to_participants::DAILY_RECIPIENTS = 200): a cohort
     *      larger than that is a mass mailing, which belongs on the site.
     */
    public const MAX_RECIPIENTS = 50;

    /** @var string Daily counter of the recipients messaged by one user through any of their connections. */
    public const USER_BUCKET = send_message_to_participants::USER_BUCKET;

    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'send_message_to_cohort';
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
            'Send message to cohort',
            'Requests sending one plain text private message to the members of one cohort, up to '
                . self::MAX_RECIPIENTS . ' recipients. Members who blocked the user or whose messaging preferences do '
                . 'not accept the message are left out, and a sent message cannot be withdrawn.' . self::approval_text(),
            [
                'cohort_id' => [
                    'type' => 'integer', 'minimum' => 1,
                    'description' => "Cohort, as returned by 'list_cohorts'.",
                ],
                'message' => [
                    'type' => 'string', 'minLength' => 1, 'maxLength' => 4000,
                    'description' => 'Text of the message, as plain text.',
                ],
            ] + self::control_properties(false),
            ['cohort_id', 'message'],
            self::result_schema([
                'cohort_id' => ['type' => 'integer'],
                'sent' => ['type' => 'integer'],
                'failed' => ['type' => 'integer'],
                'left_out' => ['type' => 'integer'],
            ]),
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
            profile::MANAGER,
            'messages.write',
            ['moodle/cohort:view'],
            true,
            tool_requirement::APPROVAL_APPROVAL
        );
    }

    /**
     * The summary gives the number of recipients and the name of the cohort, no person.
     *
     * @param array $args Arguments of the change.
     * @return int
     */
    public static function preview_exposure(array $args): int {
        return 0;
    }

    /**
     * The context of the cohort.
     *
     * @param array $args Validated arguments.
     * @return \context
     */
    public function resolve_context(array $args): \context {
        global $DB;
        $contextid = $DB->get_field('cohort', 'contextid', ['id' => (int) $args['cohort_id']]);
        $context = $contextid ? \context::instance_by_id((int) $contextid, IGNORE_MISSING) : null;
        // A cohort of a category out of the scope of the connector answers as a missing one (review 1127, M4).
        if (!$context || !context_filter::is_context_allowed($context)) {
            throw new tool_exception('not_found', self::ITEM_NOT_FOUND);
        }
        return $context;
    }

    /**
     * Whether a recipient accepts a private message from the sender, by the recipient's own rules only.
     *
     * @param int $recipientid Recipient.
     * @param int $senderid Sender.
     * @return bool
     */
    public static function accepts(int $recipientid, int $senderid): bool {
        if (api::is_blocked($recipientid, $senderid)) {
            return false;
        }
        $preference = api::get_user_privacy_messaging_preference($recipientid);
        if ($preference === api::MESSAGE_PRIVACY_SITE || api::is_contact($recipientid, $senderid)) {
            return true;
        }
        return $preference === api::MESSAGE_PRIVACY_COURSEMEMBER
            && !empty(enrol_get_shared_courses($recipientid, $senderid, true));
    }

    /**
     * The daily counters of message recipients this tool charges: the one of the connection, shared with the other
     * messaging tools, and one of the user across all their connections, so that a new connection does not give a new
     * daily budget (review 3).
     *
     * @param call_context $call Call context.
     * @return array List of [bucket, subject, who, for the message].
     */
    private static function budgets(call_context $call): array {
        return send_message_to_participants::recipient_budgets($call);
    }

    /**
     * Checks the cohort, the recipients, the cap and the text.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call context.
     * @return array [cohort, recipient ids, number left out, text]
     */
    private static function plan(array $args, call_context $call): array {
        global $CFG, $DB;
        if (empty($CFG->messaging)) {
            throw new tool_exception('tool_disabled', 'Messaging is switched off on this site.');
        }
        $cohort = $DB->get_record('cohort', ['id' => (int) $args['cohort_id']], 'id, contextid, name, visible');
        if (!$cohort) {
            throw new tool_exception('not_found', self::ITEM_NOT_FOUND);
        }
        $context = \context::instance_by_id((int) $cohort->contextid);
        if (!has_capability('moodle/cohort:view', $context, $call->user)) {
            throw new tool_exception('not_found', self::ITEM_NOT_FOUND);
        }
        if (!has_capability('moodle/site:sendmessage', \context_system::instance(), $call->user)) {
            throw new tool_exception('permission_denied', 'You cannot send private messages on this site.');
        }
        $members = $DB->get_fieldset_sql(
            "SELECT u.id
               FROM {cohort_members} cm
               JOIN {user} u ON u.id = cm.userid
              WHERE cm.cohortid = :cohort AND u.deleted = 0 AND u.suspended = 0 AND u.id <> :me AND u.id <> :guest
           ORDER BY u.id",
            ['cohort' => $cohort->id, 'me' => (int) $call->user->id, 'guest' => (int) $CFG->siteguest]
        );
        // The cap is checked on the members first, so that a large cohort is refused before the rules of each member
        // are looked up (review 3).
        if (count($members) > self::MAX_RECIPIENTS) {
            throw new tool_exception('limit_exceeded', 'This cohort has ' . count($members) . ' possible recipients; '
                . 'the connector sends to at most ' . self::MAX_RECIPIENTS . '. Send it on the site.');
        }
        $recipients = [];
        foreach ($members as $memberid) {
            if (self::accepts((int) $memberid, (int) $call->user->id)) {
                $recipients[] = (int) $memberid;
            }
        }
        if (!$recipients) {
            throw new tool_exception('conflict', 'No member of this cohort can receive a message from you.');
        }
        foreach (self::budgets($call) as [$bucket, $subject, $who]) {
            $used = rate_limiter::current($bucket, $subject, DAYSECS);
            if ($used + count($recipients) > send_message_to_participants::DAILY_RECIPIENTS) {
                throw new tool_exception('limit_exceeded', "{$who} can message "
                    . send_message_to_participants::DAILY_RECIPIENTS . ' recipients per day and has '
                    . max(0, send_message_to_participants::DAILY_RECIPIENTS - $used) . ' left today.');
            }
        }
        $text = self::caller_text((string) $args['message'], 4000);
        if ($text === '') {
            throw new tool_exception('validation_error', "'message' must contain visible text.");
        }
        return [$cohort, $recipients, count($members) - count($recipients), $text];
    }

    /**
     * Description of the change, with the exact number of recipients and the full text.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call context.
     * @return string|null
     */
    public function preview(array $args, call_context $call): ?string {
        [$cohort, $recipients, $leftout, $text] = self::plan($args, $call);
        $context = \context::instance_by_id((int) $cohort->contextid);
        return 'Send a private message, as yourself, to exactly ' . count($recipients) . " member(s) of the cohort '"
            . self::label(format_string($cohort->name, true, ['context' => $context])) . "'"
            . ($leftout ? "; {$leftout} member(s) are left out because they blocked you or their messaging preferences "
                . 'do not accept it' : '')
            . ". It cannot be withdrawn. Recipient list reference: "
            // A fingerprint of the exact recipients: a change of members, even with the same number, changes the
            // summary and so voids the approval (review 1127, M9).
            . substr(hash('sha256', implode(',', $recipients)), 0, 16) . ". Text: {$text}";
    }

    /**
     * Sends the message through the messaging function of the site.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call context.
     * @return tool_result
     */
    public function execute(array $args, call_context $call): tool_result {
        [$cohort, $recipients, $leftout, $text] = self::plan($args, $call);
        require_capability('moodle/cohort:view', \context::instance_by_id((int) $cohort->contextid));
        $messages = [];
        foreach ($recipients as $userid) {
            $messages[] = ['touserid' => $userid, 'text' => $text, 'textformat' => FORMAT_PLAIN];
        }
        $results = self::call_core_function('core_message_send_instant_messages', ['messages' => $messages]);
        // The counters live in the cache, outside the transaction of the call, so they are charged only once the
        // messages were accepted (review 3). The plan checked the room left; if a call sent at the same time took it,
        // the hit is refused here and the exception rolls the transaction back, which also drops the messages the core
        // holds until the commit.
        $max = send_message_to_participants::DAILY_RECIPIENTS;
        foreach (self::budgets($call) as [$bucket, $subject]) {
            foreach ($recipients as $unused) {
                if (!rate_limiter::hit($bucket, $subject, $max, DAYSECS, true)) {
                    throw new tool_exception('limit_exceeded', 'The daily number of message recipients has been reached.');
                }
            }
        }
        $failed = 0;
        foreach ($results as $result) {
            $failed += (int) ($result['msgid'] ?? -1) < 0 ? 1 : 0;
        }
        return new tool_result([
            'cohort_id' => (int) $cohort->id,
            'sent' => count($recipients) - $failed,
            'failed' => $failed,
            'left_out' => $leftout,
        ], count($recipients), null, 'cohort', (int) $cohort->id);
    }

    /**
     * Output fields.
     *
     * @param string $profile Profile.
     * @return array
     */
    public static function output_fields(string $profile): array {
        return ['cohort_id', 'sent', 'failed', 'left_out'];
    }
}
