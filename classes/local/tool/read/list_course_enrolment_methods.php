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

namespace local_pluginiaconnect\local\tool\read;

use local_pluginiaconnect\local\policy\context_filter;
use local_pluginiaconnect\local\policy\profile;
use local_pluginiaconnect\local\tool\base_tool;
use local_pluginiaconnect\local\tool\call_context;
use local_pluginiaconnect\local\tool\tool_definition;
use local_pluginiaconnect\local\tool\tool_requirement;
use local_pluginiaconnect\local\tool\tool_result;

/**
 * Amendment 3, C.4: enrolment methods of a course.
 *
 * Extended connection (D31). Needs moodle/course:enrolreview in the course, the capability of the core page of
 * enrolment methods. Per method: kind, name, whether it is on, default role, enrolment period and number of
 * enrolments. An enrolment key is never returned: only whether the method has one.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class list_course_enrolment_methods extends base_tool {
    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'list_course_enrolment_methods';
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
            'List course enrolment methods',
            'Lists the enrolment methods of a course: kind (manual, self, cohort, guest...), name, whether it is '
                . 'enabled, default role, enrolment period, number of enrolments and whether it has an enrolment key. '
                . 'The key itself is never returned.',
            [
                'course_id' => [
                    'type' => 'integer', 'minimum' => 1,
                    'description' => "Course identifier, as returned by 'search_courses'.",
                ],
            ],
            ['course_id'],
            [
                'type' => 'object',
                'properties' => [
                    'methods' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'method_id' => ['type' => 'integer'],
                                'kind' => ['type' => 'string'],
                                'name' => ['type' => 'string'],
                                'enabled' => ['type' => 'boolean'],
                                'default_role' => ['type' => ['string', 'null']],
                                'enrol_start' => ['type' => ['string', 'null'], 'format' => 'date-time'],
                                'enrol_end' => ['type' => ['string', 'null'], 'format' => 'date-time'],
                                'enrolments' => ['type' => 'integer'],
                                'has_key' => ['type' => 'boolean'],
                            ],
                        ],
                    ],
                    'url' => ['type' => 'string', 'format' => 'uri'],
                ],
            ]
        );
    }

    /**
     * Requirements.
     *
     * @return tool_requirement
     */
    public static function requirement(): tool_requirement {
        return new tool_requirement(profile::MANAGER, 'manage.read', ['moodle/course:enrolreview']);
    }

    /**
     * The course the call is about.
     *
     * @param array $args Validated arguments.
     * @return \context
     */
    public function resolve_context(array $args): \context {
        return \context_course::instance(self::course((int) $args['course_id'])->id);
    }

    /**
     * Runs the tool.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call data.
     * @return tool_result
     */
    public function execute(array $args, call_context $call): tool_result {
        global $DB;
        $course = self::course((int) $args['course_id']);
        $context = \context_course::instance($course->id);
        $roles = role_get_names($context, ROLENAME_ALIAS, true);
        $plugins = enrol_get_plugins(false);
        $methods = [];
        foreach (enrol_get_instances($course->id, false) as $instance) {
            $plugin = $plugins[$instance->enrol] ?? null;
            $methods[] = [
                'method_id' => (int) $instance->id,
                'kind' => (string) $instance->enrol,
                'name' => self::label(self::instance_name($plugin, $instance, $context)),
                'enabled' => (int) $instance->status === ENROL_INSTANCE_ENABLED && $plugin !== null
                    && enrol_is_enabled($instance->enrol),
                'default_role' => !empty($instance->roleid) && isset($roles[$instance->roleid])
                    ? self::label($roles[$instance->roleid]) : null,
                'enrol_start' => self::iso((int) $instance->enrolstartdate),
                'enrol_end' => self::iso((int) $instance->enrolenddate),
                'enrolments' => $DB->count_records('user_enrolments', ['enrolid' => $instance->id]),
                'has_key' => in_array($instance->enrol, ['self', 'guest'], true) && (string) $instance->password !== '',
            ];
        }
        return new tool_result([
            'methods' => $methods,
            'url' => (new \moodle_url('/enrol/instances.php', ['id' => $course->id]))->out(false),
        ], count($methods));
    }

    /**
     * Name of an enrolment method as the core shows it, except that a method without a name of its own does not
     * reveal what it links to when the caller may not see it: a course link to a course outside the connector's
     * scope or hidden from the caller, or a cohort sync of a cohort the caller may not view. Those get the name of
     * the enrolment plugin.
     *
     * @param \enrol_plugin|null $plugin Enrolment plugin, null when it is not installed.
     * @param \stdClass $instance Enrolment instance.
     * @param \context_course $context Context of the course.
     * @return string
     */
    private static function instance_name(?\enrol_plugin $plugin, \stdClass $instance, \context_course $context): string {
        global $CFG, $DB;
        if ($plugin === null) {
            return (string) $instance->enrol;
        }
        $generic = get_string('pluginname', 'enrol_' . $instance->enrol);
        if (trim((string) $instance->name) === '') {
            if ($instance->enrol === 'meta') {
                $linked = $DB->get_record('course', ['id' => (int) $instance->customint1], 'id, visible');
                if (
                    !$linked || !context_filter::is_course_allowed((int) $linked->id)
                    || (!$linked->visible
                        && !has_capability('moodle/course:viewhiddencourses', \context_course::instance($linked->id)))
                ) {
                    return $generic;
                }
            } else if ($instance->enrol === 'cohort') {
                require_once($CFG->dirroot . '/cohort/lib.php');
                if (!cohort_can_view_cohort((int) $instance->customint1, $context)) {
                    return $generic;
                }
            }
        }
        return (string) $plugin->get_instance_name($instance);
    }

    /**
     * Output fields.
     *
     * @param string $profile Profile of the token.
     * @return array
     */
    public static function output_fields(string $profile): array {
        if (!profile::at_least($profile, profile::MANAGER)) {
            return [];
        }
        return ['url', 'methods' => ['*' => ['method_id', 'kind', 'name', 'enabled', 'default_role', 'enrol_start',
            'enrol_end', 'enrolments', 'has_key']]];
    }
}
