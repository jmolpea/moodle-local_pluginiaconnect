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

namespace local_pluginiaconnect\local\tool\build;

use local_pluginiaconnect\local\build\activity_service;
use local_pluginiaconnect\local\build\enrolment_service;
use local_pluginiaconnect\local\build\question_service;
use local_pluginiaconnect\local\build\type_registry;
use local_pluginiaconnect\local\policy\profile;
use local_pluginiaconnect\local\tool\base_tool;
use local_pluginiaconnect\local\tool\call_context;
use local_pluginiaconnect\local\tool\tool_definition;
use local_pluginiaconnect\local\tool\tool_exception;
use local_pluginiaconnect\local\tool\tool_requirement;
use local_pluginiaconnect\local\tool\tool_result;

/**
 * Amendment 4, B1: the types of activity the course-building connection can create on this site (core types and those
 * of the Pluginia plugins installed, in the whitelist), with what each one is for and its fields, the common fields of
 * every activity, the add-ons (Forumia, AI Tutor) and the enrolment methods available. It is what lets the assistant
 * know the activities of the Pluginia plugins.
 *
 * Course-building connection (E4-5), scope build.read, teacher profile. It reads no course and no user.
 *
 * The output filter of the connector only lets through declared members, and the members of a JSON schema
 * ('properties') are names chosen by each type. So the schemas are returned as flat lists of fields, one object per
 * field with fixed members (name, type, required, description, limits, allowed values), down to a fixed depth. A nested
 * field is named by its path ('a.b' for member b of object a, 'a[]' for the items of list a), so that the output schema
 * of the tool stays closed without repeating itself at every level (H-2). The default answer is compact (purpose and
 * names of the fields of every type, the common fields in full); the argument 'type' returns the full fields of one
 * type, of its add-ons and, for a quiz, of its questions, and 'enrolment_method' those of one method, so that every
 * answer stays well below the size limit.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class list_activity_types extends base_tool {
    /** @var int Depth of nested fields returned (objects inside lists inside objects...). */
    private const DEPTH = 6;

    /** @var string[] Keywords of a schema copied into a field, under their name in the answer. */
    private const KEYWORDS = ['type' => 'type', 'description' => 'description', 'enum' => 'enum', 'minimum' => 'minimum',
        'maximum' => 'maximum', 'minLength' => 'min_length', 'maxLength' => 'max_length', 'pattern' => 'pattern',
        'minItems' => 'min_items', 'maxItems' => 'max_items', 'format' => 'format'];

    /**
     * Tool name.
     *
     * @return string
     */
    public static function name(): string {
        return 'list_activity_types';
    }

    /**
     * Endpoint of the tool (amendment 4, E4-5).
     *
     * @return string
     */
    public static function endpoint(): string {
        return 'build';
    }

    /**
     * Tool definition.
     *
     * @return tool_definition
     */
    public static function definition(): tool_definition {
        $fields = [
            'type' => 'array',
            'description' => "Fields, one per entry: name, type, required, description, limits and allowed values. A nested "
                . "field is named by its path: 'a.b' is member b of object a, 'a[]' the items of list a.",
            'items' => [
                'type' => 'object',
                'additionalProperties' => false,
                'properties' => [
                    'name' => ['type' => 'string'],
                    'required' => ['type' => 'boolean'],
                    'type' => ['type' => ['string', 'array'], 'items' => ['type' => 'string']],
                    'description' => ['type' => 'string'],
                    'enum' => ['type' => 'array', 'items' => ['type' => ['string', 'number', 'integer', 'boolean']]],
                    'minimum' => ['type' => 'number'],
                    'maximum' => ['type' => 'number'],
                    'min_length' => ['type' => 'integer'],
                    'max_length' => ['type' => 'integer'],
                    'pattern' => ['type' => 'string'],
                    'min_items' => ['type' => 'integer'],
                    'max_items' => ['type' => 'integer'],
                    'format' => ['type' => 'string'],
                ],
            ],
        ];
        $names = ['type' => 'array', 'items' => ['type' => 'string']];
        return new tool_definition(
            self::name(),
            'List activity types',
            'Lists the types of activity and resource that can be created in courses of this site, core and Pluginia '
                . 'plugins, each with what it is for and the names of its fields, plus the fields common to every '
                . 'activity, the add-ons and the enrolment methods available here. With \'type\' it returns the full '
                . "fields of that type, of its add-ons and, for a quiz, of its questions; with 'enrolment_method', the "
                . 'fields of that method. Each schema is a list of fields with their type, limits and allowed values.',
            [
                'type' => [
                    'type' => 'string', 'minLength' => 1, 'maxLength' => 40,
                    'description' => 'Optional: one type, as listed, to get the full schema of its fields.',
                ],
                'enrolment_method' => [
                    'type' => 'string', 'minLength' => 1, 'maxLength' => 40,
                    'description' => 'Optional: one enrolment method, as listed, to get the full schema of its settings.',
                ],
            ],
            [],
            [
                'type' => 'object',
                'properties' => [
                    'types' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'type' => ['type' => 'string'],
                                'title' => ['type' => 'string'],
                                'purpose' => ['type' => 'string'],
                                'source' => ['type' => 'string'],
                                'takes_questions' => ['type' => 'boolean'],
                                'required_settings' => $names,
                                'setting_names' => $names,
                                'addons' => $names,
                                'settings_schema' => $fields,
                            ],
                        ],
                    ],
                    'common_schema' => $fields,
                    'question_schema' => $fields,
                    'addons' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'name' => ['type' => 'string'],
                                'target' => ['type' => 'string'],
                                'title' => ['type' => 'string'],
                                'purpose' => ['type' => 'string'],
                                'source' => ['type' => 'string'],
                                'setting_names' => $names,
                                'settings_schema' => $fields,
                            ],
                        ],
                    ],
                    'enrolment_methods' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'type' => ['type' => 'string'],
                                'title' => ['type' => 'string'],
                                'purpose' => ['type' => 'string'],
                                'setting_names' => $names,
                                'settings_schema' => $fields,
                            ],
                        ],
                    ],
                ],
            ]
        );
    }

    /**
     * Requirements: the teacher profile and the read scope of the course-building connection (E4-8, E4-9).
     *
     * @return tool_requirement
     */
    public static function requirement(): tool_requirement {
        return new tool_requirement(profile::TEACHER, 'build.read');
    }

    /**
     * The list belongs to the site.
     *
     * @param array $args Validated arguments.
     * @return \context
     */
    public function resolve_context(array $args): \context {
        return \context_system::instance();
    }

    /**
     * Runs the tool.
     *
     * @param array $args Validated arguments.
     * @param call_context $call Call data.
     * @return tool_result
     */
    public function execute(array $args, call_context $call): tool_result {
        $data = self::listing($args['type'] ?? null, $args['enrolment_method'] ?? null);
        return new tool_result($data, count($data['types']));
    }

    /**
     * The answer of the tool.
     *
     * @param string|null $type One type to describe in full.
     * @param string|null $method One enrolment method to describe in full.
     * @return array
     */
    public static function listing(?string $type = null, ?string $method = null): array {
        $types = type_registry::all();
        if ($type !== null && !isset($types[$type])) {
            throw new tool_exception('validation_error', "'type' must be one of the types of this site: "
                . implode(', ', array_keys($types)) . '.');
        }
        $methods = enrolment_service::available_methods();
        if ($method !== null && !isset($methods[$method])) {
            throw new tool_exception('validation_error', "'enrolment_method' must be one of the methods of this site: "
                . ($methods ? implode(', ', array_keys($methods)) : 'none') . '.');
        }

        $data = ['types' => [], 'common_schema' => self::common_fields(), 'addons' => [], 'enrolment_methods' => []];
        foreach ($types as $name => $class) {
            if ($type !== null && $name !== $type) {
                continue;
            }
            $schema = $class::settings_schema();
            $item = [
                'type' => $name,
                'title' => $class::title(),
                'purpose' => $class::purpose(),
                'source' => self::source($class, $name),
                'takes_questions' => $class::takes_questions(),
                'required_settings' => array_values(array_map('strval', $class::required_settings())),
                'setting_names' => array_values(array_map('strval', array_keys((array) ($schema['properties'] ?? [])))),
                'addons' => array_keys(type_registry::addons_for($name)),
            ];
            if ($type !== null) {
                $item['settings_schema'] = self::fields($schema, self::DEPTH);
                if ($class::takes_questions()) {
                    $data['question_schema'] = self::fields(['type' => 'object', 'properties' => [
                        'questions' => question_service::schema(),
                    ]], self::DEPTH);
                }
            }
            $data['types'][] = $item;
        }
        foreach (type_registry::addons() as $name => $class) {
            if ($type !== null && $class::target() !== $type) {
                continue;
            }
            $schema = $class::settings_schema();
            $item = [
                'name' => $name,
                'target' => $class::target(),
                'title' => $class::title(),
                'purpose' => $class::purpose(),
                'source' => self::source($class, null),
                'setting_names' => array_values(array_map('strval', array_keys((array) ($schema['properties'] ?? [])))),
            ];
            if ($type !== null) {
                $item['settings_schema'] = self::fields($schema, self::DEPTH);
            }
            $data['addons'][] = $item;
        }
        foreach ($methods as $name => $info) {
            $schema = (array) ($info['schema'] ?? []);
            $item = [
                'type' => (string) $name,
                'title' => (string) ($info['title'] ?? $name),
                'purpose' => (string) ($info['purpose'] ?? ''),
                'setting_names' => array_values(array_map('strval', array_keys((array) ($schema['properties'] ?? [])))),
            ];
            if ($method === $name) {
                $item['settings_schema'] = self::fields($schema, self::DEPTH);
            }
            $data['enrolment_methods'][] = $item;
        }
        return $data;
    }

    /**
     * Output fields: the closed list of the answer, with the nested fields of the schemas down to a fixed depth.
     *
     * @param string $profile Profile of the token.
     * @return array
     */
    public static function output_fields(string $profile): array {
        $fields = ['*' => array_merge(['name', 'required'], array_values(self::KEYWORDS))];
        return [
            'types' => ['*' => ['type', 'title', 'purpose', 'source', 'takes_questions', 'required_settings', 'setting_names',
                'addons', 'settings_schema' => $fields]],
            'common_schema' => $fields,
            'question_schema' => $fields,
            'addons' => ['*' => ['name', 'target', 'title', 'purpose', 'source', 'setting_names', 'settings_schema' => $fields]],
            'enrolment_methods' => ['*' => ['type', 'title', 'purpose', 'setting_names', 'settings_schema' => $fields]],
        ];
    }

    /**
     * The common fields of an activity, with the two recursive members shortened: the questions are described with
     * the type quiz and the activities of a subsection have these same fields.
     *
     * @return array
     */
    private static function common_fields(): array {
        $fields = [];
        foreach (self::fields(activity_service::common_schema(), self::DEPTH) as $field) {
            if (str_starts_with($field['name'], 'questions[') || str_starts_with($field['name'], 'activities[')) {
                continue;
            }
            if ($field['name'] === 'questions') {
                $field['description'] = "Quiz only: questions created in the bank of the quiz and added to it. "
                    . "Call with type 'quiz' for the fields of a question.";
            } else if ($field['name'] === 'activities') {
                $field['description'] = 'Subsection only (Moodle 5.0 or later): the activities inside it, in '
                    . 'order, each one an object with these same fields (never another subsection).';
            }
            $fields[] = $field;
        }
        return $fields;
    }

    /**
     * Fields of an object schema, flat: each member, then within the depth its nested fields named by their path.
     *
     * @param array $schema Object schema.
     * @param int $depth Levels of nesting still allowed.
     * @param string $prefix Path of the object, with its trailing dot ('' at the top).
     * @return array List of fields.
     */
    private static function fields(array $schema, int $depth, string $prefix = ''): array {
        $required = array_map('strval', (array) ($schema['required'] ?? []));
        $rows = [];
        foreach ((array) ($schema['properties'] ?? []) as $name => $child) {
            $child = is_array($child) ? $child : (array) $child;
            $path = $prefix . $name;
            $rows[] = ['name' => $path, 'required' => in_array((string) $name, $required, true)] + self::keywords($child);
            array_push($rows, ...self::nested($child, $depth, $path));
        }
        return $rows;
    }

    /**
     * Fields nested in one field, within the depth: the item of a list ('path[]') and the members of an object.
     *
     * @param array $schema Schema of the field.
     * @param int $depth Levels of nesting still allowed.
     * @param string $path Path of the field.
     * @return array List of fields.
     */
    private static function nested(array $schema, int $depth, string $path): array {
        if ($depth <= 0) {
            return [];
        }
        $rows = [];
        if (isset($schema['items']) && is_array($schema['items'])) {
            $rows[] = ['name' => $path . '[]', 'required' => false] + self::keywords($schema['items']);
            array_push($rows, ...self::nested($schema['items'], $depth - 1, $path . '[]'));
        }
        if (in_array('object', (array) ($schema['type'] ?? []), true) && !empty((array) ($schema['properties'] ?? []))) {
            array_push($rows, ...self::fields($schema, $depth - 1, $path . '.'));
        }
        return $rows;
    }

    /**
     * The keywords of one field, scalar values only.
     *
     * @param array $schema Schema of the field.
     * @return array
     */
    private static function keywords(array $schema): array {
        $row = [];
        foreach (self::KEYWORDS as $keyword => $name) {
            if (!array_key_exists($keyword, $schema)) {
                continue;
            }
            $value = $schema[$keyword];
            if (is_array($value)) {
                $value = array_values(array_filter($value, 'is_scalar'));
            } else if (!is_scalar($value)) {
                continue;
            }
            $row[$name] = $value;
        }
        return $row;
    }

    /**
     * Where a type or an add-on comes from: 'core' for the core types of the connector, otherwise the component.
     *
     * @param string $class Class of the type or add-on.
     * @param string|null $type Type name, for a type.
     * @return string
     */
    private static function source(string $class, ?string $type): string {
        $class = ltrim($class, '\\');
        if (
            $type !== null && in_array($type, type_registry::CORE_TYPES, true)
                && str_starts_with($class, 'local_pluginiaconnect\\local\\build\\type\\')
        ) {
            return 'core';
        }
        return explode('\\', $class)[0];
    }
}
