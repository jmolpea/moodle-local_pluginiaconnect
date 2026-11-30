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

namespace local_pluginiaconnect\local\tool;

use core_reportbuilder\local\models\report;
use core_reportbuilder\permission;
use local_pluginiaconnect\local\config;
use local_pluginiaconnect\local\guardrail\text_sanitizer;
use local_pluginiaconnect\local\policy\eligibility;
use local_pluginiaconnect\local\policy\profile;

/**
 * Rules shared by the custom report tools of amendment 3, block C.1.
 *
 * Only reports built on a fixed list of core sources are listed or read (C.1.1). The list is closed in the
 * code: the source "Messages" (it holds the text of private messages), the sources of notes, blogs, comments,
 * files, tags, roles and forum posts, and every source of another plugin are left out, even though the Report
 * Builder discovers them by itself (T50). Task logs are left out too: their output column holds the raw output of
 * each run, which may contain credentials printed by a plugin (list_failed_tasks only returns it redacted).
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class custom_report_helper {
    /** @var string[] Report Builder sources that may be listed and read. Nothing else, ever. */
    public const SOURCES = [
        'core_user\\reportbuilder\\datasource\\users',
        'core_course\\reportbuilder\\datasource\\participants',
        'core_course\\reportbuilder\\datasource\\courses',
        'core_course\\reportbuilder\\datasource\\categories',
        'core_cohort\\reportbuilder\\datasource\\cohorts',
        'core_group\\reportbuilder\\datasource\\groups',
        'core_badges\\reportbuilder\\datasource\\badges',
        'core_badges\\reportbuilder\\datasource\\users',
        'core_competency\\reportbuilder\\datasource\\competencies',
    ];

    /** @var string[] Short name of each allowed source, as callers name it, => source class. Same list as SOURCES. */
    public const KEYS = [
        'users' => self::SOURCES[0],
        'course_participants' => self::SOURCES[1],
        'courses' => self::SOURCES[2],
        'course_categories' => self::SOURCES[3],
        'cohorts' => self::SOURCES[4],
        'groups' => self::SOURCES[5],
        'badges' => self::SOURCES[6],
        'badge_recipients' => self::SOURCES[7],
        'competencies' => self::SOURCES[8],
    ];

    /** @var string Answer for a report that is missing, not allowed or not visible: the three cannot be told apart. */
    public const NOT_FOUND = 'The report was not found, is not visible to you or is built on a source this connector '
        . 'does not read.';

    /**
     * Whether a source, as stored in a report, is in the closed list.
     *
     * @param string $source Source class as stored.
     * @return bool
     */
    public static function is_allowed(string $source): bool {
        return in_array(ltrim($source, '\\'), self::SOURCES, true);
    }

    /**
     * Stored values of the allowed sources, with and without the leading backslash, for a fixed IN list.
     *
     * @return string[]
     */
    public static function stored_values(): array {
        $values = [];
        foreach (self::SOURCES as $source) {
            $values[] = $source;
            $values[] = '\\' . $source;
        }
        return $values;
    }

    /**
     * Name of a source for people, as plain text.
     *
     * @param string $source Allowed source class.
     * @return string
     */
    public static function source_name(string $source): string {
        $class = '\\' . ltrim($source, '\\');
        if (!self::is_allowed($source) || !class_exists($class)) {
            return '';
        }
        return self::text((string) $class::get_name(), 500);
    }

    /**
     * Plain text of a value formatted by Moodle for HTML output: tags removed, hidden content dropped, entities
     * decoded (by the sanitiser) and white space collapsed.
     *
     * @param string|null $html Formatted value.
     * @param int $max Longest text kept.
     * @return string
     */
    public static function text(?string $html, int $max): string {
        $text = text_sanitizer::to_plain((string) $html);
        return text_sanitizer::clean_plain(trim((string) preg_replace('/\s+/u', ' ', $text)), $max);
    }

    /**
     * Instance of an allowed source on a report that is never saved, to read what the source offers.
     *
     * @param string $key Short name of the source, one of KEYS.
     * @return \core_reportbuilder\datasource
     */
    public static function source_instance(string $key): \core_reportbuilder\datasource {
        $class = '\\' . self::KEYS[$key];
        $persistent = new report(0, (object) ['name' => '', 'source' => self::KEYS[$key], 'type' => 0,
            'contextid' => \context_system::instance()->id, 'component' => '', 'area' => '', 'itemid' => 0,
            'uniquerows' => 0]);
        return new $class($persistent);
    }

    /**
     * Fails when custom reports are switched off on the site or the caller may not see the list of reports.
     *
     * @return void
     */
    public static function require_reports_list(): void {
        global $CFG, $USER;
        if (empty($CFG->enablecustomreports)) {
            throw new tool_exception('conflict', 'Custom reports are switched off on this site.');
        }
        // Rows of custom reports cover the whole site: a manager of one category is not enough (decision 2).
        $system = \context_system::instance();
        $sitewide = eligibility::is_eligible_in_context((int) $USER->id, profile::MANAGER, $system)
            || eligibility::is_eligible_in_context((int) $USER->id, profile::ADMIN, $system);
        if (!$sitewide || !permission::can_view_reports_list(null, $system)) {
            throw new tool_exception('permission_denied', 'Custom reports are only for managers of the whole site.');
        }
    }

    /**
     * Whether the site limits the connector to some categories or courses, or leaves hidden courses out of it
     * (the setting includehiddencourses, off by default): the Report Builder would show every course anyway.
     *
     * @return bool
     */
    public static function site_scope_is_limited(): bool {
        return self::categories_are_limited() || config::ids('excludedcourses') || !config::bool('includehiddencourses');
    }

    /**
     * Whether the site limits the connector to some categories. Cohorts live in categories, not in courses.
     *
     * @return bool
     */
    public static function categories_are_limited(): bool {
        return (bool) (config::ids('allowedcategories') || config::ids('excludedcategories'));
    }

    /**
     * Why a report cannot be read in the scope the site gives the connector, or null when it can.
     *
     * Reports on a source tied to courses or categories cannot be limited to that scope. Reports on users can, but
     * not when they show or filter by cohorts while the site limits the categories: cohorts of the categories left
     * out would show.
     *
     * @param string $source Source class of the report.
     * @param string[] $identifiers Unique identifiers of the columns and conditions of the report.
     * @return string|null
     */
    public static function scope_conflict(string $source, array $identifiers = []): ?string {
        if (ltrim($source, '\\') !== self::KEYS['users']) {
            return self::site_scope_is_limited() ? 'This site limits the connector to some categories or courses, or '
                . 'leaves hidden courses out of it, and reports on this source cover every course and category. Only '
                . 'reports on users can be read here.' : null;
        }
        if (self::categories_are_limited()) {
            foreach ($identifiers as $identifier) {
                if (str_starts_with((string) $identifier, 'cohort:')) {
                    return 'This site limits the connector to some categories, and this report shows or filters by '
                        . 'cohorts, which may belong to the categories left out. Reports on users without cohort '
                        . 'columns or conditions can be read here.';
                }
            }
        }
        return null;
    }

    /**
     * Fails with 'conflict' when a report cannot be read in the scope the site gives the connector.
     *
     * @param string $source Source class of the report.
     * @param string[] $identifiers Unique identifiers of the columns and conditions of the report.
     * @return void
     */
    public static function require_source_in_scope(string $source, array $identifiers = []): void {
        $reason = self::scope_conflict($source, $identifiers);
        if ($reason !== null) {
            throw new tool_exception('conflict', $reason);
        }
    }

    /**
     * Unique identifiers of the columns and conditions saved in some reports (never their filters, which the
     * connector does not apply).
     *
     * @param int[] $reportids Report ids.
     * @return array Report id => string[].
     */
    public static function report_identifiers(array $reportids): array {
        global $DB;
        $identifiers = array_fill_keys(array_map('intval', $reportids), []);
        if (!$identifiers) {
            return [];
        }
        [$in, $params] = $DB->get_in_or_equal(array_keys($identifiers), SQL_PARAMS_NAMED, 'pccrep');
        $rows = $DB->get_recordset_sql(
            "SELECT id, reportid, uniqueidentifier FROM {reportbuilder_column} WHERE reportid {$in}",
            $params
        );
        foreach ($rows as $row) {
            $identifiers[(int) $row->reportid][] = (string) $row->uniqueidentifier;
        }
        $rows->close();
        $rows = $DB->get_recordset_sql(
            "SELECT id, reportid, uniqueidentifier FROM {reportbuilder_filter} WHERE iscondition = 1 AND reportid {$in}",
            $params
        );
        foreach ($rows as $row) {
            $identifiers[(int) $row->reportid][] = (string) $row->uniqueidentifier;
        }
        $rows->close();
        return $identifiers;
    }

    /**
     * Why a Report Builder column is not returned through the connector, or null when it may be.
     *
     * E-mail addresses follow the setting showemails ({@see people::may_see_emails()}), custom profile fields
     * the list profilefields ({@see people::custom_fields()}), and the ID number and contact details are never
     * returned, as in every other tool that returns people.
     *
     * @param string $identifier Unique identifier of the column, as entity:column.
     * @param bool $emails Result of {@see people::may_see_emails()} for the call.
     * @return string|null
     */
    public static function column_withheld(string $identifier, bool $emails): ?string {
        $parts = explode(':', $identifier, 2);
        $name = \core_text::strtolower($parts[1] ?? $parts[0]);
        if (!$emails && str_starts_with($name, 'email')) {
            return 'E-mail addresses are not shared through the connector on this site, or not with you.';
        }
        // The ID number and the contact details of a person are never returned by the connector (people::describe).
        $entity = \core_text::strtolower(isset($parts[1]) ? $parts[0] : '');
        if (
            in_array($name, ['phone1', 'phone2', 'address'], true)
            || ($name === 'idnumber' && str_starts_with($entity, 'user'))
        ) {
            return 'The ID number and the contact details of people are not shared through the connector.';
        }
        if (str_starts_with($name, 'profilefield_')) {
            $allowed = array_map(static fn($field) => \core_text::strtolower($field), config::lines('profilefields'));
            if (!in_array(substr($name, strlen('profilefield_')), $allowed, true)) {
                return 'This custom profile field is not shared through the connector on this site.';
            }
        }
        return null;
    }

    /**
     * A custom report the caller may see and that is built on an allowed source, or 'not_found'.
     *
     * @param int $reportid Report id.
     * @return report
     */
    public static function visible_report(int $reportid): report {
        self::require_reports_list();
        $record = report::get_record(['id' => $reportid, 'type' => 0]);
        if (!$record || !self::is_allowed((string) $record->get('source'))) {
            throw new tool_exception('not_found', self::NOT_FOUND);
        }
        if (!class_exists('\\' . ltrim((string) $record->get('source'), '\\')) || !permission::can_view_report($record)) {
            throw new tool_exception('not_found', self::NOT_FOUND);
        }
        return $record;
    }
}
