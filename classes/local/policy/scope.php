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

namespace local_pluginiaconnect\local\policy;

use local_pluginiaconnect\local\config;

/**
 * OAuth scopes of the connector.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class scope {
    /** @var string Scope that allows issuing a refresh token. */
    public const OFFLINE = 'offline_access';

    /** @var array Scope => [minimum profile, is write]. Order is the order of the metadata document. */
    private const DEFINITIONS = [
        'profile' => [profile::STUDENT, false],
        'courses.read' => [profile::STUDENT, false],
        'grades.read' => [profile::STUDENT, false],
        'participants.read' => [profile::TEACHER, false],
        'content.write' => [profile::TEACHER, true],
        'grades.write' => [profile::TEACHER, true],
        'messages.write' => [profile::TEACHER, true],
        'manage.read' => [profile::MANAGER, false],
        'enrol.write' => [profile::MANAGER, true],
        'manage.write' => [profile::MANAGER, true],
        'users.read' => [profile::MANAGER, false],
        'users.write' => [profile::ADMIN, true],
        'site.read' => [profile::ADMIN, false],
        'reports.read' => [profile::TEACHER, false],
        'reports.write' => [profile::MANAGER, true],
        'forums.read' => [profile::STUDENT, false],
        'forums.write' => [profile::TEACHER, true],
        'extensions.read' => [profile::TEACHER, false],
        'extensions.write' => [profile::TEACHER, true],
        // Amendment 3, C.4 and C.5: scopes that only tools of the extended connection (D31) use.
        'notifications.read' => [profile::STUDENT, false],
        'privacy.read' => [profile::ADMIN, false],
        'groups.write' => [profile::TEACHER, true],
        'completion.write' => [profile::TEACHER, true],
        'calendar.write' => [profile::TEACHER, true],
        'notes.write' => [profile::TEACHER, true],
        // Amendment 3, sixth batch (encargo 1126-06): administration of accounts (amendment 2, D22) and privacy.
        'admin.write' => [profile::ADMIN, true],
        'privacy.write' => [profile::ADMIN, true],
        // Amendment 3, part E, seventh batch (encargo 1127): the user's own private conversations and manual badges.
        'conversations.read' => [profile::TEACHER, false],
        'conversations.write' => [profile::TEACHER, true],
        'badges.write' => [profile::TEACHER, true],
        // Amendment 4, E4-9: building and editing courses, only tools of the course-building connection use them.
        'build.read' => [profile::TEACHER, false],
        'build.write' => [profile::TEACHER, true],
        self::OFFLINE => [profile::STUDENT, false],
    ];

    /**
     * @var array Areas the user ticks one by one on the consent page (amendment 2, D21 and D22): area => scopes.
     *      A scope of an area is only granted when its box is ticked, so a consent given before the area existed
     *      is never widened by switching its tools on.
     */
    public const AREAS = [
        'reports' => ['reports.read', 'reports.write'],
        'forums' => ['forums.read', 'forums.write'],
        'extensions' => ['extensions.read', 'extensions.write'],
        'notifications' => ['notifications.read'],
        'privacy' => ['privacy.read', 'privacy.write'],
        'groups' => ['groups.write'],
        'completion' => ['completion.write'],
        'calendar' => ['calendar.write'],
        'notes' => ['notes.write'],
        'admin' => ['admin.write'],
        'conversations' => ['conversations.read', 'conversations.write'],
        'badges' => ['badges.write'],
        'build' => ['build.read', 'build.write'],
    ];

    /** @var string[] Minimal read set advertised by the protected resource metadata and the 401 challenge. */
    public const BASELINE = ['profile', 'courses.read', 'grades.read', self::OFFLINE];

    /**
     * All scope names.
     *
     * @return string[]
     */
    public static function all(): array {
        return array_keys(self::DEFINITIONS);
    }

    /**
     * Whether a value is a known scope.
     *
     * @param string $scope Value to check.
     * @return bool
     */
    public static function is_valid(string $scope): bool {
        return isset(self::DEFINITIONS[$scope]);
    }

    /**
     * Whether a scope allows changes.
     *
     * @param string $scope Scope name.
     * @return bool
     */
    public static function is_write(string $scope): bool {
        return self::DEFINITIONS[$scope][1] ?? false;
    }

    /**
     * Minimum profile of a scope.
     *
     * @param string $scope Scope name.
     * @return string|null
     */
    public static function minimum_profile(string $scope): ?string {
        return self::DEFINITIONS[$scope][0] ?? null;
    }

    /**
     * Area a scope belongs to, or null for the scopes granted with the access level alone.
     *
     * @param string $scope Scope name.
     * @return string|null
     */
    public static function area_of(string $scope): ?string {
        foreach (self::AREAS as $area => $scopes) {
            if (in_array($scope, $scopes, true)) {
                return $area;
            }
        }
        return null;
    }

    /**
     * Drops the scopes of the areas the user did not tick.
     *
     * @param string[] $scopes Scopes otherwise granted.
     * @param string[] $areas Areas ticked on the consent page.
     * @return string[]
     */
    public static function within_areas(array $scopes, array $areas): array {
        return array_values(array_filter($scopes, static function (string $name) use ($areas): bool {
            $area = self::area_of($name);
            return $area === null || in_array($area, $areas, true);
        }));
    }

    /**
     * Every scope a profile may hold.
     *
     * @param string $profile Profile name.
     * @return string[]
     */
    public static function max_for_profile(string $profile): array {
        $scopes = [];
        foreach (self::DEFINITIONS as $name => $definition) {
            if (profile::at_least($profile, $definition[0])) {
                $scopes[] = $name;
            }
        }
        return $scopes;
    }

    /**
     * Parses a space separated scope string, dropping unknown values and duplicates.
     *
     * @param string $value Scope string.
     * @return string[]
     */
    public static function parse(string $value): array {
        $scopes = [];
        foreach (preg_split('/\s+/', trim($value)) as $name) {
            if ($name !== '' && self::is_valid($name) && !in_array($name, $scopes, true)) {
                $scopes[] = $name;
            }
        }
        return $scopes;
    }

    /**
     * Scopes to grant: requested, cut down by profile, access level and site state.
     * Every layer can only remove scopes.
     *
     * @param string[]|null $requested Scopes asked by the client; null when the request had none.
     * @param string $profile Profile chosen by the user.
     * @param bool $write Whether the user chose "read and changes".
     * @param int $userid User the grant is for.
     * @param string[]|null $activescopes Scopes with at least one enabled tool for the profile; null to skip this cut.
     * @return string[]
     */
    public static function granted(
        ?array $requested,
        string $profile,
        bool $write,
        int $userid,
        ?array $activescopes = null
    ): array {
        $max = self::max_for_profile($profile);
        $candidates = $requested === null ? $max : array_values(array_intersect($max, $requested));
        $canwrite = $write && !config::bool('readonlymode') && eligibility::can_write_somewhere($userid);
        $granted = [];
        foreach ($candidates as $name) {
            if (self::is_write($name) && !$canwrite) {
                continue;
            }
            if (
                $activescopes !== null && $name !== self::OFFLINE && $name !== 'profile'
                && !in_array($name, $activescopes, true)
            ) {
                continue;
            }
            $granted[] = $name;
        }
        return $granted;
    }
}
