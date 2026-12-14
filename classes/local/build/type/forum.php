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

namespace local_pluginiaconnect\local\build\type;

use local_pluginiaconnect\local\build\dates;
use local_pluginiaconnect\local\tool\tool_exception;

/**
 * Forum (mod_forum) as a type of the course-building connection (amendment 4, section 3.2).
 *
 * The values end up in forum_add_instance() / forum_update_instance(), as from the activity form: type, subscription
 * mode, attachments, completion conditions, due and cut-off dates and the whole-forum grade (points). Ratings, RSS and
 * posting thresholds keep the values of the site or the stored ones. A forum of the type 'single' starts with one
 * discussion made from its description, as in the core; announcements and social forums can be changed but no forum
 * changes from or to those types or 'single'. Verified against Moodle 4.5 and 5.3 (same functions in both).
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class forum extends \local_pluginiaconnect\extension\activity_type {
    /** @var string[] Forum types that can be created (no announcements, no social). */
    private const TYPES = ['general', 'eachuser', 'single', 'qanda', 'blog'];

    /** @var int[] Subscription name => FORUM_*SUBSCRIBE (choose, force, initial, disallow). */
    private const SUBSCRIPTION = ['optional' => 0, 'forced' => 1, 'auto' => 2, 'disabled' => 3];

    /** @var int[] Numbers of attachments the form offers. */
    private const ATTACHMENTS = [0, 1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 20, 50, 100];

    /** @var int Highest number for a completion condition. */
    private const MAX_COMPLETION = 1000;

    /** @var string[] Completion condition => field of the forum. */
    private const COMPLETION = ['completion_posts' => 'completionposts', 'completion_discussions' => 'completiondiscussions',
        'completion_replies' => 'completionreplies'];

    /**
     * Module name.
     *
     * @return string
     */
    public static function modname(): string {
        return 'forum';
    }

    /**
     * Short English title.
     *
     * @return string
     */
    public static function title(): string {
        return 'Forum';
    }

    /**
     * English guidance for an instructional designer.
     *
     * @return string
     */
    public static function purpose(): string {
        return 'Asynchronous discussion among students and teachers: debates, questions and answers, sharing work, '
            . "reflections. Use 'qanda' when each student must post before seeing the others, 'single' for one focused "
            . "discussion, 'eachuser' when every student opens exactly one thread and 'blog' for a blog-like format. "
            . 'It can be graded as a whole and require a number of posts to be completed.';
    }

    /**
     * JSON schema of the fields under 'settings'.
     *
     * @return array
     */
    public static function settings_schema(): array {
        $count = static fn(string $what): array => [
            'type' => 'integer', 'minimum' => 0, 'maximum' => self::MAX_COMPLETION,
            'description' => "Completion condition (mode 'auto'): number of {$what} the student must make; 0 turns it off.",
        ];
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'forum_type' => [
                    'type' => 'string', 'enum' => self::TYPES,
                    'description' => "general: standard forum for general use (default); eachuser: each person posts one "
                        . "discussion; single: a single simple discussion, opened with the description; qanda: students "
                        . "must post before seeing the others; blog: standard forum displayed in a blog-like format. It "
                        . "cannot change from or to 'single'.",
                ],
                'subscription' => [
                    'type' => 'string', 'enum' => array_keys(self::SUBSCRIPTION),
                    'description' => 'optional: each person chooses; forced: everybody, always; auto: everybody at first, '
                        . 'each person can unsubscribe; disabled: nobody. Default: the setting of the site.',
                ],
                'max_attachments' => [
                    'type' => 'integer', 'enum' => self::ATTACHMENTS, 'minimum' => 0, 'maximum' => 100,
                    'description' => 'Most files per post (0 = no attachments). Default: the setting of the site.',
                ],
                'completion_posts' => $count('posts (discussions or replies)'),
                'completion_discussions' => $count('discussions'),
                'completion_replies' => $count('replies'),
                'due_date' => [
                    'type' => 'string', 'maxLength' => 40,
                    'description' => 'Date by which posts are expected (ISO 8601 with time zone), shown in the calendar; '
                        . 'posting is still possible after it. Empty string for none.',
                ],
                'cutoff_date' => [
                    'type' => 'string', 'maxLength' => 40,
                    'description' => 'Date after which nobody can post (ISO 8601 with time zone); not before the due date. '
                        . 'Empty string for none.',
                ],
                'grade' => [
                    'type' => 'integer', 'minimum' => 0, 'maximum' => 10000,
                    'description' => 'Whole-forum grade: maximum points a teacher gives each student for their '
                        . 'participation (0 = not graded, the default). At most the maximum grade of the site.',
                ],
            ],
        ];
    }

    /**
     * Checks the dates and the grade.
     *
     * @param array $settings Settings sent.
     * @param \stdClass $course Course.
     * @return void
     */
    public function validate(array $settings, \stdClass $course): void {
        global $CFG;
        $due = array_key_exists('due_date', $settings) ? dates::parse((string) $settings['due_date'], 'due_date') : 0;
        $cutoff = array_key_exists('cutoff_date', $settings) ? dates::parse((string) $settings['cutoff_date'], 'cutoff_date')
            : 0;
        if ($due && $cutoff && $cutoff < $due) {
            throw new tool_exception('validation_error', 'cutoff_date: cannot be before the due date.');
        }
        $maxgrade = (int) ($CFG->gradepointmax ?? 100);
        if (!empty($settings['grade']) && (int) $settings['grade'] > $maxgrade) {
            throw new tool_exception('validation_error', "grade: the maximum grade of this site is {$maxgrade}.");
        }
    }

    /**
     * Writes the settings into the data of forum_add_instance() / forum_update_instance().
     *
     * @param array $settings Settings sent.
     * @param \stdClass $moduleinfo Module data.
     * @param \stdClass $course Course.
     * @param \cm_info|null $cm Existing module on an update.
     * @return void
     */
    public function to_moduleinfo(array $settings, \stdClass $moduleinfo, \stdClass $course, ?\cm_info $cm): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/forum/lib.php');
        if ($cm) {
            // Start from what is stored: forum_update_instance() writes the whole row from the data it receives.
            $record = $DB->get_record('forum', ['id' => $cm->instance], '*', MUST_EXIST);
            foreach ((array) $record as $field => $value) {
                if (
                    !in_array($field, ['id', 'course', 'name', 'intro', 'introformat', 'timemodified'], true)
                        && !property_exists($moduleinfo, $field)
                ) {
                    $moduleinfo->$field = $value;
                }
            }
            // As data_preprocessing() of the form: without it, the rating period would be cleared.
            if (!property_exists($moduleinfo, 'ratingtime')) {
                $moduleinfo->ratingtime = !empty($record->assesstimestart) || !empty($record->assesstimefinish) ? 1 : 0;
            }
            if (
                array_key_exists('forum_type', $settings) && $settings['forum_type'] !== $record->type
                    && (in_array($record->type, ['single', 'news', 'social'], true) || $settings['forum_type'] === 'single')
            ) {
                throw new tool_exception('validation_error', "forum_type: a forum of the type '{$record->type}' cannot "
                    . "become '{$settings['forum_type']}'.");
            }
        } else {
            $tracking = (int) ($CFG->forum_trackingtype ?? FORUM_TRACKING_OPTIONAL);
            if (empty($CFG->forum_allowforcedreadtracking) && $tracking === FORUM_TRACKING_FORCED) {
                $tracking = FORUM_TRACKING_OPTIONAL;
            }
            $defaults = [
                'type' => 'general',
                'forcesubscribe' => (int) ($CFG->forum_subscription ?? FORUM_CHOOSESUBSCRIBE),
                'trackingtype' => $tracking,
                'maxbytes' => (int) ($CFG->forum_maxbytes ?? 0),
                'maxattachments' => (int) ($CFG->forum_maxattachments ?? 9),
                'displaywordcount' => 0,
                'rsstype' => 0,
                'rssarticles' => 0,
                'assessed' => 0,
                'scale' => 0,
                'grade_forum' => 0,
                'grade_forum_notify' => 0,
                'duedate' => 0,
                'cutoffdate' => 0,
                'lockdiscussionafter' => 0,
                'blockperiod' => 0,
                'blockafter' => 0,
                'warnafter' => 0,
                'completionposts' => 0,
                'completiondiscussions' => 0,
                'completionreplies' => 0,
            ];
            foreach ($defaults as $field => $value) {
                if (!property_exists($moduleinfo, $field)) {
                    $moduleinfo->$field = $value;
                }
            }
        }
        if (array_key_exists('forum_type', $settings)) {
            $moduleinfo->type = (string) $settings['forum_type'];
        }
        if (array_key_exists('subscription', $settings)) {
            $moduleinfo->forcesubscribe = self::SUBSCRIPTION[$settings['subscription']];
        }
        if (array_key_exists('max_attachments', $settings)) {
            $moduleinfo->maxattachments = (int) $settings['max_attachments'];
        }
        foreach (self::COMPLETION as $setting => $field) {
            if (array_key_exists($setting, $settings)) {
                $moduleinfo->$field = (int) $settings[$setting];
            }
        }
        if (array_key_exists('due_date', $settings)) {
            $moduleinfo->duedate = dates::parse((string) $settings['due_date'], 'due_date');
        }
        if (array_key_exists('cutoff_date', $settings)) {
            $moduleinfo->cutoffdate = dates::parse((string) $settings['cutoff_date'], 'cutoff_date');
        }
        if (!empty($moduleinfo->duedate) && !empty($moduleinfo->cutoffdate) && $moduleinfo->cutoffdate < $moduleinfo->duedate) {
            throw new tool_exception('validation_error', 'cutoff_date: cannot be before the due date.');
        }
        if (array_key_exists('grade', $settings)) {
            $moduleinfo->grade_forum = (int) $settings['grade'];
        }
        // Completion by grade uses the whole-forum grade (grade item 1), as the form does when it is the only grade.
        if (!empty($moduleinfo->completionusegrade) && (!$cm || !empty($moduleinfo->completionunlocked))) {
            if ((int) ($moduleinfo->grade_forum ?? 0) <= 0) {
                throw new tool_exception('validation_error', 'grade: completion by grade needs a whole-forum grade above 0.');
            }
            $moduleinfo->completiongradeitemnumber = 1;
        }
    }

    /**
     * Plain-text summary of the settings sent.
     *
     * @param array $settings Settings sent.
     * @return string[]
     */
    public function describe(array $settings): array {
        $lines = [];
        if (isset($settings['forum_type'])) {
            $lines[] = 'Forum type: ' . $settings['forum_type'] . '.';
        }
        if (isset($settings['subscription'])) {
            $lines[] = 'Subscription: ' . $settings['subscription'] . '.';
        }
        if (isset($settings['max_attachments'])) {
            $lines[] = 'Attachments per post: ' . ((int) $settings['max_attachments'] ?: 'none') . '.';
        }
        $conditions = [];
        foreach (
            ['completion_posts' => 'posts', 'completion_discussions' => 'discussions',
                'completion_replies' => 'replies'] as $setting => $label
        ) {
            if (!empty($settings[$setting])) {
                $conditions[] = (int) $settings[$setting] . ' ' . $label;
            }
        }
        if ($conditions) {
            $lines[] = 'Completed after: ' . implode(', ', $conditions) . '.';
        }
        foreach (['due_date' => 'Due', 'cutoff_date' => 'Cut-off'] as $setting => $label) {
            if (isset($settings[$setting])) {
                try {
                    $lines[] = $label . ': ' . dates::shown(dates::parse((string) $settings[$setting], $setting)) . '.';
                } catch (tool_exception $e) {
                    $lines[] = $label . ': not a valid date.';
                }
            }
        }
        if (isset($settings['grade'])) {
            $lines[] = 'Whole-forum grade: ' . ((int) $settings['grade'] ? 'out of ' . (int) $settings['grade'] : 'none') . '.';
        }
        return $lines;
    }

    /**
     * Current values of the settings. The type of an announcements or social forum is not one of the schema and is left
     * out, as is a subscription or a number of attachments the schema does not offer.
     *
     * @param \cm_info $cm Course module.
     * @return array
     */
    public function current(\cm_info $cm): array {
        global $DB;
        $record = $DB->get_record('forum', ['id' => $cm->instance], '*', MUST_EXIST);
        $current = [];
        if (in_array($record->type, self::TYPES, true)) {
            $current['forum_type'] = (string) $record->type;
        }
        $subscription = array_search((int) $record->forcesubscribe, self::SUBSCRIPTION, true);
        if ($subscription !== false) {
            $current['subscription'] = $subscription;
        }
        if (in_array((int) $record->maxattachments, self::ATTACHMENTS, true)) {
            $current['max_attachments'] = (int) $record->maxattachments;
        }
        foreach (self::COMPLETION as $setting => $field) {
            $current[$setting] = (int) $record->$field;
        }
        $current['due_date'] = (string) dates::iso((int) $record->duedate);
        $current['cutoff_date'] = (string) dates::iso((int) $record->cutoffdate);
        $current['grade'] = max(0, (int) $record->grade_forum);
        return $current;
    }

    /**
     * Whether the forum holds anything of its users: any post (only the opening post of a 'single' forum, which the
     * module writes from the description, does not count) or any whole-forum grade.
     *
     * @param \cm_info $cm Course module.
     * @return bool
     */
    public function has_user_data(\cm_info $cm): bool {
        global $DB;
        $forum = $DB->get_record('forum', ['id' => $cm->instance], 'id, type', MUST_EXIST);
        $exclude = 0;
        if ($forum->type === 'single') {
            $discussions = $DB->get_records('forum_discussions', ['forum' => $forum->id], 'id ASC', 'id, firstpost', 0, 2);
            if (count($discussions) === 1) {
                $exclude = (int) reset($discussions)->firstpost;
            }
        }
        $posts = $DB->count_records_sql(
            'SELECT COUNT(p.id)
               FROM {forum_posts} p
               JOIN {forum_discussions} d ON d.id = p.discussion
              WHERE d.forum = :forum AND p.id <> :exclude',
            ['forum' => $forum->id, 'exclude' => $exclude]
        );
        return $posts > 0 || $DB->record_exists('forum_grades', ['forum' => $forum->id]);
    }
}
