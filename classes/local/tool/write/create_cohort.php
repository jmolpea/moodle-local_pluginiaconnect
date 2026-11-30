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
use local_pluginiaconnect\local\tool\tool_definition;
use local_pluginiaconnect\local\tool\tool_exception;
use local_pluginiaconnect\local\tool\tool_requirement;
use local_pluginiaconnect\local\tool\tool_result;
use local_pluginiaconnect\local\tool\write_tool;

/**
 * Amendment 3, C.5: creates one empty cohort, in the site or in a category.
 *
 * Extended connection (D31). Always with approval on the site (encargo 1126-04: every new write). Needs
 * moodle/cohort:manage in the context where the cohort is created, checked when it is requested and again when it is
 * applied. The cohort is created empty, visible, without theme and without component (so no plugin manages it), with
 * cohort_add_cohort() of the core. Name and description in plain text. Never edits nor deletes an existing cohort.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class create_cohort extends write_tool {
    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'create_cohort';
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
            'Create cohort',
            'Requests the creation of one empty cohort, for the whole site or inside a course category, with a name '
                . 'and an optional description. It never changes an existing cohort.'
                . self::approval_text(),
            [
                'name' => [
                    'type' => 'string', 'minLength' => 1, 'maxLength' => 254,
                    'description' => 'Name of the new cohort.',
                ],
                'category_id' => [
                    'type' => 'integer', 'minimum' => 1,
                    'description' => "Optional: create it inside this category, as returned by 'list_categories'. "
                        . 'Without it, the cohort belongs to the whole site.',
                ],
                'description' => [
                    'type' => 'string', 'maxLength' => 2000,
                    'description' => 'Optional description, in plain text.',
                ],
            ] + self::control_properties(false),
            ['name'],
            self::result_schema([
                'cohort_id' => ['type' => 'integer'],
                'name' => ['type' => 'string'],
                'url' => ['type' => 'string', 'format' => 'uri'],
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
            profile::MANAGER,
            'manage.write',
            ['moodle/cohort:manage'],
            true,
            tool_requirement::APPROVAL_APPROVAL
        );
    }

    /**
     * The site or the category where the cohort is created.
     *
     * @param array $args Validated arguments.
     * @return \context
     */
    public function resolve_context(array $args): \context {
        if (!isset($args['category_id'])) {
            return \context_system::instance();
        }
        $context = \context_coursecat::instance((int) $args['category_id'], IGNORE_MISSING);
        if (!$context) {
            throw new tool_exception('not_found', self::ITEM_NOT_FOUND);
        }
        return $context;
    }

    /**
     * Name and description as they will be stored.
     *
     * @param array $args Validated arguments.
     * @return array [name, description]
     */
    private static function texts(array $args): array {
        // Plain text, as the cohort form of the core takes it (PARAM_TEXT strips tags).
        $name = trim(clean_param(self::caller_text((string) $args['name'], 254), PARAM_TEXT));
        if ($name === '') {
            throw new tool_exception('validation_error', "'name' cannot be empty.");
        }
        return [$name, trim(clean_param(self::caller_text((string) ($args['description'] ?? ''), 2000), PARAM_TEXT))];
    }

    /**
     * Description of the change.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call context.
     * @return string|null
     */
    public function preview(array $args, call_context $call): ?string {
        [$name, $description] = self::texts($args);
        $where = 'the whole site';
        if (isset($args['category_id'])) {
            $category = \core_course_category::get((int) $args['category_id'], IGNORE_MISSING, true);
            $where = $category ? "the category '" . self::label($category->get_formatted_name()) . "'" : 'a category';
        }
        // The description that will be stored is part of the summary, whole (up to 2000 characters, where label() would
        // cut it at 500), so the approval is tied to all of it (review 3). It is already plain text.
        return "Create the empty cohort '" . self::label($name) . "' for {$where}. "
            . ($description === '' ? 'No description.' : "Description: '{$description}'.");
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
        [$name, $description] = self::texts($args);
        $context = $this->resolve_context($args);
        require_capability('moodle/cohort:manage', $context);
        $id = cohort_add_cohort((object) [
            'contextid' => $context->id,
            'name' => $name,
            'idnumber' => '',
            'description' => s($description),
            'descriptionformat' => FORMAT_HTML,
            'visible' => 1,
            'component' => '',
        ]);
        return new tool_result([
            'cohort_id' => (int) $id,
            'name' => $name,
            'url' => (new \moodle_url('/cohort/index.php', ['contextid' => $context->id]))->out(false),
        ], 1, null, 'cohort', (int) $id);
    }

    /**
     * Output fields.
     *
     * @param string $profile Profile.
     * @return array
     */
    public static function output_fields(string $profile): array {
        return ['cohort_id', 'name', 'url'];
    }
}
