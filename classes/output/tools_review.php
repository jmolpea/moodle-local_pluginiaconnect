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

namespace local_pluginiaconnect\output;

use local_pluginiaconnect\local\config;
use local_pluginiaconnect\local\mcp\tool_registry;
use local_pluginiaconnect\local\tools_matrix;

/**
 * "Actions by profile": what would change if the administrator saved, before anything is saved (0.6.0).
 *
 * It shows a comparison made by {@see tools_matrix::diff()} in three groups (actions switched on, actions switched
 * off and extra steps changed) and carries only those changes, with the fingerprint of the saved state they were
 * compared with, to the two buttons: save them, or go back to the form with them still chosen.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class tools_review implements \renderable, \templatable {
    /** @var array Result of tools_matrix::diff(). */
    private array $diff;
    /** @var \moodle_url URL the buttons post to. */
    private \moodle_url $action;
    /** @var bool Whether the saved state changed while the administrator was reviewing. */
    private bool $stale;

    /**
     * Constructor.
     *
     * @param array $diff Result of {@see tools_matrix::diff()}, with at least one change.
     * @param \moodle_url $action URL the buttons post to.
     * @param bool $stale Whether the saved state changed while the administrator was reviewing.
     */
    public function __construct(array $diff, \moodle_url $action, bool $stale = false) {
        $this->diff = $diff;
        $this->action = $action;
        $this->stale = $stale;
    }

    /**
     * Data of the template.
     *
     * @param \renderer_base $output Renderer.
     * @return array
     */
    public function export_for_template(\renderer_base $output): array {
        $component = config::COMPONENT;
        $tools = tool_registry::all();
        $describe = static function (string $name) use ($tools, $component): array {
            $class = $tools[$name] ?? null;
            return [
                'title' => $class ? $class::definition()->title : $name,
                'name' => $name,
                'write' => $class ? $class::requirement()->write : false,
                'kind' => get_string($class && $class::requirement()->write ? 'audit_kind_write' : 'audit_kind_read', $component),
            ];
        };
        // One line for each action, with the profiles that gain it or lose it.
        $groups = [1 => [], 0 => []];
        foreach ($this->diff['cells'] as $cell) {
            $groups[$cell['enabled'] ? 1 : 0][$cell['tool']][] = get_string('profile_' . $cell['profile'], $component);
        }
        $lines = static function (array $group) use ($describe): array {
            $lines = [];
            foreach ($group as $name => $profiles) {
                $lines[] = $describe($name) + [
                    'profiles' => get_string('tools_review_profiles', config::COMPONENT, implode(', ', $profiles)),
                ];
            }
            return $lines;
        };
        $approvals = [];
        foreach ($this->diff['approvals'] as $approval) {
            $approvals[] = $describe($approval['tool']) + [
                'change' => get_string('tools_review_mode', $component, (object) [
                    'from' => get_string('approval_' . $approval['from'], $component),
                    'to' => get_string('approval_' . $approval['to'], $component),
                ]),
            ];
        }
        $total = count($this->diff['cells']) + count($this->diff['approvals']);
        return [
            'intro' => get_string('tools_review_intro', $component, $total),
            'stale' => $this->stale,
            'on' => $lines($groups[1]),
            'hason' => !empty($groups[1]),
            'onheading' => get_string('tools_review_on', $component, count($groups[1])),
            'off' => $lines($groups[0]),
            'hasoff' => !empty($groups[0]),
            'offheading' => get_string('tools_review_off', $component, count($groups[0])),
            'approvals' => $approvals,
            'hasapprovals' => !empty($approvals),
            'approvalsheading' => get_string('tools_review_approvals', $component, count($approvals)),
            'actionurl' => $this->action->out(false),
            'sesskey' => sesskey(),
            'changes' => json_encode(tools_matrix::changes($this->diff)),
            'basis' => tools_matrix::fingerprint(),
        ];
    }
}
