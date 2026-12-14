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

namespace local_pluginiaconnect\local\build;

use local_pluginiaconnect\local\guardrail\text_sanitizer;
use local_pluginiaconnect\local\tool\tool_exception;

/**
 * Enrolment methods of the course-building connection (amendment 4, B12 and B13, and the enrolment_methods of a plan).
 *
 * Four methods only: self enrolment, cohort sync, guest access and Pluginia's course invitation (enrol_courseinvitation,
 * when it is installed and enabled). Each one is added and changed with the enrolment plugin's own API
 * (enrol_plugin::add_instance() and update_instance()) after the plugin's own validation of its instance form
 * (edit_instance_validation()), so that the connector accepts exactly what the page of the site accepts, and never more:
 *
 * - the plugin has to be enabled on the site, the user needs enrol/NAME:config in the course and, to add a method,
 *   moodle/course:enrolconfig and the plugin's can_add_instance() (one guest access per course; one course invitation
 *   per course, as the plugin's own web service requires);
 * - a method only ever gives a role of the student archetype, never teacher or manager, and a method that gives any
 *   other role is not changed here;
 * - a method is added switched on, like on the page of the site, and changing it never switches it on or off
 *   (that remains set_enrolment_method_status);
 * - the enrolment key of self enrolment and the password of guest access are secrets towards the output: they are never
 *   returned, described or written in an error, the summary only says whether one is set.
 *
 * The services do not open transactions: apply_course_plan runs them inside its own.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class enrolment_service {
    /** @var string[] Methods the connector can add or change, in a fixed order. */
    public const TYPES = ['self', 'cohort', 'guest', 'courseinvitation'];

    /** @var array Settings each method takes. */
    private const FIELDS = [
        'self' => ['name', 'key', 'group_keys', 'role_id', 'enrol_start', 'enrol_end', 'enrolment_period_days',
            'max_enrolled', 'new_enrols', 'cohort_only_id', 'welcome_message', 'expiry_notification',
            'expiry_threshold_days'],
        'cohort' => ['cohort_id', 'group_id', 'role_id'],
        'guest' => ['password'],
        'courseinvitation' => ['name', 'role_id', 'enrol_start', 'enrol_end', 'reminder_subject', 'reminder_body'],
    ];

    /** @var array Settings each method needs when it is added. */
    private const REQUIRED = ['cohort' => ['cohort_id']];

    /** @var array Field of the instance form => setting, per method, to name the errors of the plugin's validation. */
    private const FORM_FIELDS = [
        'self' => ['name' => 'name', 'password' => 'key', 'customint1' => 'group_keys', 'roleid' => 'role_id',
            'enrolstartdate' => 'enrol_start', 'enrolenddate' => 'enrol_end', 'enrolperiod' => 'enrolment_period_days',
            'customint3' => 'max_enrolled', 'customint6' => 'new_enrols', 'customint5' => 'cohort_only_id',
            'customint4' => 'welcome_message', 'customtext1' => 'welcome_message',
            'expirynotify' => 'expiry_notification', 'expirythreshold' => 'expiry_threshold_days'],
        'cohort' => ['customint1' => 'cohort_id', 'customint2' => 'group_id', 'roleid' => 'role_id'],
        'guest' => ['password' => 'password'],
        'courseinvitation' => [],
    ];

    /** @var array Expiry notification setting => value of the instance form of self enrolment. */
    private const EXPIRY = ['none' => 0, 'enroller' => 1, 'enroller_and_user' => 2];

    /** @var int Longest welcome message, in characters. */
    private const MAX_WELCOME = 5000;

    /**
     * Methods that can be added on this site (plugin installed and enabled), with their settings.
     *
     * @return array Type => ['title' => string, 'purpose' => string, 'schema' => JSON schema of its settings].
     */
    public static function available_methods(): array {
        $all = self::settings_properties();
        $methods = [];
        foreach (self::TYPES as $type) {
            if (self::plugin_if_enabled($type) === null) {
                continue;
            }
            $schema = [
                'type' => 'object',
                'additionalProperties' => false,
                'properties' => array_intersect_key($all, array_flip(self::FIELDS[$type])),
            ];
            if (!empty(self::REQUIRED[$type])) {
                $schema['required'] = self::REQUIRED[$type];
            }
            $methods[$type] = ['title' => self::title($type), 'purpose' => self::purpose($type), 'schema' => $schema];
        }
        return $methods;
    }

    /**
     * JSON schema of one method: its type and its settings. The settings are the union of the settings of the four
     * methods; validate() refuses a setting the type does not take, with its path.
     *
     * @return array
     */
    public static function schema(): array {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'type' => [
                    'type' => 'string', 'enum' => self::TYPES,
                    'description' => "Enrolment method: 'self' (self enrolment, optionally with an enrolment key), "
                        . "'cohort' (cohort sync), 'guest' (guest access) or 'courseinvitation' (Pluginia course "
                        . "invitation, only where it is installed). 'list_activity_types' lists those available here.",
                ],
                'settings' => self::settings_schema(),
            ],
            'required' => ['type'],
        ];
    }

    /**
     * JSON schema of the settings, the union of the settings of every method.
     *
     * @return array
     */
    public static function settings_schema(): array {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'description' => 'Settings of the method. Self: name, key, group_keys, role_id, enrol_start, enrol_end, '
                . 'enrolment_period_days, max_enrolled, new_enrols, cohort_only_id, welcome_message, expiry_notification, '
                . 'expiry_threshold_days. Cohort: cohort_id, group_id, role_id. Guest: password. Course invitation: '
                . 'name, role_id, enrol_start, enrol_end, reminder_subject, reminder_body. Anything not sent keeps its '
                . 'current value or the default of the site.',
            'properties' => self::settings_properties(),
        ];
    }

    /**
     * Validates one method without changing anything. With an instance, it validates a change of that instance: only
     * the settings sent change.
     *
     * A course that does not exist yet (a new course of a plan, without id) is checked for the shape of the settings
     * only; add() checks everything again once the course exists.
     *
     * @param array $method ['type' => string, 'settings' => array].
     * @param \stdClass $course Course.
     * @param string $path Path of the method for error messages, e.g. 'enrolment_methods[0]'; '' at the top.
     * @param \stdClass|null $instance Instance being changed, null for a new one.
     * @return void
     * @throws tool_exception validation_error, not_found, conflict or permission_denied.
     */
    public static function validate(array $method, \stdClass $course, string $path, ?\stdClass $instance = null): void {
        self::plan($method, $course, $path, $instance);
    }

    /**
     * Plain-text lines that describe the method for the summary shown before approving, with the mandatory warnings.
     * The enrolment key and the guest password are never shown, only whether one is set.
     *
     * @param array $method ['type' => string, 'settings' => array], already validated.
     * @param \stdClass $course Course.
     * @param bool $coursewillbevisible Whether the same change makes the course visible (a plan).
     * @param \stdClass|null $instance Instance being changed, null for a new one (an addition to the contract).
     * @return string[]
     */
    public static function describe(
        array $method,
        \stdClass $course,
        bool $coursewillbevisible,
        ?\stdClass $instance = null
    ): array {
        $plan = self::plan($method, $course, '', $instance);
        $type = $plan['type'];
        $data = $plan['data'];
        $settings = $plan['settings'];
        $coursename = "'" . self::course_name($course) . "'";
        $visible = !empty($course->visible) || $coursewillbevisible;
        $lines = [];
        if ($instance === null) {
            $lines[] = self::add_headline($type, $plan, $coursename);
            // The headline already says the cohort, the role and whether there is a key or a password.
            $keys = array_values(array_diff(self::FIELDS[$type], ['cohort_id', 'role_id', 'key', 'password']));
        } else {
            $lines[] = 'Change the ' . self::title($type, true) . " '" . self::instance_name($instance) . "' of the course "
                . $coursename . ' (it stays ' . ((int) $instance->status === ENROL_INSTANCE_ENABLED ? 'on' : 'off')
                . '):';
            $keys = array_keys($settings);
        }
        foreach ($keys as $key) {
            $line = self::setting_line($type, $key, $data, $plan);
            if ($line !== null) {
                $lines[] = ($instance === null ? '' : '- ') . $line;
            }
        }
        // Mandatory warnings, built from the state the method will have.
        if ($type === 'self' && (string) $data['password'] === '') {
            if ($visible && !empty($data['customint6']) && empty($data['customint5'])) {
                $lines[] = 'Warning: there is no enrolment key and the course is visible'
                    . (empty($course->visible) ? ' after this change' : '')
                    . ', so anyone with an account on the site can enrol.';
            } else if (empty($data['customint5'])) {
                $lines[] = 'Note: there is no enrolment key, so once the course is visible anyone with an account on '
                    . 'the site can enrol.';
            }
        }
        if ($type === 'guest' && (string) $data['password'] === '') {
            $lines[] = 'Warning: there is no password, so anyone can enter the course as a guest without an account '
                . 'and see its content.';
        }
        return $lines;
    }

    /**
     * Adds a method to a course, switched on, and records that the connector created it.
     *
     * @param \stdClass $course Course.
     * @param array $method ['type' => string, 'settings' => array].
     * @param int $userid User the assistant acts for.
     * @param int|null $actionid Approved action being applied, if any.
     * @param string $tool Tool that creates it.
     * @return int Id of the new enrolment instance.
     */
    public static function add(\stdClass $course, array $method, int $userid, ?int $actionid, string $tool): int {
        global $DB;
        if (empty($course->id)) {
            throw new \coding_exception('An enrolment method is added to a course that exists.');
        }
        $plan = self::plan($method, $course, '', null);
        $fields = $plan['data'];
        unset($fields['id'], $fields['courseid']);
        $fields['status'] = ENROL_INSTANCE_ENABLED;
        $instanceid = (int) $plan['plugin']->add_instance($course, $fields);
        if (!$instanceid) {
            throw new tool_exception('conflict', 'The enrolment method could not be added to this course.');
        }
        // Cohort sync can create several instances at once; the connector only ever asks for one.
        if (!$DB->record_exists('enrol', ['id' => $instanceid, 'courseid' => $course->id, 'enrol' => $plan['type']])) {
            throw new \coding_exception('The enrolment plugin returned an instance of another course or type.');
        }
        provenance::record(provenance::ENROL, $instanceid, (int) $course->id, $userid, $actionid, $tool);
        return $instanceid;
    }

    /**
     * Takes over the instance of a method that the defaults of the site gave a course the connector has just created in
     * the same plan (guest access or course invitation, which a course has at most once): applies the settings of the
     * plan, switches it on as add() does and records it as created by the connector, which it was, with the course.
     *
     * @param \stdClass $course Course created by the plan.
     * @param \stdClass $instance Enrolment instance the defaults of the site added to it.
     * @param array $method ['type' => string, 'settings' => array], of the same type as the instance.
     * @param int $userid User the assistant acts for.
     * @param int|null $actionid Approved action being applied, if any.
     * @param string $tool Tool that applies the plan.
     * @return int Id of the enrolment instance.
     */
    public static function adopt(
        \stdClass $course,
        \stdClass $instance,
        array $method,
        int $userid,
        ?int $actionid,
        string $tool
    ): int {
        $settings = isset($method['settings']) && is_array($method['settings']) ? $method['settings'] : [];
        $plan = self::plan(['type' => (string) $instance->enrol, 'settings' => $settings], $course, '', $instance);
        $data = (object) $plan['data'];
        $data->status = ENROL_INSTANCE_ENABLED;
        unset($data->id, $data->courseid, $data->enrol);
        $plan['plugin']->update_instance(clone($instance), $data);
        provenance::record(provenance::ENROL, (int) $instance->id, (int) $course->id, $userid, $actionid, $tool);
        return (int) $instance->id;
    }

    /**
     * Changes the settings of an instance of one of the four methods. Only the settings sent change; its status (on or
     * off) never does.
     *
     * @param \stdClass $course Course.
     * @param \stdClass $instance Enrolment instance of that course.
     * @param array $settings Settings to change.
     * @return void
     */
    public static function update(\stdClass $course, \stdClass $instance, array $settings): void {
        $plan = self::plan(['type' => (string) $instance->enrol, 'settings' => $settings], $course, '', $instance);
        $data = (object) $plan['data'];
        $data->status = (int) $instance->status;
        unset($data->id, $data->courseid, $data->enrol);
        $plan['plugin']->update_instance(clone($instance), $data);
    }

    /**
     * Whether a change of an instance changes anything at all.
     *
     * @param \stdClass $course Course.
     * @param \stdClass $instance Enrolment instance.
     * @param array $settings Settings to change, already validated.
     * @return bool
     */
    public static function is_change(\stdClass $course, \stdClass $instance, array $settings): bool {
        $plan = self::plan(['type' => (string) $instance->enrol, 'settings' => $settings], $course, '', $instance);
        $before = self::form_data($plan['type'], $plan['plugin'], $course, $instance);
        foreach ($plan['data'] as $field => $value) {
            if ((string) ($before[$field] ?? '') !== (string) $value) {
                return true;
            }
        }
        return false;
    }

    /**
     * Checks a method and works out the fields of the instance, as the instance form of the plugin would submit them.
     *
     * @param array $method ['type' => string, 'settings' => array].
     * @param \stdClass $course Course; without id when it does not exist yet.
     * @param string $path Path of the method for error messages.
     * @param \stdClass|null $instance Instance being changed, null for a new one.
     * @return array ['type', 'plugin', 'settings', 'data' (form fields), 'cohort', 'onlycohort', 'group', 'role'].
     */
    private static function plan(array $method, \stdClass $course, string $path, ?\stdClass $instance): array {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/cohort/lib.php');
        $prefix = $path === '' ? '' : $path . '.';
        $type = $method['type'] ?? null;
        if (!is_string($type) || !in_array($type, self::TYPES, true)) {
            throw new tool_exception('validation_error', $prefix . 'type: must be one of: ' . implode(', ', self::TYPES) . '.');
        }
        if ($instance !== null && (string) $instance->enrol !== $type) {
            throw new tool_exception('validation_error', $prefix . 'type: the method is not of this type.');
        }
        $settings = $method['settings'] ?? [];
        if (!is_array($settings) || ($settings !== [] && array_is_list($settings))) {
            throw new tool_exception('validation_error', $prefix . 'settings: must be an object.');
        }
        $plugin = self::plugin_if_enabled($type);
        if ($plugin === null) {
            throw new tool_exception('conflict', $prefix . "type: the enrolment method '{$type}' is not available on "
                . 'this site (not installed or switched off by the administrator).');
        }
        $spath = $prefix . 'settings';
        foreach (array_keys($settings) as $key) {
            if (!in_array($key, self::FIELDS[$type], true)) {
                throw new tool_exception('validation_error', "{$spath}.{$key}: is not a setting of the '{$type}' method. "
                    . 'It takes: ' . implode(', ', self::FIELDS[$type]) . '.');
            }
        }
        if ($instance === null) {
            foreach (self::REQUIRED[$type] ?? [] as $key) {
                if (!array_key_exists($key, $settings)) {
                    throw new tool_exception('validation_error', "{$spath}.{$key}: is required.");
                }
            }
        }
        $exists = !empty($course->id);
        $context = $exists ? \context_course::instance((int) $course->id) : null;
        if ($context !== null) {
            self::check_access($type, $plugin, $course, $context, $instance, $prefix);
        }
        if ($instance !== null && $type !== 'guest') {
            $students = get_archetype_roles('student');
            if (!isset($students[(int) $instance->roleid])) {
                throw new tool_exception('conflict', 'This enrolment method gives a role other than student: it can only '
                    . 'be changed on the site.');
            }
        }

        $data = self::form_data($type, $plugin, $course, $instance);
        $plan = ['type' => $type, 'plugin' => $plugin, 'settings' => $settings, 'cohort' => null, 'onlycohort' => null,
            'group' => null, 'role' => null];

        if ($type !== 'guest') {
            $data['roleid'] = self::role_id($plugin, $settings, $context, $instance, $spath);
            $plan['role'] = $DB->get_record('role', ['id' => $data['roleid']]);
        }
        if (array_key_exists('name', $settings)) {
            $data['name'] = self::plain((string) $settings['name'], 255, "{$spath}.name", true);
        }
        foreach (['enrol_start' => 'enrolstartdate', 'enrol_end' => 'enrolenddate'] as $key => $field) {
            if (array_key_exists($key, $settings)) {
                $value = $settings[$key];
                $data[$field] = dates::parse($value === null ? null : (string) $value, "{$spath}.{$key}");
            }
        }
        $start = (int) ($data['enrolstartdate'] ?? 0);
        $end = (int) ($data['enrolenddate'] ?? 0);
        if ($start && $end && $end <= $start) {
            throw new tool_exception('validation_error', "{$spath}.enrol_end: must be after enrol_start.");
        }

        switch ($type) {
            case 'self':
                self::plan_self($settings, $data, $plan, $context, $spath);
                break;
            case 'cohort':
                self::plan_cohort($settings, $data, $plan, $context, $instance, $spath);
                break;
            case 'guest':
                if (array_key_exists('password', $settings)) {
                    $data['password'] = self::secret((string) $settings['password'], "{$spath}.password");
                }
                break;
            case 'courseinvitation':
                if (array_key_exists('reminder_subject', $settings)) {
                    $subject = (string) $settings['reminder_subject'];
                    $data['customchar1'] = self::plain($subject, 255, "{$spath}.reminder_subject", true);
                }
                if (array_key_exists('reminder_body', $settings)) {
                    $data['customtext3'] = html::clean((string) $settings['reminder_body'], "{$spath}.reminder_body");
                    $data['customint3'] = FORMAT_HTML;
                }
                break;
        }
        $plan['data'] = $data;

        // The plugin's own validation of its instance form, as on the page of the site.
        if ($context !== null && $type !== 'courseinvitation') {
            $formdata = $data;
            if ($type === 'cohort' && $instance === null) {
                $formdata['customint1'] = [$data['customint1']];
            }
            $current = $instance !== null ? clone($instance) : (object) self::form_data($type, $plugin, $course, null);
            $errors = $plugin->edit_instance_validation($formdata, [], $current, $context);
            foreach ($errors as $field => $message) {
                $setting = self::FORM_FIELDS[$type][$field] ?? null;
                $where = $setting === null ? $spath : "{$spath}.{$setting}";
                if ($field === 'password' && trim((string) $data['password']) === '') {
                    $message = 'this site requires one for this method.';
                }
                throw new tool_exception('validation_error', "{$where}: " . self::label((string) $message));
            }
        }
        return $plan;
    }

    /**
     * Settings of self enrolment.
     *
     * @param array $settings Settings sent.
     * @param array $data Form fields, changed in place.
     * @param array $plan Plan, changed in place.
     * @param \context_course|null $context Course context, null for a course that does not exist yet.
     * @param string $spath Path of the settings.
     * @return void
     */
    private static function plan_self(
        array $settings,
        array &$data,
        array &$plan,
        ?\context_course $context,
        string $spath
    ): void {
        if (array_key_exists('key', $settings)) {
            $data['password'] = self::secret((string) $settings['key'], "{$spath}.key");
        }
        if (array_key_exists('group_keys', $settings)) {
            $data['customint1'] = empty($settings['group_keys']) ? 0 : 1;
        }
        if (array_key_exists('enrolment_period_days', $settings)) {
            $data['enrolperiod'] = (int) $settings['enrolment_period_days'] * DAYSECS;
        }
        if (array_key_exists('max_enrolled', $settings)) {
            $data['customint3'] = (int) $settings['max_enrolled'];
        }
        if (array_key_exists('new_enrols', $settings)) {
            $data['customint6'] = empty($settings['new_enrols']) ? 0 : 1;
        }
        if (array_key_exists('cohort_only_id', $settings)) {
            $cohortid = (int) $settings['cohort_only_id'];
            $data['customint5'] = $cohortid;
            if ($cohortid) {
                $plan['onlycohort'] = self::visible_cohort($cohortid, $context, "{$spath}.cohort_only_id");
            }
        } else if (!empty($data['customint5'])) {
            $plan['onlycohort'] = self::cohort_record((int) $data['customint5']);
        }
        if (array_key_exists('welcome_message', $settings)) {
            $welcome = $settings['welcome_message'];
            if (!is_array($welcome) || !array_key_exists('send', $welcome) || !is_bool($welcome['send'])) {
                throw new tool_exception('validation_error', "{$spath}.welcome_message.send: must be true or false.");
            }
            if (!$welcome['send']) {
                $data['customint4'] = ENROL_DO_NOT_SEND_EMAIL;
            } else if (empty($data['customint4'])) {
                $data['customint4'] = ENROL_SEND_EMAIL_FROM_COURSE_CONTACT;
            }
            if (array_key_exists('text', $welcome)) {
                $text = self::plain((string) $welcome['text'], self::MAX_WELCOME, "{$spath}.welcome_message.text", false);
                if (preg_match('~<\s*[a-z/!]~i', $text)) {
                    throw new tool_exception('validation_error', "{$spath}.welcome_message.text: must be plain text, "
                        . 'without HTML.');
                }
                $data['customtext1'] = $text;
            }
        }
        if (array_key_exists('expiry_notification', $settings)) {
            $data['expirynotify'] = self::EXPIRY[(string) $settings['expiry_notification']] ?? null;
            if ($data['expirynotify'] === null) {
                throw new tool_exception('validation_error', "{$spath}.expiry_notification: must be one of: "
                    . implode(', ', array_keys(self::EXPIRY)) . '.');
            }
        }
        if (array_key_exists('expiry_threshold_days', $settings)) {
            $data['expirythreshold'] = (int) $settings['expiry_threshold_days'] * DAYSECS;
        }
        if (!empty($data['expirynotify']) && (int) $data['expirythreshold'] < DAYSECS) {
            $data['expirythreshold'] = DAYSECS;
        }
    }

    /**
     * Settings of cohort sync.
     *
     * @param array $settings Settings sent.
     * @param array $data Form fields, changed in place.
     * @param array $plan Plan, changed in place.
     * @param \context_course|null $context Course context, null for a course that does not exist yet.
     * @param \stdClass|null $instance Instance being changed.
     * @param string $spath Path of the settings.
     * @return void
     */
    private static function plan_cohort(
        array $settings,
        array &$data,
        array &$plan,
        ?\context_course $context,
        ?\stdClass $instance,
        string $spath
    ): void {
        if (array_key_exists('cohort_id', $settings)) {
            $cohortid = (int) $settings['cohort_id'];
            if ($instance !== null && $cohortid !== (int) $instance->customint1) {
                throw new tool_exception('validation_error', "{$spath}.cohort_id: the cohort of a cohort sync cannot be "
                    . 'changed; add another method instead.');
            }
            $plan['cohort'] = self::visible_cohort($cohortid, $context, "{$spath}.cohort_id");
            $data['customint1'] = $cohortid;
        } else if ($instance !== null) {
            $plan['cohort'] = self::cohort_record((int) $instance->customint1);
        }
        if (array_key_exists('group_id', $settings)) {
            $groupid = (int) $settings['group_id'];
            if ($groupid) {
                $group = $context !== null ? groups_get_group($groupid) : false;
                if (!$group || (int) $group->courseid !== (int) $context->instanceid) {
                    throw new tool_exception('not_found', "{$spath}.group_id: group {$groupid} was not found in this course.");
                }
                $plan['group'] = $group;
            }
            $data['customint2'] = $groupid;
        } else if (!empty($data['customint2']) && (int) $data['customint2'] > 0) {
            $plan['group'] = groups_get_group((int) $data['customint2']) ?: null;
        }
    }

    /**
     * Checks that the user may configure the method in the course and, for a new one, add it.
     *
     * @param string $type Method.
     * @param \enrol_plugin $plugin Enrolment plugin.
     * @param \stdClass $course Course.
     * @param \context_course $context Course context.
     * @param \stdClass|null $instance Instance being changed, null for a new one.
     * @param string $prefix Path prefix.
     * @return void
     */
    private static function check_access(
        string $type,
        \enrol_plugin $plugin,
        \stdClass $course,
        \context_course $context,
        ?\stdClass $instance,
        string $prefix
    ): void {
        global $DB;
        require_capability("enrol/{$type}:config", $context);
        if ($instance !== null) {
            return;
        }
        require_capability('moodle/course:enrolconfig', $context);
        if ($type === 'guest' && $DB->record_exists('enrol', ['courseid' => $course->id, 'enrol' => 'guest'])) {
            throw new tool_exception('conflict', $prefix . 'type: this course already has guest access; change it with '
                . "'update_enrolment_method'.");
        }
        $invitation = ['courseid' => $course->id, 'enrol' => 'courseinvitation'];
        if ($type === 'courseinvitation' && $DB->record_exists('enrol', $invitation)) {
            throw new tool_exception('conflict', $prefix . 'type: this course already has a course invitation method; '
                . "change it with 'update_enrolment_method'.");
        }
        if (!$plugin->can_add_instance((int) $course->id)) {
            if ($type === 'cohort') {
                throw new tool_exception('conflict', $prefix . 'type: there is no cohort that can be synchronised with this '
                    . 'course.');
            }
            throw new tool_exception('permission_denied', $prefix . "type: you cannot add a '{$type}' method to this course.");
        }
    }

    /**
     * The fields of the instance form before the settings sent: those of the instance, or the defaults of the plugin
     * for a new one, as the core page of enrolment methods starts them.
     *
     * @param string $type Method.
     * @param \enrol_plugin $plugin Enrolment plugin.
     * @param \stdClass $course Course.
     * @param \stdClass|null $instance Instance being changed.
     * @return array
     */
    private static function form_data(string $type, \enrol_plugin $plugin, \stdClass $course, ?\stdClass $instance): array {
        $columns = ['name', 'password', 'roleid', 'enrolstartdate', 'enrolenddate', 'enrolperiod', 'expirynotify',
            'notifyall', 'expirythreshold', 'customint1', 'customint2', 'customint3', 'customint4', 'customint5',
            'customint6', 'customchar1', 'customtext1', 'customtext3'];
        if ($instance !== null) {
            $data = ['id' => (int) $instance->id, 'courseid' => (int) $instance->courseid,
                'status' => (int) $instance->status];
            foreach ($columns as $column) {
                $data[$column] = $instance->$column ?? null;
            }
        } else {
            $data = ['id' => 0, 'courseid' => (int) ($course->id ?? 0), 'status' => ENROL_INSTANCE_ENABLED,
                'name' => '', 'password' => '', 'enrolstartdate' => 0, 'enrolenddate' => 0];
            foreach ($plugin->get_instance_defaults() as $field => $value) {
                if ($field !== 'status') {
                    $data[$field] = $value;
                }
            }
        }
        if ($type === 'self') {
            // The instance form shows the two columns of the expiry notification as one value.
            if (!empty($data['notifyall']) && !empty($data['expirynotify'])) {
                $data['expirynotify'] = 2;
            }
            unset($data['notifyall']);
            $integers = ['customint1', 'customint2', 'customint3', 'customint4', 'customint5', 'customint6', 'enrolperiod',
                'expirynotify', 'expirythreshold'];
            foreach ($integers as $field) {
                $data[$field] = (int) ($data[$field] ?? 0);
            }
            $data['customtext1'] = (string) ($data['customtext1'] ?? '');
        } else if ($type === 'cohort') {
            $data['customint1'] = (int) ($data['customint1'] ?? 0);
            $data['customint2'] = (int) ($data['customint2'] ?? 0);
        } else if ($type === 'courseinvitation') {
            $data['customchar1'] = (string) ($data['customchar1'] ?? '');
            $data['customtext3'] = (string) ($data['customtext3'] ?? '');
            $data['customint3'] = (int) ($data['customint3'] ?? 0) ?: FORMAT_HTML;
        }
        $data['name'] = (string) ($data['name'] ?? '');
        $data['password'] = (string) ($data['password'] ?? '');
        $data['enrolstartdate'] = (int) ($data['enrolstartdate'] ?? 0);
        $data['enrolenddate'] = (int) ($data['enrolenddate'] ?? 0);
        // Only the fields the plugin keeps for this method.
        $keep = ['id', 'courseid', 'status', 'name', 'enrolstartdate', 'enrolenddate', 'roleid'];
        $keep = array_merge($keep, [
            'self' => ['password', 'customint1', 'customint2', 'customint3', 'customint4', 'customint5', 'customint6',
                'customtext1', 'enrolperiod', 'expirynotify', 'expirythreshold'],
            'cohort' => ['customint1', 'customint2'],
            'guest' => ['password'],
            'courseinvitation' => ['customchar1', 'customtext3', 'customint3'],
        ][$type]);
        if ($type === 'guest') {
            $keep = array_diff($keep, ['name', 'roleid', 'enrolstartdate', 'enrolenddate']);
        }
        return array_intersect_key($data, array_flip($keep));
    }

    /**
     * The role the method gives: always one of the student archetype.
     *
     * @param \enrol_plugin $plugin Enrolment plugin.
     * @param array $settings Settings sent.
     * @param \context_course|null $context Course context, null for a course that does not exist yet.
     * @param \stdClass|null $instance Instance being changed.
     * @param string $spath Path of the settings.
     * @return int Role id.
     */
    private static function role_id(
        \enrol_plugin $plugin,
        array $settings,
        ?\context_course $context,
        ?\stdClass $instance,
        string $spath
    ): int {
        $students = get_archetype_roles('student');
        if (array_key_exists('role_id', $settings)) {
            $roleid = (int) $settings['role_id'];
            if (!isset($students[$roleid])) {
                throw new tool_exception('validation_error', "{$spath}.role_id: only a role of the student archetype can be "
                    . 'given by an enrolment method of the connector, never a teacher or manager role.');
            }
        } else if ($instance !== null) {
            return (int) $instance->roleid;
        } else {
            $default = (int) $plugin->get_config('roleid');
            $first = reset($students);
            $roleid = isset($students[$default]) ? $default : ($first ? (int) $first->id : 0);
            if (!$roleid) {
                throw new tool_exception('conflict', "{$spath}.role_id: this site has no role of the student archetype.");
            }
        }
        if ($context !== null && ($instance === null || $roleid !== (int) $instance->roleid)) {
            if (!array_key_exists($roleid, get_assignable_roles($context))) {
                throw new tool_exception('permission_denied', "{$spath}.role_id: you cannot give that role in this course.");
            }
        }
        return $roleid;
    }

    /**
     * A cohort the user may view: moodle/cohort:view in its own context, as list_cohorts, and one the course can use.
     *
     * @param int $cohortid Cohort id.
     * @param \context_course|null $context Course context, null for a course that does not exist yet.
     * @param string $path Path of the setting.
     * @return \stdClass Cohort.
     */
    private static function visible_cohort(int $cohortid, ?\context_course $context, string $path): \stdClass {
        $cohort = self::cohort_record($cohortid);
        $cohortcontext = $cohort ? \context::instance_by_id((int) $cohort->contextid, IGNORE_MISSING) : null;
        if (!$cohort || !$cohortcontext || !has_capability('moodle/cohort:view', $cohortcontext)) {
            throw new tool_exception('not_found', "{$path}: cohort {$cohortid} was not found or is not visible to you.");
        }
        if ($context !== null && !array_key_exists($cohortid, cohort_get_available_cohorts($context, COHORT_ALL, 0, 0))) {
            throw new tool_exception('validation_error', "{$path}: cohort {$cohortid} cannot be used in this course.");
        }
        return $cohort;
    }

    /**
     * A cohort record, or null.
     *
     * @param int $cohortid Cohort id.
     * @return \stdClass|null
     */
    private static function cohort_record(int $cohortid): ?\stdClass {
        global $DB;
        return $cohortid > 0 ? ($DB->get_record('cohort', ['id' => $cohortid]) ?: null) : null;
    }

    /**
     * An enrolment key or guest password: plain text on one line, at most 50 characters. '' means none.
     *
     * @param string $value Value sent.
     * @param string $path Path of the setting.
     * @return string
     */
    private static function secret(string $value, string $path): string {
        if (preg_match('/[\x00-\x1F\x7F]/', $value)) {
            throw new tool_exception('validation_error', "{$path}: must be on one line, without control characters.");
        }
        $clean = text_sanitizer::clean_plain($value, 50);
        if ($clean !== $value) {
            throw new tool_exception('validation_error', "{$path}: must not start or end with spaces nor contain invisible "
                . 'characters, and has at most 50 characters.');
        }
        return $clean;
    }

    /**
     * Plain text written by the caller.
     *
     * @param string $value Value sent.
     * @param int $max Maximum length.
     * @param string $path Path of the setting.
     * @param bool $oneline Whether line breaks are refused.
     * @return string
     */
    private static function plain(string $value, int $max, string $path, bool $oneline): string {
        if (\core_text::strlen($value) > $max) {
            throw new tool_exception('validation_error', "{$path}: must have at most {$max} characters.");
        }
        if ($oneline && preg_match('/[\r\n]/', $value)) {
            throw new tool_exception('validation_error', "{$path}: must be on one line.");
        }
        return text_sanitizer::clean_plain($value, $max);
    }

    /**
     * The enrolment plugin when it is installed and enabled on the site; null otherwise.
     *
     * @param string $type Method.
     * @return \enrol_plugin|null
     */
    private static function plugin_if_enabled(string $type): ?\enrol_plugin {
        if (!in_array($type, self::TYPES, true) || !enrol_is_enabled($type)) {
            return null;
        }
        $plugin = enrol_get_plugin($type);
        if (!$plugin) {
            return null;
        }
        // Course invitation has its own switch on top of the list of enabled plugins (the core class has none).
        if ($type === 'courseinvitation' && method_exists($plugin, 'is_enabled') && !$plugin->is_enabled()) {
            return null;
        }
        return $plugin;
    }

    /**
     * First line of the summary of a new method.
     *
     * @param string $type Method.
     * @param array $plan Plan.
     * @param string $coursename Quoted course name.
     * @return string
     */
    private static function add_headline(string $type, array $plan, string $coursename): string {
        global $DB;
        $role = $plan['role'] ? self::role_name($plan['role']) : 'Student';
        switch ($type) {
            case 'self':
                return "Add a self enrolment method to the course {$coursename}, switched on: people with an account on "
                    . "the site enrol themselves as '{$role}'. "
                    . ((string) $plan['data']['password'] !== '' ? 'It works with an enrolment key (not shown here).'
                        : 'It works WITHOUT a key.');
            case 'cohort':
                $cohort = $plan['cohort'];
                $members = $cohort ? $DB->count_records('cohort_members', ['cohortid' => $cohort->id]) : 0;
                return "Add a cohort sync to the course {$coursename}, switched on: the {$members} current member(s) of "
                    . "the cohort '" . ($cohort ? self::cohort_name($cohort) : '?') . "' are enrolled at once as '{$role}', "
                    . 'and people who join the cohort later are enrolled too.';
            case 'guest':
                return "Add guest access to the course {$coursename}, switched on: "
                    . ((string) $plan['data']['password'] !== '' ? 'with a password (not shown here).'
                        : 'WITHOUT a password.');
            default:
                return "Add a course invitation method to the course {$coursename}, switched on: only people invited by "
                    . "email can enrol, as '{$role}'. The invitations themselves are managed on the site.";
        }
    }

    /**
     * Summary line of one setting, from the state the method will have.
     *
     * @param string $type Method.
     * @param string $key Setting.
     * @param array $data Form fields after the change.
     * @param array $plan Plan.
     * @return string|null
     */
    private static function setting_line(string $type, string $key, array $data, array $plan): ?string {
        switch ($key) {
            case 'name':
                return (string) $data['name'] !== '' ? "Name: '{$data['name']}'." : 'Name: the default name of the method.';
            case 'key':
                return (string) $data['password'] !== '' ? 'Enrolment key: set (not shown here).'
                    : 'Enrolment key: none, the method works WITHOUT a key.';
            case 'password':
                return (string) $data['password'] !== '' ? 'Guest password: set (not shown here).'
                    : 'Guest password: none, the course can be entered as a guest WITHOUT a password.';
            case 'group_keys':
                return 'Group enrolment keys: ' . (!empty($data['customint1'])
                    ? 'on (the key of a group also puts the person in that group).' : 'off.');
            case 'role_id':
                return $plan['role'] === null ? null : "Role given: '" . self::role_name($plan['role']) . "'.";
            case 'enrol_start':
                return 'Enrolment opens: ' . dates::shown((int) $data['enrolstartdate']) . '.';
            case 'enrol_end':
                return 'Enrolment closes: ' . dates::shown((int) $data['enrolenddate']) . '.';
            case 'enrolment_period_days':
                return !empty($data['enrolperiod'])
                    ? 'Each enrolment lasts ' . (int) ($data['enrolperiod'] / DAYSECS) . ' day(s).'
                    : 'Enrolments do not expire.';
            case 'max_enrolled':
                return !empty($data['customint3']) ? "At most {$data['customint3']} people can enrol this way."
                    : 'No limit on the number of people.';
            case 'new_enrols':
                return 'New enrolments: ' . (!empty($data['customint6']) ? 'allowed.' : 'not allowed.');
            case 'cohort_only_id':
                return $plan['onlycohort'] ? "Only members of the cohort '" . self::cohort_name($plan['onlycohort'])
                    . "' can enrol." : 'Any user can enrol (no cohort restriction).';
            case 'welcome_message':
                if (empty($data['customint4'])) {
                    return 'Welcome message: not sent.';
                }
                return 'Welcome message: sent, ' . ((string) $data['customtext1'] !== '' ? 'with its own text ('
                    . \core_text::strlen((string) $data['customtext1']) . ' characters).' : 'with the default text.');
            case 'expiry_notification':
                return 'Expiry notification: ' . [0 => 'none.', 1 => 'to the person who enrolled them.',
                    2 => 'to the person who enrolled them and to the enrolled person.'][(int) $data['expirynotify']];
            case 'expiry_threshold_days':
                return 'Notify ' . (int) ($data['expirythreshold'] / DAYSECS) . ' day(s) before an enrolment expires.';
            case 'cohort_id':
                return $plan['cohort'] ? "Cohort: '" . self::cohort_name($plan['cohort']) . "'." : null;
            case 'group_id':
                return $plan['group'] ? "Members are added to the group '" . self::label(format_string($plan['group']->name))
                    . "'." : 'Members are not added to any group.';
            case 'reminder_subject':
                return (string) $data['customchar1'] !== '' ? "Invitation subject: '{$data['customchar1']}'."
                    : 'Invitation subject: the default one.';
            case 'reminder_body':
                return (string) $data['customtext3'] !== '' ? 'Invitation text: its own text ('
                    . \core_text::strlen(text_sanitizer::to_plain((string) $data['customtext3'])) . ' characters).'
                    : 'Invitation text: the default one.';
        }
        return null;
    }

    /**
     * Properties of every setting.
     *
     * @return array
     */
    private static function settings_properties(): array {
        $date = fn(string $text): array => [
            'type' => ['string', 'null'], 'format' => 'date-time', 'maxLength' => 40,
            'description' => $text . ' ISO 8601 with a time zone; null removes it.',
        ];
        return [
            'name' => ['type' => 'string', 'maxLength' => 255,
                'description' => "Self, course invitation: name shown for the method; '' for the default name."],
            'key' => ['type' => 'string', 'maxLength' => 50,
                'description' => "Self: enrolment key people must type to enrol; '' for none. It is never shown back."],
            'group_keys' => ['type' => 'boolean',
                'description' => 'Self: whether the enrolment key of a group also puts the person in that group.'],
            'role_id' => ['type' => 'integer', 'minimum' => 1,
                'description' => 'Self, cohort, course invitation: role given; only a role of the student archetype. '
                    . 'By default the default role of the method if it is a student role.'],
            'enrol_start' => $date('Self, course invitation: from when people can enrol.'),
            'enrol_end' => $date('Self, course invitation: until when people can enrol.'),
            'enrolment_period_days' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 3650,
                'description' => 'Self: how many days each enrolment lasts; 0 for no limit.'],
            'max_enrolled' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 1000000,
                'description' => 'Self: most people who can enrol this way; 0 for no limit.'],
            'new_enrols' => ['type' => 'boolean', 'description' => 'Self: whether new enrolments are allowed.'],
            'cohort_only_id' => ['type' => 'integer', 'minimum' => 0,
                'description' => 'Self: only members of this cohort can enrol; 0 for anybody.'],
            'welcome_message' => [
                'type' => 'object', 'additionalProperties' => false, 'required' => ['send'],
                'description' => 'Self: welcome message sent on enrolment.',
                'properties' => [
                    'send' => ['type' => 'boolean', 'description' => 'Whether it is sent.'],
                    'text' => ['type' => 'string', 'maxLength' => self::MAX_WELCOME,
                        'description' => "Plain text; '' for the default text. Placeholders: {\$a->coursename}, "
                            . '{$a->fullname}, {$a->firstname}, {$a->lastname}, {$a->email}, {$a->profileurl}.'],
                ],
            ],
            'expiry_notification' => ['type' => 'string', 'enum' => array_keys(self::EXPIRY),
                'description' => 'Self: who is told before an enrolment expires.'],
            'expiry_threshold_days' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 30,
                'description' => 'Self: how many days before expiry the notification is sent.'],
            'cohort_id' => ['type' => 'integer', 'minimum' => 1,
                'description' => 'Cohort: cohort whose members are enrolled; required to add, cannot be changed.'],
            'group_id' => ['type' => 'integer', 'minimum' => 0,
                'description' => 'Cohort: existing group of the course the members are added to; 0 for none.'],
            'password' => ['type' => 'string', 'maxLength' => 50,
                'description' => "Guest: password to enter as a guest; '' for none. It is never shown back."],
            'reminder_subject' => ['type' => 'string', 'maxLength' => 255,
                'description' => "Course invitation: subject of the invitation and reminder emails; '' for the default."],
            'reminder_body' => ['type' => 'string', 'maxLength' => limits::MAX_HTML_CHARS,
                'description' => "Course invitation: HTML body of the invitation and reminder emails; '' for the default. "
                    . 'Placeholders: {firstname}, {lastname}, {coursename}, {courselink}, {startdate}, {invitetoken}.'],
        ];
    }

    /**
     * English title of a method.
     *
     * @param string $type Method.
     * @param bool $lower Lower case, inside a sentence.
     * @return string
     */
    private static function title(string $type, bool $lower = false): string {
        $title = ['self' => 'Self enrolment', 'cohort' => 'Cohort sync', 'guest' => 'Guest access',
            'courseinvitation' => 'Course invitation'][$type] ?? $type;
        return $lower ? \core_text::strtolower($title) . ' method' : $title;
    }

    /**
     * English guidance for the designer.
     *
     * @param string $type Method.
     * @return string
     */
    private static function purpose(string $type): string {
        return [
            'self' => 'Learners enrol themselves from the course page, optionally with an enrolment key the teacher '
                . 'shares; dates, a maximum and a welcome message can be set. Without a key anyone with an account '
                . 'can enrol once the course is visible.',
            'cohort' => 'Enrols every member of a site cohort as students and keeps the course in step with the cohort. '
                . 'Use it for a known group of people managed by the site.',
            'guest' => 'Lets people look at the course as guests, without enrolling and without their work being kept. '
                . 'Without a password anyone can enter.',
            'courseinvitation' => 'Pluginia course invitation: only people invited by email can enrol, with reminders '
                . 'sent by the site. The invitations are managed on the site.',
        ][$type] ?? '';
    }

    /**
     * Name of an instance as the plugin shows it, as plain text.
     *
     * @param \stdClass $instance Enrolment instance.
     * @return string
     */
    private static function instance_name(\stdClass $instance): string {
        $plugin = enrol_get_plugin((string) $instance->enrol);
        return self::label($plugin ? (string) $plugin->get_instance_name($instance) : (string) $instance->enrol);
    }

    /**
     * Name of the course as plain text.
     *
     * @param \stdClass $course Course.
     * @return string
     */
    private static function course_name(\stdClass $course): string {
        $options = !empty($course->id) ? ['context' => \context_course::instance((int) $course->id)] : [];
        return self::label(format_string((string) ($course->fullname ?? ''), true, $options));
    }

    /**
     * Name of a cohort as plain text.
     *
     * @param \stdClass $cohort Cohort.
     * @return string
     */
    private static function cohort_name(\stdClass $cohort): string {
        $context = \context::instance_by_id((int) $cohort->contextid, IGNORE_MISSING);
        return self::label(format_string((string) $cohort->name, true, $context ? ['context' => $context] : []));
    }

    /**
     * Name of a role as plain text.
     *
     * @param \stdClass $role Role.
     * @return string
     */
    private static function role_name(\stdClass $role): string {
        return self::label(role_get_name($role, null, ROLENAME_ALIAS));
    }

    /**
     * Plain text of a name Moodle formatted for HTML.
     *
     * @param string $text Formatted name.
     * @return string
     */
    private static function label(string $text): string {
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return text_sanitizer::clean_plain((string) preg_replace('/\s+/u', ' ', $text), 500);
    }
}
