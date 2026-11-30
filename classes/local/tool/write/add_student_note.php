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

use local_pluginiaconnect\local\policy\profile;
use local_pluginiaconnect\local\tool\call_context;
use local_pluginiaconnect\local\tool\learner_target;
use local_pluginiaconnect\local\tool\tool_definition;
use local_pluginiaconnect\local\tool\tool_exception;
use local_pluginiaconnect\local\tool\tool_requirement;
use local_pluginiaconnect\local\tool\tool_result;
use local_pluginiaconnect\local\tool\write_tool;

/**
 * Amendment 3, C.5: writes one note about one student, for the course or personal.
 *
 * Extended connection (D31), scope notes.write. Always with approval on the site. Needs notes switched on
 * ($CFG->enablenotes) and moodle/notes:manage in the course, checked when it is requested and again when it is
 * applied. Only the states "course" and "personal", never "site". The note is written by the signed-in user, with
 * note_save() of the core; the text is plain. Additive: it never changes nor deletes a note.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class add_student_note extends write_tool {
    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'add_student_note';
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
            'Add student note',
            "Requests writing one note about one student of the course: 'course' (seen by the teachers of the course) "
                . "or 'personal' (seen only by its author). It never changes an existing note."
                . self::approval_text(),
            [
                'course_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Course.'],
                'user_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Student of the course.'],
                'text' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 2000, 'description' => 'Plain text.'],
                'visibility' => ['type' => 'string', 'enum' => ['course', 'personal'], 'description' => 'Who sees the note.'],
            ] + self::control_properties(false),
            ['course_id', 'user_id', 'text', 'visibility'],
            self::result_schema([
                'note_id' => ['type' => 'integer'],
                'user_id' => ['type' => 'integer'],
                'visibility' => ['type' => 'string'],
            ]),
            false,
            true,
            false
        );
    }

    /**
     * Requirements.
     *
     * @return tool_requirement
     */
    public static function requirement(): tool_requirement {
        return new tool_requirement(
            profile::TEACHER,
            'notes.write',
            ['moodle/notes:manage'],
            true,
            tool_requirement::APPROVAL_APPROVAL
        );
    }

    /**
     * The course.
     *
     * @param array $args Validated arguments.
     * @return \context
     */
    public function resolve_context(array $args): \context {
        return \context_course::instance((int) self::course((int) $args['course_id'])->id);
    }

    /**
     * Checks the request and returns what will be stored.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call context.
     * @return array [course, user, text]
     */
    private static function plan(array $args, call_context $call): array {
        global $CFG;
        if (empty($CFG->enablenotes)) {
            throw new tool_exception('conflict', 'Notes are switched off on this site.');
        }
        $course = self::course((int) $args['course_id']);
        $user = learner_target::learner($course, (int) $args['user_id'], $call->user);
        $text = trim(clean_param(self::caller_text((string) $args['text'], 2000), PARAM_TEXT));
        if ($text === '') {
            throw new tool_exception('validation_error', "'text' cannot be empty.");
        }
        return [$course, $user, $text];
    }

    /**
     * Description of the change.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call context.
     * @return string|null
     */
    public function preview(array $args, call_context $call): ?string {
        [$course, $user, $text] = self::plan($args, $call);
        return 'Write a ' . $args['visibility'] . " note about '" . self::label(learner_target::name($user, $course))
            . "' in the course '"
            . self::label(format_string($course->fullname, true, ['context' => \context_course::instance($course->id)]))
            . "': '" . self::label($text) . "'. "
            . ($args['visibility'] === 'course' ? 'The teachers of the course will see it.' : 'Only you will see it.');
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
        require_once($CFG->dirroot . '/notes/lib.php');
        [$course, $user, $text] = self::plan($args, $call);
        require_capability('moodle/notes:manage', \context_course::instance($course->id));
        $note = (object) [
            'courseid' => $course->id,
            'userid' => $user->id,
            'content' => $text,
            'format' => FORMAT_PLAIN,
            'publishstate' => $args['visibility'] === 'course' ? NOTES_STATE_PUBLIC : NOTES_STATE_DRAFT,
        ];
        if (!note_save($note)) {
            throw new tool_exception('conflict', 'The site did not save the note.');
        }
        return new tool_result([
            'note_id' => (int) $note->id,
            'user_id' => (int) $user->id,
            'visibility' => (string) $args['visibility'],
        ], 1, null, 'post', (int) $note->id);
    }

    /**
     * Output fields.
     *
     * @param string $profile Profile.
     * @return array
     */
    public static function output_fields(string $profile): array {
        return ['note_id', 'user_id', 'visibility'];
    }
}
