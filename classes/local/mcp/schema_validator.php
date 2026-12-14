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

namespace local_pluginiaconnect\local\mcp;

/**
 * Strict validator for tool arguments.
 *
 * It implements only the JSON Schema keywords the catalogue uses: type (object, string, integer, number, boolean,
 * array, null, or a list of them such as ["string", "null"]), properties, required, additionalProperties false,
 * maxProperties, minimum, maximum, minLength, maxLength, pattern, format (date-time and uri), enum, items, minItems,
 * maxItems and uniqueItems. Unknown properties are rejected, at any depth, whatever additionalProperties says, and no
 * value is coerced: "5" is not an integer.
 *
 * Amendment 4: nested objects and lists of objects (the course plans and the activity settings of the course-building
 * connection), as arguments or below them. Below the top level a message names the value by its JSON path, for
 * example 'sections[2].activities[0].settings.grade'. The messages of top-level arguments and of the items of a
 * top-level list of scalars are those of earlier versions, and format is only checked below the top level: every tool
 * already checks its own top-level dates with its own message.
 *
 * The only exception to the closed objects is an open object: a schema of type object with additionalProperties true
 * and no 'properties' at all (the 'settings' and 'addons' of an activity, whose members depend on the type and on the
 * add-ons installed). Here it only has to be a JSON object within maxProperties; its members are checked afterwards,
 * against the schema of the type or of the add-on, by the service that uses it (activity_service). No tool outside the
 * course-building connection declares one, and an object with 'properties' stays closed whatever additionalProperties
 * says.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class schema_validator {
    /** @var string Strict ISO 8601 date-time with a time zone, as write_tool::timestamp() accepts it. */
    private const DATE_TIME = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2})?(\.\d{1,6})?(Z|[+-]\d{2}:\d{2})$/';

    /**
     * Validates the arguments of a tool call against the input schema of the tool.
     *
     * @param mixed $args Decoded "arguments" member (objects as associative arrays).
     * @param array $properties Property name => schema.
     * @param string[] $required Required property names.
     * @return string|null Null when valid, otherwise a message naming the first problem.
     */
    public static function validate($args, array $properties, array $required): ?string {
        if (!is_array($args) || ($args !== [] && array_is_list($args))) {
            return 'Arguments must be a JSON object.';
        }
        foreach ($args as $name => $value) {
            if (!is_string($name) || !array_key_exists($name, $properties)) {
                return "Unknown argument '" . self::label((string) $name) . "'.";
            }
        }
        foreach ($required as $name) {
            if (!array_key_exists($name, $args)) {
                return "'{$name}' is required.";
            }
        }
        foreach ($args as $name => $value) {
            $schema = is_array($properties[$name]) ? $properties[$name] : [];
            $problem = self::check($value, $schema, $name, "'{$name}'", 0);
            if ($problem !== null) {
                return $problem;
            }
        }
        return null;
    }

    /**
     * Checks a value against a schema and collects every problem instead of stopping at the first one (amendment 4: a
     * whole course plan, checked by validate_course_plan). Closed objects and lists are walked member by member and item
     * by item; any other value is checked as validate() checks it, below the top level.
     *
     * @param mixed $value Value.
     * @param array $schema Its schema.
     * @param string $path JSON path of the value; '' for the top level.
     * @param int $max Most problems collected.
     * @return array[] List of ['path' => JSON path of the value, '' for the top level, 'message' => what is wrong].
     */
    public static function collect($value, array $schema, string $path = '', int $max = 50): array {
        $problems = [];
        self::gather($value, $schema, $path, $problems, $max);
        return $problems;
    }

    /**
     * Collects the problems of one value (collect()).
     *
     * @param mixed $value Value.
     * @param array $schema Its schema.
     * @param string $path JSON path of the value.
     * @param array $problems Problems, updated.
     * @param int $max Most problems collected.
     * @return void
     */
    private static function gather($value, array $schema, string $path, array &$problems, int $max): void {
        if (count($problems) >= $max) {
            return;
        }
        $type = $schema['type'] ?? '';
        $isobject = is_array($value) && ($value === [] || !array_is_list($value));
        if ($type === 'object' && $isobject && !self::is_open($schema)) {
            $properties = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
            foreach ($value as $name => $item) {
                if (!is_string($name) || !array_key_exists($name, $properties)) {
                    self::problem($problems, $max, $path, "has an unknown member '" . self::label((string) $name) . "'.");
                }
            }
            foreach ((array) ($schema['required'] ?? []) as $name) {
                if (!array_key_exists($name, $value)) {
                    self::problem($problems, $max, self::member($path, (string) $name), 'is required.');
                }
            }
            if (isset($schema['maxProperties']) && count($value) > $schema['maxProperties']) {
                self::problem($problems, $max, $path, "must have at most {$schema['maxProperties']} members.");
            }
            foreach ($value as $name => $item) {
                if (is_string($name) && array_key_exists($name, $properties)) {
                    $child = is_array($properties[$name]) ? $properties[$name] : [];
                    self::gather($item, $child, self::member($path, $name), $problems, $max);
                }
            }
            return;
        }
        if ($type === 'array' && is_array($value) && array_is_list($value)) {
            if (isset($schema['minItems']) && count($value) < $schema['minItems']) {
                self::problem($problems, $max, $path, "must have at least {$schema['minItems']} items.");
            }
            if (isset($schema['maxItems']) && count($value) > $schema['maxItems']) {
                // Too many items: they are not checked one by one.
                self::problem($problems, $max, $path, "must have at most {$schema['maxItems']} items.");
                return;
            }
            $items = is_array($schema['items'] ?? null) ? $schema['items'] : [];
            foreach ($value as $index => $item) {
                self::gather($item, $items, "{$path}[{$index}]", $problems, $max);
            }
            if (!empty($schema['uniqueItems']) && count(array_unique($value, SORT_REGULAR)) !== count($value)) {
                self::problem($problems, $max, $path, 'must not contain repeated items.');
            }
            return;
        }
        $marker = "\x01";
        $message = self::check($value, $schema, $path, $marker, 1);
        if ($message === null) {
            return;
        }
        if (str_starts_with($message, $marker . ' ')) {
            self::problem($problems, $max, $path, substr($message, strlen($marker) + 1));
        } else if (preg_match("/^'([^']*)' (.+)$/s", $message, $matches)) {
            self::problem($problems, $max, $matches[1], $matches[2]);
        } else {
            self::problem($problems, $max, $path, str_replace($marker, 'the value', $message));
        }
    }

    /**
     * Adds a problem found by collect(), up to the maximum.
     *
     * @param array $problems Problems, updated.
     * @param int $max Most problems.
     * @param string $path JSON path.
     * @param string $message Message.
     * @return void
     */
    private static function problem(array &$problems, int $max, string $path, string $message): void {
        if (count($problems) < $max) {
            $problems[] = ['path' => $path, 'message' => $message];
        }
    }

    /**
     * JSON path of a member.
     *
     * @param string $path Path of the parent; '' at the top level.
     * @param string $name Member.
     * @return string
     */
    private static function member(string $path, string $name): string {
        return $path === '' ? $name : "{$path}.{$name}";
    }

    /**
     * Checks one value against one schema.
     *
     * @param mixed $value Value.
     * @param array $schema Schema of the value.
     * @param string $path JSON path of the value, e.g. sections[2].name.
     * @param string $label How the value is named in messages.
     * @param int $depth 0 for a top-level argument.
     * @return string|null
     */
    private static function check($value, array $schema, string $path, string $label, int $depth): ?string {
        $type = $schema['type'] ?? '';
        if (is_array($type)) {
            // A list of types: the value passes when it passes as any of them; the message names the first one.
            $first = null;
            foreach ($type as $one) {
                $problem = is_string($one)
                    ? self::check($value, ['type' => $one] + $schema, $path, $label, $depth)
                    : "{$label} cannot be validated.";
                if ($problem === null) {
                    return null;
                }
                $first = $first ?? $problem;
            }
            return $first ?? "{$label} cannot be validated.";
        }
        switch ($type) {
            case 'null':
                return $value === null ? null : "{$label} must be null.";
            case 'integer':
                if (!is_int($value)) {
                    return "{$label} must be an integer.";
                }
                return self::number_enum($value, $schema, $label) ?? self::range($value, $schema, $label);
            case 'number':
                if (!is_int($value) && !is_float($value)) {
                    return "{$label} must be a number.";
                }
                if (is_float($value) && !is_finite($value)) {
                    return "{$label} must be a finite number.";
                }
                return self::number_enum($value, $schema, $label) ?? self::range($value, $schema, $label);
            case 'boolean':
                return is_bool($value) ? null : "{$label} must be true or false.";
            case 'string':
                return self::check_string($value, $schema, $label, $depth);
            case 'array':
                return self::check_array($value, $schema, $path, $label, $depth);
            case 'object':
                return self::check_object($value, $schema, $path, $label, $depth);
            default:
                // A schema this validator does not understand never validates: fail closed.
                return "{$label} cannot be validated.";
        }
    }

    /**
     * Checks a string.
     *
     * @param mixed $value Value.
     * @param array $schema Schema of the value.
     * @param string $label How the value is named in messages.
     * @param int $depth 0 for a top-level argument.
     * @return string|null
     */
    private static function check_string($value, array $schema, string $label, int $depth): ?string {
        if (!is_string($value)) {
            return "{$label} must be a string.";
        }
        $length = \core_text::strlen($value);
        if (isset($schema['minLength']) && $length < $schema['minLength']) {
            return "{$label} must have at least {$schema['minLength']} characters.";
        }
        if (isset($schema['maxLength']) && $length > $schema['maxLength']) {
            return "{$label} must have at most {$schema['maxLength']} characters.";
        }
        if (isset($schema['enum']) && !in_array($value, $schema['enum'], true)) {
            return "{$label} must be one of: " . implode(', ', array_map('strval', $schema['enum'])) . '.';
        }
        if (isset($schema['pattern'])) {
            $matched = is_string($schema['pattern'])
                ? preg_match('/' . str_replace('/', '\/', $schema['pattern']) . '/u', $value) : false;
            if ($matched === false) {
                return "{$label} cannot be validated.";
            }
            if ($matched === 0) {
                return "{$label} does not have the expected form.";
            }
        }
        if ($depth > 0 && isset($schema['format'])) {
            if ($schema['format'] === 'date-time' && !self::is_date_time($value)) {
                return "{$label} must be an ISO 8601 date-time with a time zone, for example 2027-03-01T23:59:00+01:00.";
            }
            if ($schema['format'] === 'uri' && !self::is_web_address($value)) {
                return "{$label} must be an absolute http or https address.";
            }
        }
        return null;
    }

    /**
     * Checks a list.
     *
     * @param mixed $value Value.
     * @param array $schema Schema of the value.
     * @param string $path JSON path of the value.
     * @param string $label How the value is named in messages.
     * @param int $depth 0 for a top-level argument.
     * @return string|null
     */
    private static function check_array($value, array $schema, string $path, string $label, int $depth): ?string {
        if (!is_array($value) || !array_is_list($value)) {
            return "{$label} must be a list.";
        }
        if (isset($schema['minItems']) && count($value) < $schema['minItems']) {
            return "{$label} must have at least {$schema['minItems']} items.";
        }
        if (isset($schema['maxItems']) && count($value) > $schema['maxItems']) {
            return "{$label} must have at most {$schema['maxItems']} items.";
        }
        $items = is_array($schema['items'] ?? null) ? $schema['items'] : [];
        // The items of a top-level list of scalars keep the message of earlier versions.
        $scalars = !in_array('object', (array) ($items['type'] ?? []), true) && ($items['type'] ?? '') !== 'array';
        foreach ($value as $index => $item) {
            $itempath = "{$path}[{$index}]";
            $itemlabel = $depth === 0 && $scalars ? "Each item of {$label}" : "'{$itempath}'";
            $problem = self::check($item, $items, $itempath, $itemlabel, $depth + 1);
            if ($problem !== null) {
                return $problem;
            }
        }
        if (!empty($schema['uniqueItems']) && count(array_unique($value, SORT_REGULAR)) !== count($value)) {
            return "{$label} must not contain repeated items.";
        }
        return null;
    }

    /**
     * Checks a nested object. Like the arguments themselves it is closed: a member not in 'properties' is refused. An
     * empty JSON object arrives as an empty PHP array and is accepted. An open object (see the class comment) is only
     * checked to be an object within maxProperties.
     *
     * @param mixed $value Value.
     * @param array $schema Schema of the value.
     * @param string $path JSON path of the value.
     * @param string $label How the value is named in messages.
     * @param int $depth 0 for a top-level argument.
     * @return string|null
     */
    private static function check_object($value, array $schema, string $path, string $label, int $depth): ?string {
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            return "{$label} must be an object.";
        }
        if (self::is_open($schema)) {
            if (isset($schema['maxProperties']) && count($value) > $schema['maxProperties']) {
                return "{$label} must have at most {$schema['maxProperties']} members.";
            }
            return null;
        }
        $properties = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
        foreach ($value as $name => $item) {
            if (!is_string($name) || !array_key_exists($name, $properties)) {
                return "{$label} has an unknown member '" . self::label((string) $name) . "'.";
            }
        }
        foreach ((array) ($schema['required'] ?? []) as $name) {
            if (!array_key_exists($name, $value)) {
                return "'{$path}.{$name}' is required.";
            }
        }
        if (isset($schema['maxProperties']) && count($value) > $schema['maxProperties']) {
            return "{$label} must have at most {$schema['maxProperties']} members.";
        }
        foreach ($value as $name => $item) {
            $child = is_array($properties[$name]) ? $properties[$name] : [];
            $problem = self::check($item, $child, "{$path}.{$name}", "'{$path}.{$name}'", $depth + 1);
            if ($problem !== null) {
                return $problem;
            }
        }
        return null;
    }

    /**
     * Whether a schema of type object is an open object: additionalProperties exactly true and no 'properties' key.
     *
     * @param array $schema Schema of type object.
     * @return bool
     */
    private static function is_open(array $schema): bool {
        return ($schema['additionalProperties'] ?? null) === true && !array_key_exists('properties', $schema);
    }

    /**
     * Checks the enum of an integer or a number.
     *
     * @param int|float $value Value.
     * @param array $schema Schema.
     * @param string $label Name in messages.
     * @return string|null
     */
    private static function number_enum($value, array $schema, string $label): ?string {
        if (!isset($schema['enum']) || !is_array($schema['enum'])) {
            return null;
        }
        foreach ($schema['enum'] as $allowed) {
            if ((is_int($allowed) || is_float($allowed)) && $allowed == $value) {
                return null;
            }
        }
        return "{$label} must be one of: " . implode(', ', array_map('strval', $schema['enum'])) . '.';
    }

    /**
     * Checks minimum and maximum.
     *
     * @param int|float $value Value.
     * @param array $schema Schema.
     * @param string $label Name in messages.
     * @return string|null
     */
    private static function range($value, array $schema, string $label): ?string {
        if (isset($schema['minimum']) && $value < $schema['minimum']) {
            return "{$label} must be at least {$schema['minimum']}.";
        }
        if (isset($schema['maximum']) && $value > $schema['maximum']) {
            return "{$label} must be at most {$schema['maximum']}.";
        }
        return null;
    }

    /**
     * Whether a string is a strict ISO 8601 date-time with a time zone that names a real moment.
     *
     * @param string $value Value.
     * @return bool
     */
    private static function is_date_time(string $value): bool {
        if (!preg_match(self::DATE_TIME, $value)) {
            return false;
        }
        $date = date_create_immutable($value);
        $errors = \DateTimeImmutable::getLastErrors();
        return $date !== false && !($errors && ($errors['warning_count'] || $errors['error_count']));
    }

    /**
     * Whether a string is an absolute http or https address with a host.
     *
     * @param string $value Value.
     * @return bool
     */
    private static function is_web_address(string $value): bool {
        $parts = parse_url($value);
        return $parts !== false && in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            && !empty($parts['host']) && !preg_match('/[\s\x00-\x1f\x7f]/', $value);
    }

    /**
     * Makes a client-supplied name safe to echo in a message.
     *
     * @param string $name Name sent by the client.
     * @return string
     */
    private static function label(string $name): string {
        return substr(preg_replace('/[^A-Za-z0-9_.-]/', '?', $name), 0, 40);
    }
}
