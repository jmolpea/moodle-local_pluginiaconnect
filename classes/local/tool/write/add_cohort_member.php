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
use local_pluginiaconnect\local\tool\site_user_target;
use local_pluginiaconnect\local\tool\tool_definition;
use local_pluginiaconnect\local\tool\tool_exception;
use local_pluginiaconnect\local\tool\tool_requirement;
use local_pluginiaconnect\local\tool\tool_result;
use local_pluginiaconnect\local\tool\write_tool;

/**
 * Amendment 3, C.5 and decision 9 of Julio: adds one user to one cohort, with approval and the list of every course
 * the cohort enrols in.
 *
 * Extended connection (D31). Always with approval on the site. Needs moodle/cohort:assign in the context of the
 * cohort. Adding somebody to a cohort enrols them in every course synchronised with it (enrol_cohort), so the summary
 * that the user approves lists each of those courses with the role it gives, and the change is refused when: a
 * plugin manages the cohort (component); any synchronised course gives a role whose archetype is not teacher,
 * non-editing teacher or student; the caller lacks enrol/cohort:config in any of those courses (could not have set up
 * that enrolment); any of those courses is out of the scope of the connector or is the parent of a course meta link
 * (the enrolment would go on to courses the summary does not list); the cohort has other uses, self enrolment restricted
 * to it included; the user is already a member; or the user is not a local account that can be changed through the
 * connector (site_user_target). All of it is checked again when the change is applied. One user per call; nothing is
 * ever removed from a cohort.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class add_cohort_member extends write_tool {
    /** @var string[] Role archetypes a synchronised course may give. */
    private const ARCHETYPES = ['editingteacher', 'teacher', 'student'];

    /** @var string Class of the "members of a cohort" audience of the Report Builder, as stored. */
    private const COHORT_AUDIENCE = 'core_cohort\\reportbuilder\\audience\\cohortmember';

    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'add_cohort_member';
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
            'Add cohort member',
            'Requests adding one user to one cohort. The summary lists every course the cohort enrols its members in, '
                . 'with the role each gives; it is refused if any of those roles is not teacher or student, or if a '
                . 'plugin manages the cohort.'
                . self::approval_text(),
            [
                'cohort_id' => [
                    'type' => 'integer', 'minimum' => 1,
                    'description' => "Cohort, as returned by 'list_cohorts'.",
                ],
                'user_id' => [
                    'type' => 'integer', 'minimum' => 1,
                    'description' => "User to add, as returned by 'find_users'.",
                ],
            ] + self::control_properties(false),
            ['cohort_id', 'user_id'],
            self::result_schema([
                'cohort_id' => ['type' => 'integer'],
                'user_id' => ['type' => 'integer'],
                'changed' => ['type' => 'boolean'],
                'courses' => ['type' => 'integer'],
                'url' => ['type' => 'string', 'format' => 'uri'],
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
            profile::MANAGER,
            'enrol.write',
            ['moodle/cohort:assign'],
            true,
            tool_requirement::APPROVAL_APPROVAL
        );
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
        if (!$context) {
            throw new tool_exception('not_found', self::ITEM_NOT_FOUND);
        }
        return $context;
    }

    /**
     * Loads cohort, user and synchronised courses, and refuses what decision 9 does not allow.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call context.
     * @return array [cohort, user, list of [course name, role name]]
     */
    private static function plan(array $args, call_context $call): array {
        global $DB;
        $cohort = $DB->get_record('cohort', ['id' => (int) $args['cohort_id']], 'id, contextid, name, component');
        if (!$cohort) {
            throw new tool_exception('not_found', self::ITEM_NOT_FOUND);
        }
        if ((string) $cohort->component !== '') {
            throw new tool_exception('conflict', 'This cohort is managed by a plugin and cannot be changed here.');
        }
        // A local account of this site, never the caller, an administrator, the guest or a remote (MNet) account: the
        // same answer for all of them and for a missing one (review 3).
        $user = site_user_target::account((int) $args['user_id'], $call->user);
        if (self::has_other_uses((int) $cohort->id)) {
            throw new tool_exception('conflict', 'This cohort also gives roles, report access, learning plans, badges or '
                . 'self enrolment: add the member on the site.');
        }
        $courses = [];
        $instances = $DB->get_records(
            'enrol',
            ['enrol' => 'cohort', 'customint1' => $cohort->id],
            'courseid, id',
            'id, courseid, roleid, status'
        );
        foreach ($instances as $instance) {
            $course = $DB->get_record('course', ['id' => $instance->courseid], 'id, fullname');
            if (!$course) {
                continue;
            }
            // Every course the member would be enrolled in must be inside the scope of the connector (review 3).
            if (!context_filter::is_course_allowed((int) $course->id)) {
                throw new tool_exception('conflict', 'This cohort enrols its members in a course outside the scope of the '
                    . 'connector: add the member on the site.');
            }
            // A meta link would carry the enrolment on to other courses, which the summary could not list: refused
            // whatever the state of the link or of the meta link plugin, which syncs again when switched on (review 3).
            if ($DB->record_exists('enrol', ['enrol' => 'meta', 'customint1' => $course->id])) {
                throw new tool_exception('conflict', 'A course synchronised with this cohort is linked to other courses by '
                    . 'a course meta link, which would enrol the member there too: add the member on the site.');
            }
            $context = \context_course::instance($course->id);
            $role = $instance->roleid ? $DB->get_record('role', ['id' => $instance->roleid], 'id, shortname, name, archetype')
                : null;
            if ($role && !in_array((string) $role->archetype, self::ARCHETYPES, true)) {
                throw new tool_exception('permission_denied', 'A course synchronised with this cohort gives a role other than '
                    . 'teacher or student: add the member on the site.');
            }
            if (!has_capability('enrol/cohort:config', $context, $call->user)) {
                throw new tool_exception('permission_denied', 'This cohort enrols its members in a course you do not manage.');
            }
            $courses[] = [
                self::label(format_string($course->fullname, true, ['context' => $context])),
                $role ? self::label(role_get_name($role, $context)) : 'no role',
                (int) $instance->status === ENROL_INSTANCE_ENABLED,
            ];
        }
        // A change that changes nothing is not proposed (review 3).
        if ($DB->record_exists('cohort_members', ['cohortid' => $cohort->id, 'userid' => $user->id])) {
            throw new tool_exception('conflict', 'The user is already a member of this cohort: nothing to change.');
        }
        return [$cohort, $user, $courses];
    }

    /**
     * Whether the cohort does more than enrol in courses: roles of tool_cohortroles, audiences of custom reports,
     * learning plan templates, badge criteria or self enrolment methods restricted to it. The approval page could not
     * list those effects, so such a cohort is refused (review 1126-04, review 3). Each table is checked to exist first;
     * all of them exist in 4.5 and 5.3.
     *
     * @param int $cohortid Cohort.
     * @return bool
     */
    private static function has_other_uses(int $cohortid): bool {
        global $DB;
        $manager = $DB->get_manager();
        if ($manager->table_exists('tool_cohortroles') && $DB->record_exists('tool_cohortroles', ['cohortid' => $cohortid])) {
            return true;
        }
        if (
            $manager->table_exists('competency_templatecohort')
            && $DB->record_exists('competency_templatecohort', ['cohortid' => $cohortid])
        ) {
            return true;
        }
        if (
            $manager->table_exists('badge_criteria_param')
            && $DB->record_exists('badge_criteria_param', ['name' => 'cohort_' . $cohortid])
        ) {
            return true;
        }
        // A self enrolment restricted to the members of the cohort: adding a member lets them enrol themselves in that
        // course, whatever the state of the method (review 3).
        if ($DB->record_exists('enrol', ['enrol' => 'self', 'customint5' => $cohortid])) {
            return true;
        }
        if ($manager->table_exists('reportbuilder_audience')) {
            [$in, $params] = $DB->get_in_or_equal([self::COHORT_AUDIENCE, '\\' . self::COHORT_AUDIENCE]);
            $audiences = $DB->get_records_select('reportbuilder_audience', "classname {$in}", $params, '', 'id, configdata');
            foreach ($audiences as $audience) {
                $config = json_decode((string) $audience->configdata, true);
                $cohorts = is_array($config) && isset($config['cohorts']) ? (array) $config['cohorts'] : [];
                if (in_array($cohortid, array_map('intval', $cohorts), true)) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Description of the change, with every course affected.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call context.
     * @return string|null
     */
    public function preview(array $args, call_context $call): ?string {
        [$cohort, $user, $courses] = self::plan($args, $call);
        $context = \context::instance_by_id((int) $cohort->contextid);
        $text = "Add " . self::label(fullname($user)) . " to the cohort '"
            . self::label(format_string($cohort->name, true, ['context' => $context])) . "'.";
        if (!$courses) {
            return $text . ' The cohort is not synchronised with any course.';
        }
        $lines = [];
        foreach ($courses as [$name, $role, $enabled]) {
            $lines[] = "'{$name}' as {$role}" . ($enabled ? '' : ' (synchronisation disabled)');
        }
        $list = count($courses) . ' course(s): ' . implode('; ', $lines) . '.';
        if (!enrol_is_enabled('cohort')) {
            // The cohort sync plugin is off for the site: nothing is enrolled now, but switching it on syncs again.
            return $text . ' Cohort sync is switched off on this site, so no enrolment happens now; if it is switched on '
                . 'again, they will be enrolled in ' . $list;
        }
        return $text . ' This enrols them in ' . $list;
    }

    /**
     * Applies the change.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call context.
     * @return tool_result
     */
    public function execute(array $args, call_context $call): tool_result {
        global $CFG;
        require_once($CFG->dirroot . '/cohort/lib.php');
        // The plan refuses a user who is already a member, so this always adds one.
        [$cohort, $user, $courses] = self::plan($args, $call);
        require_capability('moodle/cohort:assign', \context::instance_by_id((int) $cohort->contextid));
        cohort_add_member((int) $cohort->id, (int) $user->id);
        return new tool_result([
            'cohort_id' => (int) $cohort->id,
            'user_id' => (int) $user->id,
            'changed' => true,
            'courses' => count($courses),
            'url' => (new \moodle_url('/cohort/assign.php', ['id' => $cohort->id]))->out(false),
        ], 1, null, 'cohort', (int) $cohort->id);
    }

    /**
     * Output fields.
     *
     * @param string $profile Profile.
     * @return array
     */
    public static function output_fields(string $profile): array {
        return ['cohort_id', 'user_id', 'changed', 'courses', 'url'];
    }
}
