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

namespace local_pluginiaconnect\local\mcp;

use local_pluginiaconnect\extension\loader;
use local_pluginiaconnect\local\oauth\grant_context;
use local_pluginiaconnect\local\tool\build;
use local_pluginiaconnect\local\tool\read;
use local_pluginiaconnect\local\urls;
use local_pluginiaconnect\local\tool\write;

/**
 * The closed catalogue of tools: a static map from tool name to class, plus the tools that the
 * whitelisted Pluginia plugins declare and the extension loader accepts (amendment 2, D19).
 *
 * Nothing outside them can be called. A published name never changes its
 * meaning; a tool that changes incompatibly gets a new name.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class tool_registry {
    /** @var string Version of the catalogue format written to catalog/tools.json. */
    public const CATALOG_FORMAT = '1';

    /** @var array Tool name => class. Order is the order of tools/list. */
    private const TOOLS = [
        'get_connection_info' => read\get_connection_info::class,
        'list_my_courses' => read\list_my_courses::class,
        'search_courses' => read\search_courses::class,
        'get_course_outline' => read\get_course_outline::class,
        'list_upcoming_deadlines' => read\list_upcoming_deadlines::class,
        'get_assignment_details' => read\get_assignment_details::class,
        'list_course_announcements' => read\list_course_announcements::class,
        'get_my_grades' => read\get_my_grades::class,
        'get_my_course_progress' => read\get_my_course_progress::class,
        'list_course_participants' => read\list_course_participants::class,
        'list_submissions_to_grade' => read\list_submissions_to_grade::class,
        'get_submission' => read\get_submission::class,
        'get_course_grade_summary' => read\get_course_grade_summary::class,
        'get_course_completion_report' => read\get_course_completion_report::class,
        'list_inactive_participants' => read\list_inactive_participants::class,
        'list_categories' => read\list_categories::class,
        'get_course_enrolment_summary' => read\get_course_enrolment_summary::class,
        'find_users' => read\find_users::class,
        'get_site_status' => read\get_site_status::class,
        'list_scheduled_tasks' => read\list_scheduled_tasks::class,
        'list_installed_plugins' => read\list_installed_plugins::class,
        'get_pending_action_status' => read\get_pending_action_status::class,
        // Version 0.3.0, amendment 2, block C: reports, forums and site diagnostics. Off by default (D23).
        'get_course_activity_log' => read\get_course_activity_log::class,
        'get_activity_participation_report' => read\get_activity_participation_report::class,
        'get_activity_completion_report' => read\get_activity_completion_report::class,
        'get_quiz_attempts_report' => read\get_quiz_attempts_report::class,
        'get_course_progress_summary' => read\get_course_progress_summary::class,
        'list_overdue_submissions' => read\list_overdue_submissions::class,
        'list_course_forums' => read\list_course_forums::class,
        'list_forum_discussions' => read\list_forum_discussions::class,
        'get_forum_discussion' => read\get_forum_discussion::class,
        'get_forum_participation_summary' => read\get_forum_participation_summary::class,
        'get_site_activity_summary' => read\get_site_activity_summary::class,
        'list_failed_tasks' => read\list_failed_tasks::class,
        'get_site_checks' => read\get_site_checks::class,
        // Amendment 3, C.1: reports of the platform. Off by default (D23).
        'list_custom_reports' => read\list_custom_reports::class,
        'get_custom_report_rows' => read\get_custom_report_rows::class,
        'describe_report_sources' => read\describe_report_sources::class,
        'get_system_report_rows' => read\get_system_report_rows::class,
        'get_course_activity_views' => read\get_course_activity_views::class,
        'get_backup_status' => read\get_backup_status::class,
        'list_course_insights' => read\list_course_insights::class,
        'get_ai_usage_report' => read\get_ai_usage_report::class,
        // Amendment 3, C.3: teacher reads with existing scopes. Off by default (D23).
        'list_course_groups' => read\list_course_groups::class,
        'list_assignment_status' => read\list_assignment_status::class,
        'get_gradebook_matrix' => read\get_gradebook_matrix::class,
        'get_course_completion_criteria' => read\get_course_completion_criteria::class,
        // Amendment 3, C.2: student reads, only the user's own data or what the course shows them. Off by default (D23).
        'list_my_calendar_events' => read\list_my_calendar_events::class,
        'get_my_assignment_status' => read\get_my_assignment_status::class,
        'list_my_quiz_attempts' => read\list_my_quiz_attempts::class,
        'get_activity_content' => read\get_activity_content::class,
        'list_course_contacts' => read\list_course_contacts::class,
        'search_glossary' => read\search_glossary::class,
        'get_my_activity_results' => read\get_my_activity_results::class,
        'list_my_badges' => read\list_my_badges::class,
        'list_my_learning_plans' => read\list_my_learning_plans::class,
        // Amendment 3, C.4: teacher reads of the extended connection (D31). Off by default (D23).
        'get_student_grade_report' => read\get_student_grade_report::class,
        'get_grade_history' => read\get_grade_history::class,
        'get_assignment_grading_form' => read\get_assignment_grading_form::class,
        'get_choice_responses' => read\get_choice_responses::class,
        'get_h5p_attempts_report' => read\get_h5p_attempts_report::class,
        // Amendment 3, C.4, fourth batch (encargo 1126-04): activity reports of the teacher. Extended, off (D23).
        'get_lesson_attempts_overview' => read\get_lesson_attempts_overview::class,
        'get_scorm_attempts_report' => read\get_scorm_attempts_report::class,
        'get_workshop_overview' => read\get_workshop_overview::class,
        'get_feedback_analysis' => read\get_feedback_analysis::class,
        'list_pending_entries' => read\list_pending_entries::class,
        'list_course_badges' => read\list_course_badges::class,
        'get_student_competencies' => read\get_student_competencies::class,
        'get_participant_profile' => read\get_participant_profile::class,
        'list_course_notes' => read\list_course_notes::class,
        // Amendment 3, C.4, fourth batch: reads of the manager. Extended, off (D23).
        'list_category_courses' => read\list_category_courses::class,
        'list_course_requests' => read\list_course_requests::class,
        'get_course_custom_fields' => read\get_course_custom_fields::class,
        'list_course_enrolment_methods' => read\list_course_enrolment_methods::class,
        'list_course_role_assignments' => read\list_course_role_assignments::class,
        'list_cohorts' => read\list_cohorts::class,
        'list_cohort_members' => read\list_cohort_members::class,
        'get_user_overview' => read\get_user_overview::class,
        'list_site_badges' => read\list_site_badges::class,
        'list_competency_frameworks' => read\list_competency_frameworks::class,
        // Amendment 3, C.4, fourth batch: reads of the administrator. Extended, off (D23).
        'get_config_change_log' => read\get_config_change_log::class,
        'get_available_updates' => read\get_available_updates::class,
        'get_cron_status' => read\get_cron_status::class,
        'get_site_configuration_summary' => read\get_site_configuration_summary::class,
        'list_unconfirmed_users' => read\list_unconfirmed_users::class,
        'list_never_logged_in_users' => read\list_never_logged_in_users::class,
        'list_site_admins' => read\list_site_admins::class,
        'get_user_security_state' => read\get_user_security_state::class,
        'list_monitor_rules' => read\list_monitor_rules::class,
        'list_prediction_models' => read\list_prediction_models::class,
        // Amendment 3, C.4, fifth batch (encargo 1126-05): the last reads, and the status of the approvals of the
        // extended connection. Extended, off (D23).
        'list_my_notifications' => read\list_my_notifications::class,
        'list_data_requests' => read\list_data_requests::class,
        'get_policy_acceptance_summary' => read\get_policy_acceptance_summary::class,
        'get_accessibility_summary' => read\get_accessibility_summary::class,
        'get_extended_action_status' => read\get_extended_action_status::class,
        'save_assignment_grade' => write\save_assignment_grade::class,
        'post_course_announcement' => write\post_course_announcement::class,
        'send_message_to_participants' => write\send_message_to_participants::class,
        'set_activity_visibility' => write\set_activity_visibility::class,
        'update_assignment_dates' => write\update_assignment_dates::class,
        'enrol_users_in_course' => write\enrol_users_in_course::class,
        'set_enrolment_status' => write\set_enrolment_status::class,
        'create_course' => write\create_course::class,
        'set_user_suspension' => write\set_user_suspension::class,
        'post_forum_discussion' => write\post_forum_discussion::class,
        'reply_to_forum_post' => write\reply_to_forum_post::class,
        // Amendment 3, C.1.4: the only write of the reports, scope reports.write. Off by default (D23).
        'create_custom_report' => write\create_custom_report::class,
        // Amendment 3, C.5, fourth batch: writes of the extended connection, always with approval on the site. Off (D23).
        'approve_glossary_entry' => write\approve_glossary_entry::class,
        'approve_database_entry' => write\approve_database_entry::class,
        'create_cohort' => write\create_cohort::class,
        'add_cohort_member' => write\add_cohort_member::class,
        // Amendment 3, C.5, fifth batch (encargo 1126-05): writes of the teacher and enrolment dates. Approval, off.
        'create_group' => write\create_group::class,
        'add_group_member' => write\add_group_member::class,
        'create_grouping' => write\create_grouping::class,
        'assign_group_to_grouping' => write\assign_group_to_grouping::class,
        'set_activity_completion_override' => write\set_activity_completion_override::class,
        'mark_course_complete_by_role' => write\mark_course_complete_by_role::class,
        'create_course_event' => write\create_course_event::class,
        'add_student_note' => write\add_student_note::class,
        'set_manual_grade_item_value' => write\set_manual_grade_item_value::class,
        'set_enrolment_dates' => write\set_enrolment_dates::class,
        // Amendment 3, C.5 and part E, sixth batch (encargo 1126-06): writes of the administrator. Approval, off (D23).
        'confirm_user_account' => write\confirm_user_account::class,
        'resend_confirmation_email' => write\resend_confirmation_email::class,
        'unlock_user_account' => write\unlock_user_account::class,
        'update_user_profile_fields' => write\update_user_profile_fields::class,
        'deny_data_request' => write\deny_data_request::class,
        'approve_data_export_request' => write\approve_data_export_request::class,
        // Amendment 3, C.5 and part E, seventh batch (encargo 1127): the last writes of the manager and the
        // administrator, the user's own conversations, badges and messages to a cohort. Approval, off (D23).
        // assign_course_role (C.5) is not built: D29 c forbids any tool that assigns roles (static test).
        'move_course_to_category' => write\move_course_to_category::class,
        'set_enrolment_method_status' => write\set_enrolment_method_status::class,
        'approve_course_request' => write\approve_course_request::class,
        'post_site_announcement' => write\post_site_announcement::class,
        'list_my_conversations' => read\list_my_conversations::class,
        'read_my_conversation' => read\read_my_conversation::class,
        'reply_my_conversation' => write\reply_my_conversation::class,
        'award_badge' => write\award_badge::class,
        'send_message_to_cohort' => write\send_message_to_cohort::class,
        // Amendment 4: the course-building connection (endpoint build). Off by default (D23).
        'list_activity_types' => build\list_activity_types::class,
        'get_course_structure' => build\get_course_structure::class,
        'get_build_action_status' => build\get_build_action_status::class,
        'validate_course_plan' => build\validate_course_plan::class,
        'apply_course_plan' => build\apply_course_plan::class,
        'update_course_settings' => build\update_course_settings::class,
        'create_section' => build\create_section::class,
        'update_section' => build\update_section::class,
        'create_activity' => build\create_activity::class,
        'update_activity' => build\update_activity::class,
        'add_quiz_questions' => build\add_quiz_questions::class,
        'add_enrolment_method' => build\add_enrolment_method::class,
        'update_enrolment_method' => build\update_enrolment_method::class,
        'delete_built_item' => build\delete_built_item::class,
        // 0.6.0, pilot: the dates a copied course still carries. It only reads. Off by default (D23).
        'check_course_dates' => build\check_course_dates::class,
    ];

    /**
     * @var int Most tools one connection may see without paging of tools/list (D21): base catalogue plus extension
     *      tools, all switched on, for an administrator. Applied to each endpoint on its own (D31). The catalogue
     *      tests fail above it.
     */
    public const MAX_PER_CONNECTION = 71;

    /** @var array Extra tools registered by unit tests. Always empty outside PHPUnit. */
    private static array $testtools = [];

    /**
     * Registers extra tools for unit tests of the pipeline. Refused outside PHPUnit.
     *
     * @param array $tools Tool name => class; an empty array removes them.
     * @return void
     */
    public static function set_test_tools(array $tools): void {
        if (!defined('PHPUNIT_TEST') || !PHPUNIT_TEST) {
            throw new \coding_exception('Test tools can only be registered by unit tests.');
        }
        self::$testtools = $tools;
    }

    /**
     * Class of a tool, or null when the name is not in the catalogue.
     *
     * @param string $name Tool name.
     * @return string|null
     */
    public static function get(string $name): ?string {
        $class = self::TOOLS[$name] ?? (loader::tools()[$name] ?? (self::$testtools[$name] ?? null));
        return $class !== null && self::available($class) ? $class : null;
    }

    /**
     * Whether a tool can work on this site (amendment 2, D27): a fifth layer of the decision that only removes.
     *
     * A tool that needs a part of Moodle that not every supported version has declares a static available()
     * method. Where it answers false the tool is neither listed nor run, but it stays in catalog/tools.json, which
     * is the same for every version of Moodle.
     *
     * @param string $class Tool class.
     * @return bool
     */
    public static function available(string $class): bool {
        return !method_exists($class, 'available') || $class::available();
    }

    /**
     * Endpoint a tool belongs to (amendment 3, D31; amendment 4, E4-5). A tool of the extended connection declares a
     * static endpoint() method that returns urls::ENDPOINT_EXTENDED, and a tool of the course-building connection one
     * that returns urls::ENDPOINT_BUILD; every other tool, and every tool of a Pluginia plugin extension, belongs to
     * the standard connection. No tool belongs to the complete connection, which serves them all.
     *
     * @param string $class Tool class.
     * @return string urls::ENDPOINT_BASE, urls::ENDPOINT_EXTENDED or urls::ENDPOINT_BUILD.
     */
    public static function endpoint_of(string $class): string {
        if (!method_exists($class, 'endpoint') || in_array($class, loader::tools(), true)) {
            return urls::ENDPOINT_BASE;
        }
        $declared = $class::endpoint();
        return in_array($declared, [urls::ENDPOINT_EXTENDED, urls::ENDPOINT_BUILD], true) ? $declared : urls::ENDPOINT_BASE;
    }

    /**
     * Endpoint a grant was issued for, from its resource. A grant for no endpoint of this site counts as the
     * standard one here; the decision refuses it anyway.
     *
     * @param grant_context $grant Grant.
     * @return string One of the urls::ENDPOINT_* constants.
     */
    public static function endpoint_of_grant(grant_context $grant): string {
        return urls::endpoint_of((string) $grant->resource) ?? urls::ENDPOINT_BASE;
    }

    /**
     * Class of a tool as seen by one grant: null, exactly as for a name that does not exist, when the tool belongs
     * to another endpoint. A grant of the complete connection sees the tools of every endpoint.
     *
     * @param string $name Tool name.
     * @param grant_context $grant Grant behind the token.
     * @return string|null
     */
    public static function get_for_grant(string $name, grant_context $grant): ?string {
        $class = self::get($name);
        if ($class === null || !self::serves(self::endpoint_of_grant($grant), $class)) {
            return null;
        }
        return $class;
    }

    /**
     * The catalogue of one endpoint. The complete connection serves the catalogue of every other connection together
     * (the course-building one included, amendment 4, E4-3).
     *
     * @param string $endpoint One of the urls::ENDPOINT_* constants.
     * @return string[] Tool name => class.
     */
    public static function all_for_endpoint(string $endpoint): array {
        return array_filter(self::all(), fn(string $class): bool => self::serves($endpoint, $class));
    }

    /**
     * Whether an endpoint serves a tool: its own endpoint does, and so does the complete connection.
     *
     * @param string $endpoint One of the urls::ENDPOINT_* constants.
     * @param string $class Tool class.
     * @return bool
     */
    public static function serves(string $endpoint, string $class): bool {
        return $endpoint === urls::ENDPOINT_FULL || self::endpoint_of($class) === $endpoint;
    }

    /**
     * The whole catalogue: base tools, then accepted extension tools by component.
     *
     * @return string[] Tool name => class.
     */
    public static function all(): array {
        return array_filter(self::TOOLS + loader::tools() + self::$testtools, [self::class, 'available']);
    }

    /**
     * The base catalogue only, the one written to catalog/tools.json.
     *
     * @return string[] Tool name => class.
     */
    public static function base(): array {
        return self::TOOLS;
    }

    /**
     * Whether a name belongs to the base catalogue.
     *
     * @param string $name Tool name.
     * @return bool
     */
    public static function is_base(string $name): bool {
        return isset(self::TOOLS[$name]);
    }

    /**
     * MCP definition of one tool.
     *
     * @param string $class Tool class.
     * @return array
     */
    public static function describe(string $class): array {
        return $class::definition()->to_mcp($class::requirement()->scope);
    }

    /**
     * The catalogue as written to catalog/tools.json and served by the gateway.
     *
     * @return array
     */
    public static function catalog(): array {
        $tools = [];
        foreach (self::TOOLS as $class) {
            $tools[] = self::catalog_entry($class);
        }
        return ['format' => self::CATALOG_FORMAT, 'tools' => $tools];
    }

    /**
     * One tool as written to a catalogue file: its MCP definition and the internal fields the gateway reads.
     *
     * @param string $class Tool class.
     * @return array
     */
    public static function catalog_entry(string $class): array {
        $requirement = $class::requirement();
        $internal = [
            'profile' => $requirement->profile,
            'scope' => $requirement->scope,
            'write' => $requirement->write,
            'approval' => $requirement->approval,
        ];
        // Only tools of the extended and the course-building connections carry the field, so the standard catalogue
        // stays byte for byte.
        $endpoint = self::endpoint_of($class);
        if ($endpoint !== urls::ENDPOINT_BASE) {
            $internal['endpoint'] = $endpoint;
        }
        return self::describe($class) + ['x-pluginia' => $internal];
    }

    /**
     * The catalogue as the exact text of catalog/tools.json.
     *
     * @return string
     */
    public static function catalog_json(): string {
        return json_encode(self::catalog(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    }
}
