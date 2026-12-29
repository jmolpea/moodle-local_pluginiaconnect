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

namespace local_pluginiaconnect\local;

use local_pluginiaconnect\admin\callbacks;
use local_pluginiaconnect\local\mcp\tool_registry;
use local_pluginiaconnect\local\policy\profile;
use local_pluginiaconnect\local\policy\site_policy;
use local_pluginiaconnect\local\tool\tool_requirement;

/**
 * The tool × profile matrix and the approval mode of each write tool, as the administrator edits them.
 *
 * Storage is the one {@see site_policy} reads: settings "tool_<name>_<profile>" (0/1)
 * and "approval_<name>". The administrator can switch cells off and tighten an
 * approval mode; a cell below the minimum profile of the tool does not exist, and an
 * approval mode below the minimum of the catalogue is refused.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class tools_matrix {
    /**
     * Current state of the matrix.
     *
     * @return array[] One row per tool: name, title, write, profile, scope, capabilities, minapproval,
     *                 approval, modes (allowed approval modes) and cells (profile => enabled, only applicable profiles).
     */
    public static function rows(): array {
        $rows = [];
        foreach (tool_registry::all() as $name => $class) {
            $requirement = $class::requirement();
            $cells = [];
            foreach (profile::all() as $profile) {
                if (profile::at_least($profile, $requirement->profile)) {
                    $cells[$profile] = site_policy::is_tool_enabled($name, $profile);
                }
            }
            $rows[] = [
                'name' => $name,
                'title' => $class::definition()->title,
                'write' => $requirement->write,
                'profile' => $requirement->profile,
                'scope' => $requirement->scope,
                'capabilities' => $requirement->capabilities,
                'minapproval' => $requirement->approval,
                'approval' => self::stored_approval($name, $requirement->approval),
                'modes' => self::allowed_modes($requirement->approval),
                'cells' => $cells,
            ];
        }
        return $rows;
    }

    /**
     * Approval modes an administrator may choose for a tool: its minimum and anything stricter.
     *
     * @param string $minimum Minimum mode fixed by the catalogue.
     * @return string[]
     */
    public static function allowed_modes(string $minimum): array {
        $floor = tool_requirement::APPROVAL_RANK[$minimum] ?? PHP_INT_MAX;
        $modes = [];
        foreach (tool_requirement::APPROVAL_RANK as $mode => $rank) {
            if ($rank >= $floor) {
                $modes[] = $mode;
            }
        }
        return $modes;
    }

    /**
     * Saves the matrix.
     *
     * Unknown tools, profiles below the minimum of a tool and approval modes below
     * the catalogue minimum are ignored: nothing a form sends can widen the catalogue.
     *
     * @param array $cells Tool name => [profile => bool].
     * @param array $approvals Tool name => approval mode, for write tools.
     * @return int Number of settings that changed.
     */
    public static function save(array $cells, array $approvals): int {
        // What the review page shows and what is written come from the same comparison.
        $diff = self::diff($cells, $approvals);
        foreach ($diff['cells'] as $cell) {
            set_config("tool_{$cell['tool']}_{$cell['profile']}", $cell['enabled'] ? 1 : 0, config::COMPONENT);
        }
        foreach ($diff['approvals'] as $approval) {
            set_config("approval_{$approval['tool']}", $approval['to'], config::COMPONENT);
        }
        $changed = count($diff['cells']) + count($diff['approvals']);
        if ($changed) {
            // Tool availability decides which scopes a consent can grant: drop every cached answer.
            callbacks::policy_changed();
        }
        return $changed;
    }

    /**
     * What saving a matrix would change, without changing anything (0.6.0: "See what changes before saving").
     *
     * The rules are the ones of {@see self::save()}, which writes exactly this: unknown tools, profiles below the
     * minimum of a tool and approval modes below the catalogue minimum are ignored, and a cell that is not sent
     * counts as switched off.
     *
     * @param array $cells Tool name => [profile => bool].
     * @param array $approvals Tool name => approval mode, for write tools.
     * @return array ['cells' => [[tool, profile, enabled (bool, the new value)], ...],
     *               'approvals' => [[tool, from, to], ...]], in the order of the catalogue.
     */
    public static function diff(array $cells, array $approvals): array {
        $diff = ['cells' => [], 'approvals' => []];
        foreach (tool_registry::all() as $name => $class) {
            $requirement = $class::requirement();
            foreach (profile::all() as $profile) {
                if (!profile::at_least($profile, $requirement->profile)) {
                    continue;
                }
                $new = !empty($cells[$name][$profile]);
                if (site_policy::is_tool_enabled($name, $profile) !== $new) {
                    $diff['cells'][] = ['tool' => $name, 'profile' => $profile, 'enabled' => $new];
                }
            }
            if (!$requirement->write) {
                continue;
            }
            $mode = $approvals[$name] ?? null;
            $stored = self::stored_approval($name, $requirement->approval);
            if (is_string($mode) && in_array($mode, self::allowed_modes($requirement->approval), true) && $mode !== $stored) {
                $diff['approvals'][] = ['tool' => $name, 'from' => $stored, 'to' => $mode];
            }
        }
        return $diff;
    }

    /**
     * The saved matrix in the shape {@see self::save()} takes, optionally with some changes on top.
     *
     * The review page carries only the changes it showed; this puts them back on what is saved now. Whatever is
     * not a known tool, an existing cell or the approval mode of a write tool is dropped here, and save() applies
     * its own rules after that.
     *
     * @param array $changes ['cells' => [tool => [profile => 0|1]], 'approvals' => [tool => mode]]; both optional.
     * @return array [cells, approvals]
     */
    public static function overlay(array $changes = []): array {
        $cells = [];
        $approvals = [];
        foreach (self::rows() as $row) {
            $name = $row['name'];
            $cells[$name] = $row['cells'];
            if ($row['write']) {
                $approvals[$name] = $row['approval'];
            }
        }
        foreach (is_array($changes['cells'] ?? null) ? $changes['cells'] : [] as $name => $profiles) {
            foreach (is_array($profiles) ? $profiles : [] as $profile => $enabled) {
                if (isset($cells[$name][$profile]) && is_scalar($enabled)) {
                    $cells[$name][$profile] = !empty($enabled);
                }
            }
        }
        foreach (is_array($changes['approvals'] ?? null) ? $changes['approvals'] : [] as $name => $mode) {
            if (isset($approvals[$name]) && is_string($mode)) {
                $approvals[$name] = $mode;
            }
        }
        return [$cells, $approvals];
    }

    /**
     * The changes of a comparison in the shape {@see self::overlay()} takes, as the review page carries them.
     *
     * @param array $diff Result of {@see self::diff()}.
     * @return array ['cells' => [tool => [profile => 0|1]], 'approvals' => [tool => mode]]
     */
    public static function changes(array $diff): array {
        $changes = ['cells' => [], 'approvals' => []];
        foreach ($diff['cells'] as $cell) {
            $changes['cells'][$cell['tool']][$cell['profile']] = $cell['enabled'] ? 1 : 0;
        }
        foreach ($diff['approvals'] as $approval) {
            $changes['approvals'][$approval['tool']] = $approval['to'];
        }
        return $changes;
    }

    /**
     * Fingerprint of what is saved now. The review page keeps the one it compared with: if somebody else saved in
     * the meantime the comparison is shown again instead of saving over a state the administrator did not see.
     *
     * @return string
     */
    public static function fingerprint(): string {
        return hash('sha256', json_encode(self::overlay()));
    }

    /**
     * Approval mode chosen for a tool, never below the catalogue minimum.
     *
     * @param string $name Tool name.
     * @param string $minimum Catalogue minimum.
     * @return string
     */
    private static function stored_approval(string $name, string $minimum): string {
        $stored = get_config(config::COMPONENT, "approval_{$name}");
        if (!is_string($stored) || !isset(tool_requirement::APPROVAL_RANK[$stored])) {
            return $minimum;
        }
        return tool_requirement::stricter($minimum, $stored);
    }
}
