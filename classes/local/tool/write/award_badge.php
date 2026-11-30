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

use local_pluginiaconnect\local\policy\context_filter;
use local_pluginiaconnect\local\policy\profile;
use local_pluginiaconnect\local\tool\call_context;
use local_pluginiaconnect\local\tool\people;
use local_pluginiaconnect\local\tool\tool_definition;
use local_pluginiaconnect\local\tool\tool_exception;
use local_pluginiaconnect\local\tool\tool_requirement;
use local_pluginiaconnect\local\tool\tool_result;
use local_pluginiaconnect\local\tool\write_tool;

/**
 * Amendment 3, part E (decision 10 of Julio): awards one badge to one person by manual award.
 *
 * Extended connection (D31), scope badges.write, teacher profile. Always with approval on the site. Rules of the
 * award page of the core (badges/award.php): badges switched on (and course badges, for a course badge), the badge
 * active, moodle/badges:awardbadge in the context of the badge, a manual award criterion, and the user really holding
 * one of the roles that criterion accepts in that context (stricter than the core, which lets an administrator award
 * without the role). A course badge goes only to a participant of the course the user sees there; a site badge to a
 * real account of the site, and only with an active enrolment (course badge) and moodle/badges:earnbadge in the
 * context of the badge, as the award page of the core. Never to the user, an administrator or the guest; the same
 * "not found" for those cases. Awarded with process_manual_award() and the review of the manual criterion of the
 * core; the summary says whether that issues the badge at once. A badge already held or a manual award already
 * recorded is refused as nothing to change. Badges are never revoked.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class award_badge extends write_tool {
    /** @var string Answer for a person the badge cannot go to, whatever the reason. */
    private const NO_RECIPIENT = 'No person with this id who can receive this badge from you was found.';

    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'award_badge';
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
            'Award badge',
            'Requests awarding one active badge to one person, by the manual award of the badge and with a role it '
                . 'accepts. The badge is issued at once unless it also needs other criteria the person has not met; the '
                . 'summary says which. The person is notified as the site does for any badge, and badges are not '
                . 'revoked here.'
                . self::approval_text(),
            [
                'badge_id' => [
                    'type' => 'integer', 'minimum' => 1,
                    'description' => "Badge, as returned by 'list_course_badges' or 'list_site_badges'.",
                ],
                'user_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Person who receives the badge.'],
            ] + self::control_properties(false),
            ['badge_id', 'user_id'],
            self::result_schema([
                'badge_id' => ['type' => 'integer'],
                'user_id' => ['type' => 'integer'],
                'awarded' => [
                    'type' => 'boolean',
                    'description' => 'Whether the person holds the badge now; false when the manual award was recorded '
                        . 'but other criteria of the badge are still unmet.',
                ],
            ]),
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
            profile::TEACHER,
            'badges.write',
            ['moodle/badges:awardbadge'],
            true,
            tool_requirement::APPROVAL_APPROVAL
        );
    }

    /**
     * Loads the badge or fails with 'not_found'.
     *
     * @param int $badgeid Badge id.
     * @return \core_badges\badge
     */
    private static function badge(int $badgeid): \core_badges\badge {
        global $CFG, $DB;
        require_once($CFG->libdir . '/badgeslib.php');
        if (empty($CFG->enablebadges)) {
            throw new tool_exception('tool_disabled', 'Badges are switched off on this site.');
        }
        if (!$DB->record_exists('badge', ['id' => $badgeid])) {
            throw new tool_exception('not_found', self::ITEM_NOT_FOUND);
        }
        $badge = new \core_badges\badge($badgeid);
        if ((int) $badge->type === BADGE_TYPE_COURSE) {
            if (empty($CFG->badges_allowcoursebadges)) {
                throw new tool_exception('tool_disabled', 'Course badges are switched off on this site.');
            }
            // A badge of a course the user cannot enter or out of the scope of the connector answers as a missing
            // one, without naming the course (review 1127, M4).
            $course = $DB->get_record('course', ['id' => (int) $badge->courseid]);
            if (!$course || !context_filter::is_course_allowed((int) $course->id) || !can_access_course($course, null, '', true)) {
                throw new tool_exception('not_found', self::ITEM_NOT_FOUND);
            }
        }
        return $badge;
    }

    /**
     * The context of the badge.
     *
     * @param array $args Validated arguments.
     * @return \context
     */
    public function resolve_context(array $args): \context {
        return self::badge((int) $args['badge_id'])->get_context();
    }

    /**
     * Checks the badge, the role of the user and the recipient.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call context.
     * @return array [badge, context, recipient, issuer role id, whether the award issues the badge at once]
     */
    private static function plan(array $args, call_context $call): array {
        global $CFG, $DB;
        $badge = self::badge((int) $args['badge_id']);
        $context = $badge->get_context();
        if (!$badge->is_active()) {
            throw new tool_exception('conflict', 'This badge is not available to be awarded.');
        }
        if (empty($badge->criteria[BADGE_CRITERIA_TYPE_MANUAL])) {
            throw new tool_exception('conflict', 'This badge has no manual award.');
        }
        $accepted = array_map('intval', array_keys($badge->criteria[BADGE_CRITERIA_TYPE_MANUAL]->params));
        $held = array_map(fn($assignment) => (int) $assignment->roleid, get_user_roles($context, (int) $call->user->id));
        $roles = array_values(array_intersect($accepted, $held));
        if (!$roles) {
            throw new tool_exception('permission_denied', 'None of your roles here may award this badge.');
        }
        $userid = (int) $args['user_id'];
        if ($userid === (int) $call->user->id || is_siteadmin($userid)) {
            throw new tool_exception('not_found', self::NO_RECIPIENT);
        }
        if ((int) $badge->type === BADGE_TYPE_COURSE) {
            $course = get_course((int) $badge->courseid);
            $coursecontext = \context_course::instance($course->id);
            $visible = people::visible_enrolled($course, $coursecontext, $call->user);
            $user = $visible[$userid] ?? null;
            // As the award page of the core (get_enrolled_sql(..., 'moodle/badges:earnbadge', 0, true)): only an
            // active enrolment, even when the caller sees suspended participants (review 3).
            $user = $user && is_enrolled($coursecontext, $user, '', true) ? $user : null;
        } else {
            $user = $DB->get_record('user', ['id' => $userid, 'deleted' => 0, 'mnethostid' => $CFG->mnet_localhost_id]);
            $user = $user && !isguestuser($user) && empty($user->suspended) ? $user : null;
        }
        // A person whose roles may not earn badges here gets none, in a course or on the site (review 3).
        if (!$user || !has_capability('moodle/badges:earnbadge', $context, $user)) {
            throw new tool_exception('not_found', self::NO_RECIPIENT);
        }
        if ($badge->is_issued($userid)) {
            throw new tool_exception('conflict', 'This person already has this badge: nothing to change.');
        }
        // The award selector of the core leaves out whoever already has a manual award of the role: the award is made
        // with the first role of the user that has not awarded the badge to this person yet.
        $awarded = array_map('intval', $DB->get_fieldset_select(
            'badge_manual_award',
            'issuerrole',
            'badgeid = :badgeid AND recipientid = :userid',
            ['badgeid' => (int) $badge->id, 'userid' => $userid]
        ));
        $pending = array_values(array_diff($roles, $awarded));
        if (!$pending) {
            throw new tool_exception('conflict', 'Your manual award of this badge to this person is already recorded: '
                . 'nothing to change. The badge is issued when its other criteria are met.');
        }
        return [$badge, $context, $user, $pending[0], self::issues_now($badge, $userid, $pending[0], $awarded)];
    }

    /**
     * Whether recording the manual award issues the badge at once, as the review of the core would decide
     * (badges_award_handle_manual_criteria_review(): the manual criterion, then the overall one).
     *
     * @param \core_badges\badge $badge Badge.
     * @param int $userid Recipient.
     * @param int $roleid Role of the award.
     * @param int[] $awarded Roles whose manual award the recipient already has.
     * @return bool
     */
    private static function issues_now(\core_badges\badge $badge, int $userid, int $roleid, array $awarded): bool {
        global $DB;
        $manual = $badge->criteria[BADGE_CRITERIA_TYPE_MANUAL];
        $needed = array_map('intval', array_keys($manual->params));
        if ((int) $manual->method === BADGE_CRITERIA_AGGREGATION_ALL && array_diff($needed, array_merge($awarded, [$roleid]))) {
            return false;
        }
        $overall = $badge->criteria[BADGE_CRITERIA_TYPE_OVERALL] ?? null;
        if (!$overall || (int) $overall->method !== BADGE_CRITERIA_AGGREGATION_ALL) {
            return true;
        }
        foreach ($badge->criteria as $type => $criterion) {
            if ((int) $type === BADGE_CRITERIA_TYPE_OVERALL || (int) $type === BADGE_CRITERIA_TYPE_MANUAL) {
                continue;
            }
            if (!$DB->record_exists('badge_criteria_met', ['critid' => (int) $criterion->id, 'userid' => $userid])) {
                return false;
            }
        }
        return true;
    }

    /**
     * Description of the change.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call context.
     * @return string|null
     */
    public function preview(array $args, call_context $call): ?string {
        global $DB;
        [$badge, $context, $user, $roleid, $issues] = self::plan($args, $call);
        $role = $DB->get_record('role', ['id' => $roleid], '*', MUST_EXIST);
        $text = "Award the badge '" . self::label(format_string($badge->name, true, ['context' => $context])) . "' to "
            . people::name($user, $context) . ", as '" . self::label(role_get_name($role, $context)) . "'.";
        return $text . ($issues
            ? ' Now: not awarded; after the change: awarded. The person is notified as the site does for any badge.'
            : ' Now: not awarded. This records your manual award; the badge is issued only when its other criteria '
                . 'are also met, and the person is notified then.');
    }

    /**
     * Awards the badge through the core.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call context.
     * @return tool_result
     */
    public function execute(array $args, call_context $call): tool_result {
        global $CFG;
        [$badge, $context, $user, $roleid] = self::plan($args, $call);
        require_capability('moodle/badges:awardbadge', $context);
        if (class_exists('\core_badges\award_manager')) {
            $done = \core_badges\award_manager::process_manual_award($user->id, $call->user->id, $roleid, $badge->id);
        } else {
            require_once($CFG->dirroot . '/badges/lib/awardlib.php');
            $done = process_manual_award($user->id, $call->user->id, $roleid, $badge->id);
        }
        if (!$done) {
            throw new tool_exception('conflict', 'The badge could not be awarded.');
        }
        badges_award_handle_manual_criteria_review((object) [
            'crit' => $badge->criteria[BADGE_CRITERIA_TYPE_MANUAL],
            'userid' => (int) $user->id,
        ]);
        return new tool_result([
            'badge_id' => (int) $badge->id,
            'user_id' => (int) $user->id,
            'awarded' => (new \core_badges\badge((int) $badge->id))->is_issued((int) $user->id),
        ], 1, null, 'badge', (int) $badge->id);
    }

    /**
     * Output fields.
     *
     * @param string $profile Profile.
     * @return array
     */
    public static function output_fields(string $profile): array {
        return ['badge_id', 'user_id', 'awarded'];
    }
}
