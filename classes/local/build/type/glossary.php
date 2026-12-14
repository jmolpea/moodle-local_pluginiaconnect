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

namespace local_pluginiaconnect\local\build\type;

use local_pluginiaconnect\local\build\html;
use local_pluginiaconnect\local\tool\tool_exception;

/**
 * Glossary (mod_glossary) as a type of the course-building connection (amendment 4, section 3.2).
 *
 * The settings end up in glossary_add_instance() / glossary_update_instance(). The entries are written in after_save()
 * with glossary_edit_entry(), the function of the entry form and of the web service, so they belong to the user the
 * assistant acts for ($USER at execution time), are approved when that user may approve or the glossary approves by
 * default, and fire the same events. Entries are only added: an update never changes or deletes existing entries.
 * Verified against Moodle 4.5 and 5.3 (same functions in both).
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class glossary extends \local_pluginiaconnect\extension\activity_type {
    /** @var int Most entries in one call (section 3.2). */
    public const MAX_ENTRIES = 200;

    /** @var int Most aliases of one entry. */
    private const MAX_ALIASES = 20;

    /** @var string[] Display formats of a standard Moodle. */
    private const FORMATS = ['dictionary', 'continuous', 'encyclopedia', 'entrylist', 'faq', 'fullwithauthor',
        'fullwithoutauthor'];

    /** @var string[] Fields of the instance row an update never copies back. */
    private const NOT_COPIED = ['id', 'course', 'timecreated', 'timemodified', 'globalglossary'];

    /**
     * Module name.
     *
     * @return string
     */
    public static function modname(): string {
        return 'glossary';
    }

    /**
     * Short English title.
     *
     * @return string
     */
    public static function title(): string {
        return 'Glossary';
    }

    /**
     * English guidance for an instructional designer.
     *
     * @return string
     */
    public static function purpose(): string {
        return 'A list of terms with their definitions (and aliases) that learners browse alphabetically and that can '
            . 'be linked automatically wherever the terms appear in the course. Choose it for the key vocabulary of a '
            . 'course or module; learners may also add entries, for example as a collaborative activity.';
    }

    /**
     * JSON schema of the fields under 'settings'.
     *
     * @return array
     */
    public static function settings_schema(): array {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'display_format' => [
                    'type' => 'string', 'enum' => self::FORMATS,
                    'description' => "How entries are shown: 'dictionary' (simple), 'continuous', 'encyclopedia', "
                        . "'entrylist', 'faq', 'fullwithauthor' or 'fullwithoutauthor'. Default 'dictionary'.",
                ],
                'allow_comments' => [
                    'type' => 'boolean',
                    'description' => 'Users may comment on entries (when comments are enabled on the site).',
                ],
                'completion_entries' => [
                    'type' => 'integer', 'minimum' => 0, 'maximum' => 1000,
                    'description' => "Completion condition: the learner adds at least this many entries; 0 = none. Needs "
                        . "completion mode 'auto'.",
                ],
                'entries' => [
                    'type' => 'array', 'maxItems' => self::MAX_ENTRIES,
                    'description' => 'Entries to add, approved and written by the user the assistant acts for. On an update '
                        . 'they are added to the existing ones; nothing is changed or deleted.',
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['concept', 'definition'],
                        'properties' => [
                            'concept' => [
                                'type' => 'string', 'minLength' => 1, 'maxLength' => 255,
                                'description' => 'The term, plain text.',
                            ],
                            'definition' => [
                                'type' => 'string', 'minLength' => 1,
                                'maxLength' => \local_pluginiaconnect\local\build\limits::MAX_HTML_CHARS,
                                'description' => 'The definition as HTML (cleaned by the site). Images only from https '
                                    . 'addresses.',
                            ],
                            'aliases' => [
                                'type' => 'array', 'maxItems' => self::MAX_ALIASES, 'uniqueItems' => true,
                                'items' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255],
                                'description' => 'Other words that link to this entry (plain text).',
                            ],
                        ],
                    ],
                ],
            ],
        ];
    }

    /**
     * Checks what the schema cannot express on the values sent.
     *
     * @param array $settings Settings sent.
     * @param \stdClass $course Course.
     * @throws tool_exception validation_error.
     */
    public function validate(array $settings, \stdClass $course): void {
        if (isset($settings['display_format']) && !in_array($settings['display_format'], self::installed_formats(), true)) {
            throw self::invalid('display_format', 'is not available on this site.');
        }
        $seen = [];
        foreach (array_values((array) ($settings['entries'] ?? [])) as $index => $entry) {
            $path = "entries[{$index}]";
            $concept = self::plain((string) $entry['concept'], 255);
            if ($concept === '') {
                throw self::invalid("{$path}.concept", 'must contain some text.');
            }
            $key = \core_text::strtolower($concept);
            if (isset($seen[$key])) {
                throw self::invalid("{$path}.concept", "repeats the concept of entries[{$seen[$key]}].");
            }
            $seen[$key] = $index;
            $definition = html::clean((string) $entry['definition'], "{$path}.definition");
            if (trim(content_to_text($definition, FORMAT_HTML)) === '' && !preg_match('/<img\b/i', $definition)) {
                throw self::invalid("{$path}.definition", 'must contain some text.');
            }
            foreach (array_values((array) ($entry['aliases'] ?? [])) as $a => $alias) {
                if (self::plain((string) $alias, 255) === '') {
                    throw self::invalid("{$path}.aliases[{$a}]", 'must contain some text.');
                }
            }
        }
    }

    /**
     * Writes the settings into the data passed to add_moduleinfo() / update_moduleinfo().
     *
     * @param array $settings Settings sent (all of them for a new activity, the changed ones for an update).
     * @param \stdClass $moduleinfo Module data, changed in place.
     * @param \stdClass $course Course.
     * @param \cm_info|null $cm Existing module for an update, null for a new activity.
     * @throws tool_exception validation_error or conflict.
     */
    public function to_moduleinfo(array $settings, \stdClass $moduleinfo, \stdClass $course, ?\cm_info $cm): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/glossary/lib.php');

        if ($cm) {
            $record = $DB->get_record('glossary', ['id' => $cm->instance], '*', MUST_EXIST);
            foreach ((array) $record as $field => $value) {
                if (!in_array($field, self::NOT_COPIED, true) && !property_exists($moduleinfo, $field)) {
                    $moduleinfo->$field = $value;
                }
            }
            if (!property_exists($moduleinfo, 'instance')) {
                $moduleinfo->instance = $cm->instance;
            }
            // As moodleform_mod::data_preprocessing(): without it the update would drop the rating period.
            if (!property_exists($moduleinfo, 'ratingtime')) {
                $moduleinfo->ratingtime = (!empty($record->assessed) && $record->assesstimestart && $record->assesstimefinish)
                    ? 1 : 0;
            }
            if (!empty($settings['entries'])) {
                require_capability('mod/glossary:write', $cm->context);
                if (empty($record->allowduplicatedentries)) {
                    foreach (array_values($settings['entries']) as $index => $entry) {
                        $concept = self::plain((string) $entry['concept'], 255);
                        $exists = $DB->record_exists_select(
                            'glossary_entries',
                            'glossaryid = :glossaryid AND ' . $DB->sql_like('concept', ':concept', false),
                            ['glossaryid' => $record->id, 'concept' => $DB->sql_like_escape($concept)]
                        );
                        if ($exists) {
                            throw new tool_exception('conflict', "settings.entries[{$index}].concept: the glossary already has "
                                . 'this concept and does not allow duplicated entries.');
                        }
                    }
                }
            }
        } else {
            // The defaults of the activity form.
            $defaults = [
                'mainglossary' => 0, 'globalglossary' => 0, 'defaultapproval' => (int) ($CFG->glossary_defaultapproval ?? 1),
                'editalways' => 0, 'allowduplicatedentries' => (int) ($CFG->glossary_dupentries ?? 0),
                'allowcomments' => (int) ($CFG->glossary_allowcomments ?? 0),
                'usedynalink' => (int) ($CFG->glossary_linkbydefault ?? 1), 'displayformat' => 'dictionary',
                'approvaldisplayformat' => 'default', 'entbypage' => !empty($CFG->glossary_entbypage)
                    ? (int) $CFG->glossary_entbypage : 10,
                'showalphabet' => 1, 'showall' => 1, 'showspecial' => 1, 'allowprintview' => 1, 'rsstype' => 0,
                'rssarticles' => 0, 'assessed' => 0, 'scale' => 0, 'assesstimestart' => 0, 'assesstimefinish' => 0,
                'completionentries' => 0,
            ];
            foreach ($defaults as $field => $value) {
                if (!property_exists($moduleinfo, $field)) {
                    $moduleinfo->$field = $value;
                }
            }
        }

        if (array_key_exists('display_format', $settings)) {
            $moduleinfo->displayformat = $settings['display_format'];
        }
        if (array_key_exists('allow_comments', $settings)) {
            $moduleinfo->allowcomments = $settings['allow_comments'] ? 1 : 0;
        }
        if (array_key_exists('completion_entries', $settings)) {
            $moduleinfo->completionentries = (int) $settings['completion_entries'];
        }
        if (!self::automatic_completion($moduleinfo, $cm)) {
            if (!empty($settings['completion_entries'])) {
                throw self::invalid('completion_entries', "needs the completion mode 'auto'.");
            }
            if (property_exists($moduleinfo, 'completion')) {
                $moduleinfo->completionentries = 0;
            }
        }
    }

    /**
     * Adds the entries sent.
     *
     * @param array $settings Settings sent.
     * @param \cm_info $cm The module.
     * @param bool $created Whether it was just created.
     */
    public function after_save(array $settings, \cm_info $cm, bool $created): void {
        global $CFG, $DB;
        if (empty($settings['entries'])) {
            return;
        }
        require_once($CFG->dirroot . '/mod/glossary/lib.php');
        require_once($CFG->libdir . '/completionlib.php');
        require_capability('mod/glossary:write', $cm->context);

        $glossary = $DB->get_record('glossary', ['id' => $cm->instance], '*', MUST_EXIST);
        $course = $cm->get_course();
        foreach (array_values($settings['entries']) as $index => $entry) {
            $aliases = [];
            foreach ((array) ($entry['aliases'] ?? []) as $alias) {
                $alias = self::plain((string) $alias, 255);
                if ($alias !== '') {
                    $aliases[] = $alias;
                }
            }
            $data = (object) [
                // A new entry, as mod/glossary/edit.php sends it.
                'id' => null,
                'concept' => self::plain((string) $entry['concept'], 255),
                'definition_editor' => html::editor((string) $entry['definition'], "entries[{$index}].definition"),
                'aliases' => implode("\n", $aliases),
                'categories' => [],
                // The defaults of the entry form.
                'usedynalink' => (int) ($CFG->glossary_linkentries ?? 0),
                'casesensitive' => (int) ($CFG->glossary_casesensitive ?? 0),
                'fullmatch' => (int) ($CFG->glossary_fullmatch ?? 0),
            ];
            glossary_edit_entry($data, $course, $cm, $glossary, $cm->context);
        }
    }

    /**
     * Plain-text summary of the settings sent.
     *
     * @param array $settings Settings sent.
     * @return string[]
     */
    public function describe(array $settings): array {
        $lines = [];
        if (isset($settings['display_format'])) {
            $lines[] = 'Display format: ' . $settings['display_format'];
        }
        if (isset($settings['allow_comments'])) {
            $lines[] = 'Comments on entries: ' . ($settings['allow_comments'] ? 'allowed' : 'not allowed');
        }
        if (!empty($settings['completion_entries'])) {
            $lines[] = 'Completion: the learner adds at least ' . (int) $settings['completion_entries'] . ' entries';
        }
        if (!empty($settings['entries'])) {
            $concepts = array_map(static fn($e) => self::plain((string) $e['concept'], 255), $settings['entries']);
            $shown = array_slice($concepts, 0, 30);
            $lines[] = 'Entries to add: ' . count($concepts) . ' (' . implode(', ', $shown)
                . (count($concepts) > count($shown) ? ', …' : '') . ')';
        }
        return $lines;
    }

    /**
     * Current values of the settings, with the keys of settings_schema(); the entries are the first 200 approved ones.
     *
     * @param \cm_info $cm Course module.
     * @return array
     */
    public function current(\cm_info $cm): array {
        global $DB;
        $record = $DB->get_record('glossary', ['id' => $cm->instance], '*', MUST_EXIST);
        $rows = $DB->get_records(
            'glossary_entries',
            ['glossaryid' => $record->id, 'approved' => 1],
            'concept ASC, id ASC',
            'id, concept, definition, definitionformat',
            0,
            self::MAX_ENTRIES
        );
        $aliases = [];
        if ($rows) {
            [$insql, $params] = $DB->get_in_or_equal(array_keys($rows));
            foreach ($DB->get_records_select('glossary_alias', "entryid {$insql}", $params, 'id') as $alias) {
                $aliases[$alias->entryid][] = (string) $alias->alias;
            }
        }
        $entries = [];
        foreach ($rows as $row) {
            $definition = (string) $row->definition;
            if ((int) $row->definitionformat !== FORMAT_HTML) {
                $definition = format_text(
                    $definition,
                    (int) $row->definitionformat,
                    ['context' => $cm->context, 'filter' => false, 'para' => false]
                );
            }
            $entry = ['concept' => (string) $row->concept, 'definition' => $definition];
            if (!empty($aliases[$row->id])) {
                $entry['aliases'] = $aliases[$row->id];
            }
            $entries[] = $entry;
        }
        return [
            'display_format' => (string) $record->displayformat,
            'allow_comments' => !empty($record->allowcomments),
            'completion_entries' => (int) $record->completionentries,
            'entries' => $entries,
        ];
    }

    /**
     * Whether learners have used the glossary: an entry written by a user who cannot manage entries (a learner), or any
     * rating or comment on its entries.
     *
     * @param \cm_info $cm Course module.
     * @return bool
     */
    public function has_user_data(\cm_info $cm): bool {
        global $DB;
        if ($DB->record_exists('glossary_entries', ['glossaryid' => $cm->instance, 'teacherentry' => 0])) {
            return true;
        }
        $context = $cm->context->id;
        return $DB->record_exists('rating', ['contextid' => $context, 'component' => 'mod_glossary'])
            || $DB->record_exists('comments', ['contextid' => $context, 'component' => 'mod_glossary']);
    }

    /**
     * Display formats installed and visible on the site.
     *
     * @return string[]
     */
    private static function installed_formats(): array {
        global $CFG;
        require_once($CFG->dirroot . '/mod/glossary/lib.php');
        $names = [];
        foreach (glossary_get_available_formats() as $format) {
            if (!isset($format->visible) || $format->visible) {
                $names[] = (string) $format->name;
            }
        }
        return array_values(array_intersect(self::FORMATS, $names));
    }

    /**
     * Whether the module will use automatic completion.
     *
     * @param \stdClass $moduleinfo Module data.
     * @param \cm_info|null $cm Existing module, if any.
     * @return bool
     */
    private static function automatic_completion(\stdClass $moduleinfo, ?\cm_info $cm): bool {
        global $CFG;
        require_once($CFG->libdir . '/completionlib.php');
        $mode = property_exists($moduleinfo, 'completion') ? (int) $moduleinfo->completion : ($cm ? (int) $cm->completion : 0);
        return $mode === COMPLETION_TRACKING_AUTOMATIC;
    }

    /**
     * Plain text on one line written by the caller, safe to store and to show.
     *
     * @param string $text Text.
     * @param int $max Maximum length.
     * @return string
     */
    private static function plain(string $text, int $max): string {
        $text = (string) preg_replace('/\s+/u', ' ', $text);
        return trim(clean_param(\local_pluginiaconnect\local\guardrail\text_sanitizer::clean_plain($text, $max), PARAM_TEXT));
    }

    /**
     * Validation error with the path of the setting.
     *
     * @param string $name Setting name or path below 'settings'.
     * @param string $message English message.
     * @return tool_exception
     */
    private static function invalid(string $name, string $message): tool_exception {
        return new tool_exception('validation_error', "{$name}: {$message}");
    }
}
