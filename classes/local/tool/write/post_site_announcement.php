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
use local_pluginiaconnect\local\tool\tool_definition;
use local_pluginiaconnect\local\tool\tool_exception;
use local_pluginiaconnect\local\tool\tool_requirement;
use local_pluginiaconnect\local\tool\tool_result;
use local_pluginiaconnect\local\tool\write_tool;

/**
 * Amendment 3, C.5: posts one announcement in the site announcements forum of the front page.
 *
 * Extended connection (D31), scope content.write, administrator profile. Always with approval on the site. The forum
 * is looked up, never created: without a news forum on the front page the call is refused. Needs mod/forum:addnews in
 * that forum and the posting rule of the forum itself. Plain text only; the text is escaped before it becomes the
 * HTML of the post. Uses mod_forum_add_discussion, as post_course_announcement does.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class post_site_announcement extends write_tool {
    /** @var string Answer when there is no forum to post in. */
    private const MISSING = 'The site has no announcements forum on its front page that you can post in.';

    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'post_site_announcement';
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
            'Post site announcement',
            'Requests publishing one announcement, with a subject and a plain text message, in the site announcements '
                . 'forum of the front page, where every user of the site may read it and be notified. It is refused '
                . 'when the site has no such forum, and a published announcement cannot be withdrawn here.'
                . self::approval_text(),
            [
                'subject' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255, 'description' => 'Subject line.'],
                'message' => [
                    'type' => 'string', 'minLength' => 1, 'maxLength' => 4000,
                    'description' => 'Text of the announcement, as plain text.',
                ],
            ] + self::control_properties(false),
            ['subject', 'message'],
            self::result_schema([
                'discussion_id' => ['type' => 'integer'],
                'subject' => ['type' => 'string'],
                'url' => ['type' => 'string', 'format' => 'uri'],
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
            profile::ADMIN,
            'content.write',
            ['mod/forum:addnews'],
            true,
            tool_requirement::APPROVAL_APPROVAL
        );
    }

    /**
     * The news forum of the front page, never created here (forum_get_course_forum() would create it).
     *
     * @return array [forum record, course module info]
     */
    private static function forum(): array {
        global $DB;
        $forums = $DB->get_records('forum', ['course' => SITEID, 'type' => 'news'], 'id ASC', '*', 0, 1);
        if (!$forums) {
            throw new tool_exception('not_found', self::MISSING);
        }
        $forum = reset($forums);
        $record = get_coursemodule_from_instance('forum', $forum->id, SITEID);
        $cms = get_fast_modinfo(SITEID)->get_cms();
        if (!$record || !isset($cms[$record->id]) || !$cms[$record->id]->uservisible) {
            throw new tool_exception('not_found', self::MISSING);
        }
        return [$forum, $cms[$record->id]];
    }

    /**
     * The forum.
     *
     * @param array $args Validated arguments.
     * @return \context
     */
    public function resolve_context(array $args): \context {
        [, $cm] = self::forum();
        return \context_module::instance($cm->id);
    }

    /**
     * Checks the forum and the text.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call context.
     * @return array [forum, cm, subject, message]
     */
    private static function plan(array $args, call_context $call): array {
        global $CFG;
        require_once($CFG->dirroot . '/mod/forum/lib.php');
        [$forum, $cm] = self::forum();
        $context = \context_module::instance($cm->id);
        if (
            !has_capability('mod/forum:addnews', $context, $call->user)
            || !forum_user_can_post_discussion($forum, -1, -1, $cm, $context)
        ) {
            throw new tool_exception('permission_denied', 'You do not have permission to post site announcements.');
        }
        $subject = self::caller_text((string) $args['subject'], 255);
        $message = self::caller_text((string) $args['message'], 4000);
        if ($subject === '' || $message === '') {
            throw new tool_exception('validation_error', "'subject' and 'message' must contain visible text.");
        }
        if (clean_param($subject, PARAM_TEXT) !== $subject) {
            throw new tool_exception(
                'validation_error',
                "'subject' must be plain text: remove any HTML tags or markup from it and try again."
            );
        }
        return [$forum, $cm, $subject, $message];
    }

    /**
     * Description of the change, with the full text.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call context.
     * @return string|null
     */
    public function preview(array $args, call_context $call): ?string {
        [, $cm, $subject, $message] = self::plan($args, $call);
        // No live count of accounts: the summary is hashed when it is approved, so any new account between the request
        // and the approval would void it (review 3).
        return "Publish a site announcement in '" . self::label($cm->get_formatted_name()) . "' on the front page, "
            . 'readable by every user of the site and notified as their preferences say. It '
            . "cannot be withdrawn through this connection. Subject: {$subject}. Text: {$message}";
    }

    /**
     * Publishes the announcement through the forum's own function.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call context.
     * @return tool_result
     */
    public function execute(array $args, call_context $call): tool_result {
        [$forum, $cm, $subject, $message] = self::plan($args, $call);
        require_capability('mod/forum:addnews', \context_module::instance($cm->id));
        $created = self::call_core_function('mod_forum_add_discussion', [
            'forumid' => (int) $forum->id,
            'subject' => $subject,
            'message' => text_to_html(s($message), false, true, true),
            'groupid' => -1,
            'options' => [],
        ]);
        $discussionid = (int) ($created['discussionid'] ?? 0);
        if (!$discussionid) {
            throw new tool_exception('internal_error', 'The announcement could not be published.');
        }
        return new tool_result([
            'discussion_id' => $discussionid,
            'subject' => $subject,
            'url' => (new \moodle_url('/mod/forum/discuss.php', ['d' => $discussionid]))->out(false),
        ], 1, null, 'forum_discussion', $discussionid);
    }

    /**
     * Output fields.
     *
     * @param string $profile Profile.
     * @return array
     */
    public static function output_fields(string $profile): array {
        return ['discussion_id', 'subject', 'url'];
    }
}
