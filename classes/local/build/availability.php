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

use local_pluginiaconnect\local\tool\tool_exception;

/**
 * Access restrictions of sections and activities (amendment 4, section 3.1) in a simple form that the connector
 * translates to the JSON of core_availability.
 *
 * The simple form has five members, all optional, joined with AND:
 * - from, until: dates (availability_date, '>=' and '<');
 * - after_completion_of: activities that must be complete (availability_completion, COMPLETION_COMPLETE), each one a
 *   ref of the plan or the cmid of an activity of the same course;
 * - min_grade_in: {activity, min}, a minimum percentage (0–100) in the grade of an activity (availability_grade);
 * - group_ids: groups of the course; the student must be in one of them (availability_group, joined with OR).
 *
 * Every condition is shown greyed out to students who do not meet it (never hidden completely).
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class availability {
    /** @var int Most activities in after_completion_of and most groups in group_ids. */
    public const MAX_ITEMS = 50;
    /** @var string Pattern of a plan ref (amendment 4, section 3). */
    public const REF_PATTERN = '^[a-z0-9_-]{1,40}$';

    /**
     * JSON schema of the simple object.
     *
     * @return array
     */
    public static function schema(): array {
        $activity = [
            'type' => ['string', 'integer'], 'pattern' => self::REF_PATTERN, 'maxLength' => 40, 'minimum' => 1,
            'description' => 'Ref of an activity of the plan, or the cmid of an existing activity of the same course.',
        ];
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'description' => 'Optional access restriction; all the conditions given must be met. Students who do not '
                . 'meet them see the item greyed out with the conditions.',
            'properties' => [
                'from' => [
                    'type' => 'string', 'format' => 'date-time', 'maxLength' => 40,
                    'description' => 'Available from this date-time (ISO 8601 with time zone).',
                ],
                'until' => [
                    'type' => 'string', 'format' => 'date-time', 'maxLength' => 40,
                    'description' => 'Available until this date-time (ISO 8601 with time zone).',
                ],
                'after_completion_of' => [
                    'type' => 'array', 'minItems' => 1, 'maxItems' => self::MAX_ITEMS, 'uniqueItems' => true,
                    'items' => $activity,
                    'description' => 'Activities the student must have completed first. They must track completion.',
                ],
                'min_grade_in' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['activity', 'min'],
                    'properties' => [
                        'activity' => $activity,
                        'min' => [
                            'type' => 'number', 'minimum' => 0, 'maximum' => 100,
                            'description' => 'Minimum grade, as a percentage of the maximum grade.',
                        ],
                    ],
                    'description' => 'Minimum grade the student must have in a graded activity.',
                ],
                'group_ids' => [
                    'type' => 'array', 'minItems' => 1, 'maxItems' => self::MAX_ITEMS, 'uniqueItems' => true,
                    'items' => ['type' => 'integer', 'minimum' => 1],
                    'description' => 'Groups of the course; the student must belong to one of them.',
                ],
            ],
        ];
    }

    /**
     * Checks a simple object without resolving the refs of the plan.
     *
     * Completion conditions need completion tracking in the course: the check reads $course->enablecompletion, so a
     * caller validating a plan that turns completion on passes the course as it will be.
     *
     * @param array $simple Simple object.
     * @param \stdClass $course Course the restricted item is in.
     * @param array $knownrefs Refs of the plan that will exist when the restriction is applied.
     * @param string $path Path of the availability object, e.g. 'sections[1].availability'.
     * @return void
     * @throws tool_exception validation_error.
     */
    public static function validate(array $simple, \stdClass $course, array $knownrefs, string $path): void {
        self::check($simple, $course, $knownrefs, null, $path);
    }

    /**
     * Translates a simple object to the JSON of core_availability, checking everything.
     *
     * @param array $simple Simple object.
     * @param \stdClass $course Course the restricted item is in.
     * @param array $refs Plan ref => cmid of an activity that already exists.
     * @param string $path Path of the availability object.
     * @return string|null JSON, or null when the object has no condition.
     * @throws tool_exception validation_error.
     */
    public static function to_json(array $simple, \stdClass $course, array $refs, string $path): ?string {
        global $CFG;
        require_once($CFG->libdir . '/completionlib.php');
        $resolved = self::check($simple, $course, array_keys($refs), $refs, $path);
        $conditions = [];
        if ($resolved['from']) {
            $conditions[] = (object) ['type' => 'date', 'd' => '>=', 't' => $resolved['from']];
        }
        if ($resolved['until']) {
            $conditions[] = (object) ['type' => 'date', 'd' => '<', 't' => $resolved['until']];
        }
        foreach ($resolved['completion'] as $cmid) {
            $conditions[] = (object) ['type' => 'completion', 'cm' => $cmid, 'e' => COMPLETION_COMPLETE];
        }
        if ($resolved['grade'] !== null) {
            $conditions[] = (object) ['type' => 'grade', 'id' => $resolved['grade'][0], 'min' => $resolved['grade'][1]];
        }
        $groups = array_map(fn(int $id): \stdClass => (object) ['type' => 'group', 'id' => $id], $resolved['groups']);
        if (count($groups) === 1) {
            $conditions[] = $groups[0];
        } else if (count($groups) > 1) {
            // A nested tree: only the root carries show flags.
            $conditions[] = (object) ['op' => '|', 'c' => $groups];
        }
        if (!$conditions) {
            return null;
        }
        $tree = (object) ['op' => '&', 'c' => $conditions, 'showc' => array_fill(0, count($conditions), true)];
        // The core parses the structure as it would when loading it: a mistake here is a programming error.
        new \core_availability\tree($tree);
        return json_encode($tree);
    }

    /**
     * Plain-text lines describing a simple object, for summaries. The object was validated before.
     *
     * @param array $simple Simple object.
     * @return string[]
     */
    public static function describe(array $simple): array {
        $lines = [];
        foreach (['from' => 'Available from', 'until' => 'Available until'] as $key => $label) {
            if (isset($simple[$key]) && is_string($simple[$key]) && $simple[$key] !== '') {
                try {
                    $lines[] = $label . ' ' . dates::shown(dates::parse($simple[$key], $key)) . '.';
                } catch (tool_exception $e) {
                    $lines[] = $label . ' an invalid date.';
                }
            }
        }
        if (!empty($simple['after_completion_of']) && is_array($simple['after_completion_of'])) {
            $lines[] = 'Only after completing: ' . implode(', ', array_map(
                [self::class, 'activity_label'],
                $simple['after_completion_of']
            )) . '.';
        }
        if (!empty($simple['min_grade_in']) && is_array($simple['min_grade_in'])) {
            $lines[] = 'Only with at least ' . self::number($simple['min_grade_in']['min'] ?? 0) . '% in '
                . self::activity_label($simple['min_grade_in']['activity'] ?? '') . '.';
        }
        if (!empty($simple['group_ids']) && is_array($simple['group_ids'])) {
            $lines[] = 'Only for members of the group' . (count($simple['group_ids']) > 1 ? 's' : '') . ' '
                . implode(', ', array_map('intval', $simple['group_ids'])) . '.';
        }
        return $lines;
    }

    /**
     * Simple object back from a stored availability JSON, as far as it can be expressed. A condition the simple form
     * cannot express (another plugin, a negation, OR at the root, a maximum grade, a hidden condition...) adds
     * 'other' => true, which is not part of the input schema.
     *
     * @param string|null $json Stored availability.
     * @return array
     */
    public static function from_json(?string $json): array {
        global $DB;
        if ($json === null || trim($json) === '') {
            return [];
        }
        $tree = json_decode($json);
        if (!is_object($tree) || !isset($tree->op) || !isset($tree->c) || !is_array($tree->c)) {
            return ['other' => true];
        }
        $simple = [];
        $other = false;
        if ($tree->op !== '&') {
            return ['other' => true];
        }
        if (isset($tree->showc) && is_array($tree->showc) && in_array(false, $tree->showc, true)) {
            $other = true;
        }
        foreach ($tree->c as $child) {
            if (!is_object($child)) {
                $other = true;
                continue;
            }
            if (isset($child->op)) {
                $groups = self::group_ids_of($child);
                if ($groups === null) {
                    $other = true;
                } else {
                    $simple['group_ids'] = array_values(array_unique(array_merge($simple['group_ids'] ?? [], $groups)));
                }
                continue;
            }
            $type = $child->type ?? '';
            if ($type === 'date' && isset($child->t) && is_int($child->t) && in_array($child->d ?? '', ['>=', '<'], true)) {
                $key = $child->d === '>=' ? 'from' : 'until';
                if (isset($simple[$key])) {
                    $other = true;
                } else {
                    $simple[$key] = dates::iso($child->t);
                }
            } else if ($type === 'completion' && (int) ($child->cm ?? 0) > 0 && (int) ($child->e ?? 0) === 1) {
                $simple['after_completion_of'][] = (int) $child->cm;
            } else if (
                $type === 'grade' && isset($child->id, $child->min) && !isset($child->max) && !isset($simple['min_grade_in'])
            ) {
                $cmid = self::cmid_of_grade_item((int) $child->id);
                if ($cmid === null) {
                    $other = true;
                } else {
                    $simple['min_grade_in'] = ['activity' => $cmid, 'min' => $child->min + 0];
                }
            } else if ($type === 'group' && isset($child->id) && is_int($child->id) && $child->id > 0) {
                $simple['group_ids'] = array_values(array_unique(array_merge($simple['group_ids'] ?? [], [$child->id])));
            } else {
                $other = true;
            }
        }
        if ($other) {
            $simple['other'] = true;
        }
        return $simple;
    }

    /**
     * Checks a simple object and resolves what can be resolved.
     *
     * @param array $simple Simple object.
     * @param \stdClass $course Course.
     * @param array $knownrefs Refs that will exist.
     * @param array|null $refs Ref => cmid when resolving, null when only validating.
     * @param string $path Path of the availability object.
     * @return array from, until, completion (cmids), grade ([grade item id, min] or null), groups.
     */
    private static function check(array $simple, \stdClass $course, array $knownrefs, ?array $refs, string $path): array {
        global $CFG, $DB;
        $resolved = ['from' => 0, 'until' => 0, 'completion' => [], 'grade' => null, 'groups' => []];
        $allowed = ['from', 'until', 'after_completion_of', 'min_grade_in', 'group_ids'];
        foreach (array_keys($simple) as $key) {
            if (!in_array($key, $allowed, true)) {
                throw self::error($path, 'has an unknown member; the members are ' . implode(', ', $allowed) . '.');
            }
        }
        if (!$simple) {
            return $resolved;
        }
        if (empty($CFG->enableavailability)) {
            throw self::error($path, 'restrictions of access are turned off on this site.');
        }
        $enabled = \core_plugin_manager::instance()->get_enabled_plugins('availability') ?? [];
        $needs = [
            'from' => 'date', 'until' => 'date', 'after_completion_of' => 'completion',
            'min_grade_in' => 'grade', 'group_ids' => 'group',
        ];
        foreach ($needs as $key => $plugin) {
            if (array_key_exists($key, $simple) && !array_key_exists($plugin, $enabled)) {
                throw self::error("{$path}.{$key}", "the '{$plugin}' restriction is turned off on this site.");
            }
        }

        foreach (['from', 'until'] as $key) {
            if (array_key_exists($key, $simple)) {
                if (!is_string($simple[$key]) || $simple[$key] === '') {
                    throw self::error("{$path}.{$key}", 'must be an ISO 8601 date-time with a time zone.');
                }
                $resolved[$key] = dates::parse($simple[$key], "{$path}.{$key}");
            }
        }
        if ($resolved['from'] && $resolved['until'] && $resolved['until'] <= $resolved['from']) {
            throw self::error("{$path}.until", "must be later than 'from'.");
        }

        if (array_key_exists('after_completion_of', $simple)) {
            $list = $simple['after_completion_of'];
            if (!is_array($list) || !array_is_list($list) || !$list || count($list) > self::MAX_ITEMS) {
                throw self::error("{$path}.after_completion_of", 'must be a list of 1 to ' . self::MAX_ITEMS . ' activities.');
            }
            if (empty($course->enablecompletion)) {
                throw self::error("{$path}.after_completion_of", 'completion tracking is not enabled in the course.');
            }
            foreach ($list as $index => $item) {
                $itempath = "{$path}.after_completion_of[{$index}]";
                $cm = self::activity($item, $course, $knownrefs, $refs, $itempath);
                if ($cm !== null) {
                    if ((int) $cm->completion === 0) {
                        throw self::error($itempath, 'that activity does not track completion.');
                    }
                    $resolved['completion'][] = (int) $cm->id;
                }
            }
            $resolved['completion'] = array_values(array_unique($resolved['completion']));
        }

        if (array_key_exists('min_grade_in', $simple)) {
            $grade = $simple['min_grade_in'];
            $gradepath = "{$path}.min_grade_in";
            if (!is_array($grade) || !array_key_exists('activity', $grade) || !array_key_exists('min', $grade)) {
                throw self::error($gradepath, "must have 'activity' and 'min'.");
            }
            if (array_diff(array_keys($grade), ['activity', 'min'])) {
                throw self::error($gradepath, "has an unknown member; the members are activity, min.");
            }
            $min = $grade['min'];
            if ((!is_int($min) && !is_float($min)) || !is_finite((float) $min) || $min < 0 || $min > 100) {
                throw self::error("{$gradepath}.min", 'must be a percentage between 0 and 100.');
            }
            $cm = self::activity($grade['activity'], $course, $knownrefs, $refs, "{$gradepath}.activity");
            if ($cm !== null) {
                $itemid = $DB->get_field('grade_items', 'id', [
                    'courseid' => (int) $course->id, 'itemtype' => 'mod', 'itemmodule' => $cm->modname,
                    'iteminstance' => (int) $cm->instance, 'itemnumber' => 0,
                ]);
                if (!$itemid) {
                    throw self::error("{$gradepath}.activity", 'that activity has no grade.');
                }
                $resolved['grade'] = [(int) $itemid, is_int($min) ? $min : (float) $min];
            }
        }

        if (array_key_exists('group_ids', $simple)) {
            $list = $simple['group_ids'];
            if (!is_array($list) || !array_is_list($list) || !$list || count($list) > self::MAX_ITEMS) {
                throw self::error("{$path}.group_ids", 'must be a list of 1 to ' . self::MAX_ITEMS . ' groups.');
            }
            foreach ($list as $index => $groupid) {
                $exists = is_int($groupid) && $groupid > 0
                    && $DB->record_exists('groups', ['id' => $groupid, 'courseid' => (int) $course->id]);
                if (!$exists) {
                    throw self::error("{$path}.group_ids[{$index}]", 'is not a group of this course.');
                }
                $resolved['groups'][] = $groupid;
            }
            $resolved['groups'] = array_values(array_unique($resolved['groups']));
        }
        return $resolved;
    }

    /**
     * Checks a reference to an activity: a ref of the plan or a cmid of the course.
     *
     * @param mixed $item Ref or cmid.
     * @param \stdClass $course Course.
     * @param array $knownrefs Refs that will exist.
     * @param array|null $refs Ref => cmid when resolving, null when only validating.
     * @param string $path Path of the reference.
     * @return \stdClass|null The course module (id, instance, completion, modname), or null for a ref when only
     *         validating.
     */
    private static function activity($item, \stdClass $course, array $knownrefs, ?array $refs, string $path): ?\stdClass {
        if (is_string($item)) {
            if (!preg_match('/' . self::REF_PATTERN . '/', $item) || !in_array($item, $knownrefs, true)) {
                throw self::error($path, "'" . substr(preg_replace('/[^a-z0-9_-]/', '?', $item), 0, 40)
                    . "' is not the ref of an activity of the plan.");
            }
            if ($refs === null) {
                return null;
            }
            $cmid = (int) ($refs[$item] ?? 0);
        } else if (is_int($item) && $item > 0) {
            $cmid = $item;
        } else {
            throw self::error($path, 'must be the ref of an activity of the plan or the cmid of an activity of the course.');
        }
        $cm = self::course_module($cmid, (int) $course->id);
        if ($cm === null) {
            throw self::error($path, 'is not an activity of this course.');
        }
        return $cm;
    }

    /**
     * A course module of a course, read from the database (not from the cache of the course, which may be stale while
     * a plan is being applied).
     *
     * @param int $cmid Course module id.
     * @param int $courseid Course id.
     * @return \stdClass|null id, instance, completion, modname.
     */
    private static function course_module(int $cmid, int $courseid): ?\stdClass {
        global $DB;
        $record = $DB->get_record_sql(
            'SELECT cm.id, cm.instance, cm.completion, m.name AS modname
               FROM {course_modules} cm
               JOIN {modules} m ON m.id = cm.module
              WHERE cm.id = :cmid AND cm.course = :courseid AND cm.deletioninprogress = 0',
            ['cmid' => $cmid, 'courseid' => $courseid]
        );
        return $record ?: null;
    }

    /**
     * Course module behind a grade item of an activity.
     *
     * @param int $itemid Grade item id.
     * @return int|null
     */
    private static function cmid_of_grade_item(int $itemid): ?int {
        global $DB;
        $item = $DB->get_record('grade_items', ['id' => $itemid, 'itemtype' => 'mod']);
        if (!$item || (int) $item->itemnumber !== 0) {
            return null;
        }
        $cmid = $DB->get_field_sql(
            'SELECT cm.id
               FROM {course_modules} cm
               JOIN {modules} m ON m.id = cm.module
              WHERE m.name = :modname AND cm.instance = :instance AND cm.course = :courseid',
            ['modname' => $item->itemmodule, 'instance' => $item->iteminstance, 'courseid' => $item->courseid]
        );
        return $cmid ? (int) $cmid : null;
    }

    /**
     * Group ids of a nested tree made only of group conditions joined with OR.
     *
     * @param \stdClass $tree Nested tree.
     * @return int[]|null Null when the tree is anything else.
     */
    private static function group_ids_of(\stdClass $tree): ?array {
        if (($tree->op ?? '') !== '|' || !isset($tree->c) || !is_array($tree->c) || !$tree->c) {
            return null;
        }
        $ids = [];
        foreach ($tree->c as $child) {
            if (!is_object($child) || ($child->type ?? '') !== 'group' || !isset($child->id) || !is_int($child->id)) {
                return null;
            }
            $ids[] = $child->id;
        }
        return $ids;
    }

    /**
     * How an activity reference is named in a summary.
     *
     * @param mixed $item Ref or cmid.
     * @return string
     */
    private static function activity_label($item): string {
        if (is_int($item)) {
            return 'activity ' . $item;
        }
        return "'" . substr(preg_replace('/[^a-z0-9_-]/', '?', (string) $item), 0, 40) . "'";
    }

    /**
     * A number for a summary, without useless decimals.
     *
     * @param mixed $value Number.
     * @return string
     */
    private static function number($value): string {
        return rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.');
    }

    /**
     * A validation error naming a path.
     *
     * @param string $path Path.
     * @param string $message Message.
     * @return tool_exception
     */
    private static function error(string $path, string $message): tool_exception {
        return new tool_exception('validation_error', ($path === '' ? '' : $path . ': ') . $message);
    }
}
