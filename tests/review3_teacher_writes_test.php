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

namespace local_pluginiaconnect;

use core_message\api;
use local_pluginiaconnect\local\guardrail\approval_service;
use local_pluginiaconnect\local\mcp\call_pipeline;
use local_pluginiaconnect\local\policy\scope;
use local_pluginiaconnect\local\urls;
use local_pluginiaconnect\local\user_session;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/local/pluginiaconnect/tests/fixtures/mcp_fixture.php');
require_once($CFG->dirroot . '/local/pluginiaconnect/tests/fixtures/output_schema_check.php');

/**
 * Review 3 of the teacher writes: recipients of badges as strict as the core, summaries that say what really happens,
 * one recipient per reply, open databases, groups mode of calendar events and no approval requests for changes that
 * change nothing.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 *
 * @covers     \local_pluginiaconnect\local\tool\write\award_badge
 * @covers     \local_pluginiaconnect\local\tool\write\set_activity_completion_override
 * @covers     \local_pluginiaconnect\local\tool\write\mark_course_complete_by_role
 * @covers     \local_pluginiaconnect\local\tool\write\reply_my_conversation
 * @covers     \local_pluginiaconnect\local\tool\write\approve_database_entry
 * @covers     \local_pluginiaconnect\local\tool\write\approve_glossary_entry
 * @covers     \local_pluginiaconnect\local\tool\write\set_manual_grade_item_value
 * @covers     \local_pluginiaconnect\local\tool\write\create_course_event
 * @covers     \local_pluginiaconnect\local\tool\write\add_group_member
 * @covers     \local_pluginiaconnect\local\tool\write\assign_group_to_grouping
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\write\award_badge::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\write\set_activity_completion_override::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\write\mark_course_complete_by_role::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\write\reply_my_conversation::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\write\approve_database_entry::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\write\approve_glossary_entry::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\write\set_manual_grade_item_value::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\write\create_course_event::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\write\add_group_member::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\local\tool\write\assign_group_to_grouping::class)]
final class review3_teacher_writes_test extends \advanced_testcase {
    /** @var string[] Tools under test. */
    private const TOOLS = ['award_badge', 'set_activity_completion_override', 'mark_course_complete_by_role',
        'reply_my_conversation', 'approve_database_entry', 'approve_glossary_entry', 'set_manual_grade_item_value',
        'create_course_event', 'add_group_member', 'assign_group_to_grouping'];

    /** @var \stdClass Course with completion. */
    private \stdClass $course;
    /** @var \stdClass Editing teacher. */
    private \stdClass $teacher;
    /** @var \stdClass Non-editing teacher. */
    private \stdClass $tutor;
    /** @var \stdClass Student. */
    private \stdClass $student;

    /**
     * A course with completion, a teacher, a tutor, a student and the tools switched on.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $this->course = $generator->create_course(['fullname' => 'Biology', 'enablecompletion' => 1]);
        $this->teacher = $generator->create_and_enrol($this->course, 'editingteacher', ['firstname' => 'Tess']);
        $this->tutor = $generator->create_and_enrol($this->course, 'teacher', ['firstname' => 'Tom']);
        $this->student = $generator->create_and_enrol($this->course, 'student', ['firstname' => 'Sam',
            'lastname' => 'Stone']);
        \local_pluginiaconnect_mcp_fixture::enable();
        foreach (self::TOOLS as $tool) {
            foreach (['student', 'teacher', 'manager', 'admin'] as $profile) {
                set_config("tool_{$tool}_{$profile}", 1, 'local_pluginiaconnect');
            }
        }
    }

    /**
     * A grant of the extended connection with every scope of the profile.
     *
     * @param \stdClass $user User.
     * @param string $profile Profile.
     * @return \local_pluginiaconnect\local\oauth\grant_context
     */
    private function grant(\stdClass $user, string $profile) {
        [, $grant] = \local_pluginiaconnect_mcp_fixture::grant(
            $user->id,
            $profile,
            scope::max_for_profile($profile),
            ['resource' => urls::resource_for(urls::ENDPOINT_EXTENDED)]
        );
        return $grant;
    }

    /**
     * Runs a tool through the pipeline.
     *
     * @param \stdClass $user User.
     * @param string $tool Tool.
     * @param array $args Arguments.
     * @param string $profile Profile.
     * @param mixed $grant Grant; a fresh one when null.
     * @return \local_pluginiaconnect\local\mcp\pipeline_result
     */
    private function run_tool(\stdClass $user, string $tool, array $args, string $profile = 'teacher', $grant = null) {
        $grant = $grant ?? $this->grant($user, $profile);
        foreach ($args as $key => $value) {
            if (str_ends_with((string) $key, '_id') && is_string($value)) {
                $args[$key] = (int) $value;
            }
        }
        $result = call_pipeline::run($grant, user_session::load($grant), $tool, $args, \core\uuid::generate(), '192.0.2.7');
        \local_pluginiaconnect_output_schema_check::assert_valid($tool, $result->envelope);
        return $result;
    }

    /**
     * Error of a call that must fail: [code, message].
     *
     * @param \stdClass $user User.
     * @param string $tool Tool.
     * @param array $args Arguments.
     * @param string $profile Profile.
     * @return array
     */
    private function error(\stdClass $user, string $tool, array $args, string $profile = 'teacher'): array {
        $result = $this->run_tool($user, $tool, $args, $profile);
        $this->assertTrue($result->iserror, "{$tool} should have failed: " . json_encode($result->envelope));
        return [(string) $result->error_code(), (string) ($result->envelope['error']['message'] ?? '')];
    }

    /**
     * Requests a change that must wait for approval and returns the pending data.
     *
     * @param \stdClass $user User.
     * @param string $tool Tool.
     * @param array $args Arguments.
     * @param string $profile Profile.
     * @param mixed $grant Grant.
     * @return array
     */
    private function request(\stdClass $user, string $tool, array $args, string $profile = 'teacher', $grant = null): array {
        $result = $this->run_tool($user, $tool, $args, $profile, $grant);
        $this->assertFalse($result->iserror, "{$tool}: " . json_encode($result->envelope['error'] ?? null));
        $this->assertSame('approval_pending', $result->envelope['status'], $tool);
        return $result->envelope['data'];
    }

    /**
     * Approves a pending action on the site and returns its outcome.
     *
     * @param \stdClass $user User.
     * @param array $pending Data of the pending answer.
     * @return string
     */
    private function approve(\stdClass $user, array $pending): string {
        $this->setUser($user);
        $action = approval_service::load((int) $pending['action_id'], (int) $user->id);
        $hash = hash('sha256', approval_service::current_summary($action, $user));
        [$outcome] = approval_service::approve((int) $action->id, $user, $hash, \core\uuid::generate(), null);
        $this->setUser(null);
        return $outcome;
    }

    /**
     * Finding 1: the recipient of a badge needs moodle/badges:earnbadge and an active enrolment, as on the award page.
     * Findings 2 and 10: the summary says whether the badge is issued, and a badge already held is refused.
     */
    public function test_award_badge(): void {
        global $CFG, $DB;
        require_once($CFG->libdir . '/badgeslib.php');
        set_config('enablebadges', 1);
        set_config('badges_allowcoursebadges', 1);
        $badges = $this->getDataGenerator()->get_plugin_generator('core_badges');
        $editing = (int) $DB->get_field('role', 'id', ['shortname' => 'editingteacher']);
        $nonediting = (int) $DB->get_field('role', 'id', ['shortname' => 'teacher']);
        $context = \context_course::instance($this->course->id);
        $badge = $badges->create_badge(['type' => BADGE_TYPE_COURSE, 'courseid' => $this->course->id,
            'status' => BADGE_STATUS_ACTIVE]);
        $badges->create_criteria(['badgeid' => $badge->id, 'roleid' => $editing]);
        $args = ['badge_id' => (int) $badge->id, 'user_id' => (int) $this->student->id];

        // A participant whose enrolment is suspended, although the teacher sees suspended participants.
        $suspended = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($suspended->id, $this->course->id, 'student', 'manual', 0, 0, ENROL_USER_SUSPENDED);
        $this->assertTrue(has_capability('moodle/course:viewsuspendedusers', $context, $this->teacher));
        $this->assertSame(
            ['not_found', 'No person with this id who can receive this badge from you was found.'],
            $this->error($this->teacher, 'award_badge', ['user_id' => (int) $suspended->id] + $args)
        );

        // A participant whose role may not earn badges.
        $studentrole = (int) $DB->get_field('role', 'id', ['shortname' => 'student']);
        assign_capability('moodle/badges:earnbadge', CAP_PROHIBIT, $studentrole, $context->id, true);
        $this->assertSame('not_found', $this->error($this->teacher, 'award_badge', $args)[0]);
        assign_capability('moodle/badges:earnbadge', CAP_INHERIT, $studentrole, $context->id, true);

        // The only criterion: issued at once, as the summary says.
        $pending = $this->request($this->teacher, 'award_badge', $args);
        $this->assertStringContainsString('after the change: awarded', $pending['summary']);
        $this->assertSame('executed', $this->approve($this->teacher, $pending));
        $this->resetDebugging();
        $this->assertTrue($DB->record_exists('badge_issued', ['badgeid' => $badge->id, 'userid' => $this->student->id]));
        // Held already: nothing to change, and no pending action.
        $actions = $DB->count_records('local_pluginiaconnect_action');
        [$code, $message] = $this->error($this->teacher, 'award_badge', $args);
        $this->assertSame('conflict', $code);
        $this->assertStringContainsString('nothing to change', $message);
        $this->assertSame($actions, $DB->count_records('local_pluginiaconnect_action'));

        // Manual award needing every listed role while the teacher holds one: recorded, not issued, and said so.
        $both = $badges->create_badge(['type' => BADGE_TYPE_COURSE, 'courseid' => $this->course->id,
            'status' => BADGE_STATUS_ACTIVE]);
        \award_criteria::build(['badgeid' => $both->id, 'criteriatype' => BADGE_CRITERIA_TYPE_OVERALL])
            ->save(['agg' => BADGE_CRITERIA_AGGREGATION_ALL]);
        \award_criteria::build(['badgeid' => $both->id, 'criteriatype' => BADGE_CRITERIA_TYPE_MANUAL])
            ->save(['role_' . $editing => $editing, 'role_' . $nonediting => $nonediting,
                'agg' => BADGE_CRITERIA_AGGREGATION_ALL]);
        $args = ['badge_id' => (int) $both->id, 'user_id' => (int) $this->student->id];
        $pending = $this->request($this->teacher, 'award_badge', $args);
        $this->assertStringContainsString('the badge is issued only when its other criteria are also met', $pending['summary']);
        $this->assertStringNotContainsString('after the change: awarded', $pending['summary']);
        $this->assertSame('executed', $this->approve($this->teacher, $pending));
        $this->assertFalse($DB->record_exists('badge_issued', ['badgeid' => $both->id, 'userid' => $this->student->id]));
        $this->assertTrue($DB->record_exists('badge_manual_award', ['badgeid' => $both->id,
            'recipientid' => $this->student->id, 'issuerrole' => $editing]));
        // The same award again changes nothing.
        $this->assertSame('conflict', $this->error($this->teacher, 'award_badge', $args)[0]);
        // The tutor's role, allowed to award here, completes it: issued at once.
        foreach (['local/pluginiaconnect:write', 'moodle/badges:awardbadge'] as $capability) {
            assign_capability($capability, CAP_ALLOW, $nonediting, $context->id, true);
        }
        \local_pluginiaconnect\local\policy\eligibility::invalidate_all();
        $pending = $this->request($this->tutor, 'award_badge', $args);
        $this->assertStringContainsString('after the change: awarded', $pending['summary']);
        $this->assertSame('executed', $this->approve($this->tutor, $pending));
        $this->resetDebugging();
        $this->assertTrue($DB->record_exists('badge_issued', ['badgeid' => $both->id, 'userid' => $this->student->id]));
    }

    /**
     * Findings 3, 4 and 10: a failed completion is shown and not "completed" again; untracked students are refused; a
     * request for the current state is refused.
     */
    public function test_set_activity_completion_override(): void {
        global $CFG, $DB;
        require_once($CFG->libdir . '/completionlib.php');
        $page = $this->getDataGenerator()->create_module('page', ['course' => $this->course->id,
            'completion' => COMPLETION_TRACKING_MANUAL]);
        $args = ['cm_id' => (int) $page->cmid, 'user_id' => (int) $this->student->id];

        // Not completed: asking for "not completed" changes nothing.
        [$code, $message] = $this->error($this->teacher, 'set_activity_completion_override', ['completed' => false] + $args);
        $this->assertSame('conflict', $code);
        $this->assertStringContainsString('already not completed', $message);

        // Completed, failed: shown as such, "completed" refused, "not completed" accepted.
        $DB->insert_record('course_modules_completion', (object) ['coursemoduleid' => $page->cmid,
            'userid' => $this->student->id, 'completionstate' => COMPLETION_COMPLETE_FAIL, 'timemodified' => time()]);
        \cache::make('core', 'completion')->purge();
        [$code, $message] = $this->error($this->teacher, 'set_activity_completion_override', ['completed' => true] + $args);
        $this->assertSame('conflict', $code);
        $this->assertStringContainsString('completed, failed', $message);
        $pending = $this->request($this->teacher, 'set_activity_completion_override', ['completed' => false] + $args);
        $this->assertStringContainsString('Currently completed, failed.', $pending['summary']);

        // A student whose completion is not tracked.
        $studentrole = (int) $DB->get_field('role', 'id', ['shortname' => 'student']);
        assign_capability(
            'moodle/course:isincompletionreports',
            CAP_PROHIBIT,
            $studentrole,
            \context_course::instance($this->course->id)->id,
            true
        );
        [$code, $message] = $this->error($this->teacher, 'set_activity_completion_override', ['completed' => false] + $args);
        $this->assertSame('conflict', $code);
        $this->assertStringContainsString('not tracked', $message);
    }

    /**
     * Findings 5 and 10: course_completed is documented as recalculated later, and a criterion already done is refused.
     */
    public function test_mark_course_complete_by_role(): void {
        global $DB;
        $schema = \local_pluginiaconnect\local\tool\write\mark_course_complete_by_role::definition()->dataschema;
        $this->assertStringContainsString('cron', $schema['properties']['course_completed']['description']);

        $role = (int) $DB->get_field('role', 'id', ['shortname' => 'editingteacher']);
        $DB->insert_record('course_completion_criteria', (object) ['course' => $this->course->id,
            'criteriatype' => COMPLETION_CRITERIA_TYPE_ROLE, 'role' => $role]);
        $args = ['course_id' => (int) $this->course->id, 'user_id' => (int) $this->student->id];
        $pending = $this->request($this->teacher, 'mark_course_complete_by_role', $args);
        $this->assertStringContainsString('Currently not done.', $pending['summary']);
        $this->assertStringContainsString('next recalculates completion', $pending['summary']);
        $this->assertSame('executed', $this->approve($this->teacher, $pending));
        [$code, $message] = $this->error($this->teacher, 'mark_course_complete_by_role', $args);
        $this->assertSame('conflict', $code);
        $this->assertStringContainsString('nothing to change', $message);
    }

    /**
     * Finding 6: a reply goes to one person only; group conversations are refused before anything is sent.
     */
    public function test_reply_only_in_individual_conversations(): void {
        global $DB;
        set_config('messaging', 1);
        $admin = $this->getDataGenerator()->create_user(['firstname' => 'Ada']);
        set_config('siteadmins', get_config('core', 'siteadmins') . ',' . $admin->id);
        $this->getDataGenerator()->enrol_user($admin->id, $this->course->id, 'teacher');
        $group = api::create_conversation(
            api::MESSAGE_CONVERSATION_TYPE_GROUP,
            [$admin->id, $this->student->id, $this->tutor->id],
            'Lab group',
            api::MESSAGE_CONVERSATION_ENABLED,
            'core_group',
            'groups',
            1,
            (int) \context_course::instance($this->course->id)->id
        );
        [$code, $message] = $this->error(
            $admin,
            'reply_my_conversation',
            ['conversation_id' => (int) $group->id, 'message' => 'Hello all'],
            'admin'
        );
        $this->assertSame('conflict', $code);
        $this->assertStringContainsString('group conversation', $message);
        $this->assertSame(0, $DB->count_records('messages', ['conversationid' => $group->id]));
        $this->assertSame(0, $DB->count_records('local_pluginiaconnect_action'));

        $own = api::create_conversation(api::MESSAGE_CONVERSATION_TYPE_INDIVIDUAL, [$admin->id, $this->student->id]);
        api::send_message_to_conversation((int) $this->student->id, (int) $own->id, 'Question', FORMAT_PLAIN);
        $pending = $this->request($admin, 'reply_my_conversation', ['conversation_id' => (int) $own->id,
            'message' => 'Answer'], 'admin');
        $this->assertStringContainsString('with 1 other member(s)', $pending['summary']);
        $this->assertSame(1, \local_pluginiaconnect\local\tool\write\reply_my_conversation::preview_exposure(
            ['conversation_id' => (int) $group->id]
        ));
    }

    /**
     * Findings 7 and 10: a closed database is refused in the plan unless the caller manages entries; the summary names
     * the author; a record already in that state is refused.
     */
    public function test_approve_database_entry(): void {
        global $DB;
        $this->setAdminUser();
        $data = $this->getDataGenerator()->create_module('data', ['course' => $this->course->id, 'approval' => 1,
            'timeavailablefrom' => time() - 2 * DAYSECS, 'timeavailableto' => time() - DAYSECS]);
        $this->setUser(null);
        $record = $DB->insert_record('data_records', (object) ['userid' => $this->student->id, 'groupid' => 0,
            'dataid' => $data->id, 'timecreated' => time(), 'timemodified' => time(), 'approved' => 0]);
        $done = $DB->insert_record('data_records', (object) ['userid' => $this->student->id, 'groupid' => 0,
            'dataid' => $data->id, 'timecreated' => time(), 'timemodified' => time(), 'approved' => 1]);
        $args = ['entry_id' => (int) $record, 'approved' => true];

        // Closed, but the teacher manages entries: as the core, allowed; the summary names the author.
        $pending = $this->request($this->teacher, 'approve_database_entry', $args);
        $this->assertStringContainsString("the record of 'Sam Stone' added on", $pending['summary']);
        $this->assertStringContainsString("in the database '", $pending['summary']);

        // Already approved: nothing to change.
        [$code, $message] = $this->error($this->teacher, 'approve_database_entry', ['entry_id' => (int) $done] + $args);
        $this->assertSame('conflict', $code);
        $this->assertStringContainsString('already approved', $message);

        // Without mod/data:manageentries, a closed database is refused before any request.
        $role = (int) $DB->get_field('role', 'id', ['shortname' => 'editingteacher']);
        assign_capability('mod/data:manageentries', CAP_PROHIBIT, $role, \context_module::instance($data->cmid)->id, true);
        $actions = $DB->count_records('local_pluginiaconnect_action');
        [$code, $message] = $this->error($this->teacher, 'approve_database_entry', $args);
        $this->assertSame('conflict', $code);
        $this->assertStringContainsString('closed', $message);
        $this->assertSame($actions, $DB->count_records('local_pluginiaconnect_action'));
    }

    /**
     * Finding 10: a glossary entry already in the requested state is refused.
     */
    public function test_approve_glossary_entry_already_in_state(): void {
        global $DB;
        $this->setAdminUser();
        $glossary = $this->getDataGenerator()->create_module('glossary', ['course' => $this->course->id]);
        $this->setUser(null);
        $entry = $DB->insert_record('glossary_entries', (object) ['glossaryid' => $glossary->id,
            'userid' => $this->student->id, 'concept' => 'Cell', 'definition' => 'Unit of life',
            'definitionformat' => FORMAT_HTML, 'definitiontrust' => 0, 'attachment' => '', 'timecreated' => time(),
            'timemodified' => time(), 'teacherentry' => 0, 'sourceglossaryid' => 0, 'usedynalink' => 0,
            'casesensitive' => 0, 'fullmatch' => 0, 'approved' => 1]);
        [$code, $message] = $this->error($this->teacher, 'approve_glossary_entry', ['entry_id' => (int) $entry,
            'approved' => true]);
        $this->assertSame('conflict', $code);
        $this->assertStringContainsString('already approved', $message);
        $pending = $this->request($this->teacher, 'approve_glossary_entry', ['entry_id' => (int) $entry, 'approved' => false]);
        $this->assertStringContainsString('Currently approved', $pending['summary']);
    }

    /**
     * Findings 8 and 10: the summary shows the grade as stored, says when a formula is overridden, and the same grade
     * again is refused.
     */
    public function test_set_manual_grade_item_value(): void {
        global $CFG, $DB;
        require_once($CFG->libdir . '/gradelib.php');
        $item = $this->getDataGenerator()->create_grade_item(['courseid' => $this->course->id, 'itemtype' => 'manual',
            'itemname' => 'Oral exam', 'grademax' => 10, 'grademin' => 0]);
        $args = ['grade_item_id' => (int) $item->id, 'user_id' => (int) $this->student->id, 'grade' => 7.125];
        $pending = $this->request($this->teacher, 'set_manual_grade_item_value', $args);
        $this->assertStringContainsString("to 7.125 (from no grade; range 0 to 10).", $pending['summary']);
        $this->assertStringNotContainsString('formula', $pending['summary']);
        $this->assertSame('executed', $this->approve($this->teacher, $pending));
        $this->assertEquals(7.125, $DB->get_field('grade_grades', 'finalgrade', ['itemid' => $item->id,
            'userid' => $this->student->id]));
        [$code, $message] = $this->error($this->teacher, 'set_manual_grade_item_value', $args);
        $this->assertSame('conflict', $code);
        $this->assertStringContainsString('nothing to change', $message);

        // A manual item calculated by a formula: the summary says the calculated grade becomes an override.
        $calculated = $this->getDataGenerator()->create_grade_item(['courseid' => $this->course->id,
            'itemtype' => 'manual', 'itemname' => 'Formula', 'grademax' => 10, 'grademin' => 0]);
        $DB->set_field('grade_items', 'calculation', '=5', ['id' => $calculated->id]);
        $pending = $this->request(
            $this->teacher,
            'set_manual_grade_item_value',
            ['grade_item_id' => (int) $calculated->id] + $args
        );
        $this->assertStringContainsString('calculated by a formula', $pending['summary']);
    }

    /**
     * Finding 9: no group events in a course forced to work without groups.
     */
    public function test_group_event_needs_groups_mode(): void {
        $generator = $this->getDataGenerator();
        $forced = $generator->create_course(['groupmode' => NOGROUPS, 'groupmodeforce' => 1]);
        $generator->enrol_user($this->teacher->id, $forced->id, 'editingteacher');
        $group = $generator->create_group(['courseid' => (int) $forced->id]);
        $args = ['course_id' => (int) $forced->id, 'group_id' => (int) $group->id, 'name' => 'Trip',
            'start' => '2027-03-01T10:00:00+01:00'];
        [$code, $message] = $this->error($this->teacher, 'create_course_event', $args);
        $this->assertSame('conflict', $code);
        $this->assertStringContainsString('without groups', $message);
        // The course calendar of the same course is still open.
        unset($args['group_id']);
        $this->request($this->teacher, 'create_course_event', $args);
        // A course in "No groups" without forcing lets activities use groups: group events are accepted, as in the core.
        $free = $generator->create_course(['groupmode' => NOGROUPS, 'groupmodeforce' => 0]);
        $generator->enrol_user($this->teacher->id, $free->id, 'editingteacher');
        $group = $generator->create_group(['courseid' => (int) $free->id]);
        $this->request($this->teacher, 'create_course_event', ['course_id' => (int) $free->id,
            'group_id' => (int) $group->id] + $args);
    }

    /**
     * Finding 10: memberships that already exist are refused without a pending action, and an idempotent replay of an
     * executed request still returns the stored answer.
     */
    public function test_group_changes_that_change_nothing(): void {
        global $DB;
        $group = $this->getDataGenerator()->create_group(['courseid' => (int) $this->course->id, 'name' => 'Group A']);
        $args = ['group_id' => (int) $group->id, 'user_id' => (int) $this->student->id];
        $grant = $this->grant($this->teacher, 'teacher');
        $keyed = $args + ['idempotency_key' => 'review3-member-1'];
        $pending = $this->request($this->teacher, 'add_group_member', $keyed, 'teacher', $grant);
        $this->assertSame('executed', $this->approve($this->teacher, $pending));
        $this->assertTrue(groups_is_member($group->id, $this->student->id));
        // The replay with the same key returns the stored answer, not a conflict.
        $replay = $this->run_tool($this->teacher, 'add_group_member', $keyed, 'teacher', $grant);
        $this->assertFalse($replay->iserror, json_encode($replay->envelope));
        $this->assertSame((int) $pending['action_id'], (int) $replay->envelope['data']['action_id']);
        // A new request for the same membership changes nothing.
        $actions = $DB->count_records('local_pluginiaconnect_action');
        [$code, $message] = $this->error($this->teacher, 'add_group_member', $args);
        $this->assertSame('conflict', $code);
        $this->assertStringContainsString('already a member', $message);
        $this->assertSame($actions, $DB->count_records('local_pluginiaconnect_action'));

        $grouping = $this->getDataGenerator()->create_grouping(['courseid' => (int) $this->course->id]);
        $args = ['group_id' => (int) $group->id, 'grouping_id' => (int) $grouping->id];
        $pending = $this->request($this->teacher, 'assign_group_to_grouping', $args);
        $this->assertStringContainsString('Currently not in it.', $pending['summary']);
        $this->assertSame('executed', $this->approve($this->teacher, $pending));
        [$code, $message] = $this->error($this->teacher, 'assign_group_to_grouping', $args);
        $this->assertSame('conflict', $code);
        $this->assertStringContainsString('already in the grouping', $message);
    }
}
