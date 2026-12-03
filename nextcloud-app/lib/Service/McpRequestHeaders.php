<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\Service;

/**
 * The HTTP headers MCP 2026-07-28 mirrors from the request body on
 * Streamable HTTP: `Mcp-Name` and the `Mcp-Param-*` headers of tool
 * parameters annotated with `x-mcp-header`.
 *
 * Streamable HTTP › Standard Request Headers, Value Encoding and Custom
 * Headers from Tool Parameters; Tools › x-mcp-header.
 */
final class McpRequestHeaders {
    /** Prefix of a header carrying an annotated tool parameter. */
    public const PARAM_PREFIX = 'Mcp-Param-';

    /** The largest integer the annotation may carry: ±(2^53 − 1). */
    private const MAX_SAFE_INTEGER = 9007199254740991;

    /** Primitive types a parameter mirrored into a header may have. */
    private const HEADER_TYPES = ['string', 'integer', 'boolean'];

    /**
     * A header value per "Value Encoding": as is when it is plain ASCII
     * (visible characters, space and tab) without leading or trailing
     * whitespace, otherwise `=?base64?…?=` over its UTF-8 bytes. A plain
     * value that looks like that sentinel is encoded too, so it cannot be
     * mistaken for one.
     */
    public static function encodeValue(string $value): string {
        $plain = preg_match('/^[\x20-\x7E\t]*$/', $value) === 1
            && !preg_match('/^[ \t]|[ \t]$/', $value)
            && !(str_starts_with($value, '=?base64?') && str_ends_with($value, '?='));
        return $plain ? $value : '=?base64?' . base64_encode($value) . '?=';
    }

    /**
     * The `Mcp-Name` value for a request, from `params.name` (`tools/call`,
     * `prompts/get`) or `params.uri` (`resources/read`), or null for a
     * method that carries none.
     *
     * @param array<array-key, mixed> $params
     */
    public static function name(string $method, array $params): ?string {
        $field = match ($method) {
            'tools/call', 'prompts/get' => 'name',
            'resources/read' => 'uri',
            default => null,
        };
        $value = $field !== null ? ($params[$field] ?? null) : null;
        return is_string($value) ? self::encodeValue($value) : null;
    }

    /**
     * Why a tool's `x-mcp-header` annotations are invalid, or null when they
     * are valid (or absent). Tools › x-mcp-header: a client MUST reject a
     * tool definition that breaks one of these constraints:
     *  - the value is a non-empty HTTP token (RFC 9110 §5.1, `1*tchar`),
     *    which rules out control characters, CR and LF;
     *  - it is case-insensitively unique within the `inputSchema`;
     *  - the property is an integer, string or boolean (not `number`);
     *  - the property is statically reachable: the path to it is a chain
     *    of `properties` keys, not through `items`, composition,
     *    conditionals or `$ref`.
     */
    public static function invalidReason(mixed $inputSchema): ?string {
        $seen = [];
        foreach (self::annotations($inputSchema, []) as [$path, $value, $property]) {
            $where = $path === [] ? 'the schema root' : implode('.', array_map('strval', $path));
            if (!self::isPropertyPath($path)) {
                return "x-mcp-header at $where is not reachable through properties alone";
            }
            if (!is_string($value) || !self::isToken($value)) {
                return "x-mcp-header at $where is not a valid header name";
            }
            $key = strtolower($value);
            if (isset($seen[$key])) {
                return "x-mcp-header \"$value\" is used more than once";
            }
            $seen[$key] = true;
            if (self::headerType($property) === null) {
                return "x-mcp-header \"$value\" annotates a property that is not an integer, string or boolean";
            }
        }
        return null;
    }

    /**
     * The `Mcp-Param-*` headers for a `tools/call` with $arguments, from the
     * annotations in a valid $inputSchema. A parameter with no value, a null
     * value or a value of another type than the annotated one gets no
     * header.
     *
     * @param array<array-key, mixed>|\stdClass $arguments
     * @return array<string, string>
     */
    public static function params(mixed $inputSchema, array|\stdClass $arguments): array {
        $headers = [];
        foreach (self::annotations($inputSchema, []) as [$path, $name, $property]) {
            if (!is_string($name) || !self::isToken($name) || !self::isPropertyPath($path)) {
                continue;
            }
            $value = self::valueAt($arguments, $path);
            $string = match (self::headerType($property)) {
                'string' => is_string($value) ? $value : null,
                'boolean' => is_bool($value) ? ($value ? 'true' : 'false') : null,
                'integer' => self::integerString($value),
                default => null,
            };
            if ($string !== null) {
                $headers[self::PARAM_PREFIX . $name] = self::encodeValue($string);
            }
        }
        return $headers;
    }

    /** RFC 9110 §5.6.2 `token` (`1*tchar`), the syntax of a field name. */
    private static function isToken(string $value): bool {
        return preg_match('/^[!#$%&\'*+.^_`|~0-9A-Za-z-]+$/', $value) === 1;
    }

    /**
     * Every `x-mcp-header` in a schema, wherever it sits, with the path of
     * keys leading to the schema that carries it.
     *
     * @param list<string|int> $path
     * @return list<array{0: list<string|int>, 1: mixed, 2: array<array-key, mixed>}>
     */
    private static function annotations(mixed $schema, array $path): array {
        if ($schema instanceof \stdClass) {
            $schema = (array)$schema;
        }
        if (!is_array($schema)) {
            return [];
        }
        $found = [];
        if (array_key_exists('x-mcp-header', $schema)) {
            $found[] = [$path, $schema['x-mcp-header'], $schema];
        }
        foreach ($schema as $key => $child) {
            if ($key === 'x-mcp-header' || (!is_array($child) && !$child instanceof \stdClass)) {
                continue;
            }
            foreach (self::annotations($child, [...$path, $key]) as $annotation) {
                $found[] = $annotation;
            }
        }
        return $found;
    }

    /**
     * True for `properties.a.properties.b…`: the schema of a named property
     * reached through nothing but `properties` keywords.
     *
     * @param list<string|int> $path
     */
    private static function isPropertyPath(array $path): bool {
        if ($path === [] || count($path) % 2 !== 0) {
            return false;
        }
        foreach ($path as $i => $key) {
            if ($i % 2 === 0 && $key !== 'properties') {
                return false;
            }
        }
        return true;
    }

    /**
     * The property's single primitive type, allowing `null` beside it.
     *
     * @param array<array-key, mixed> $property
     */
    private static function headerType(array $property): ?string {
        $types = $property['type'] ?? null;
        $types = is_string($types) ? [$types] : $types;
        if (!is_array($types)) {
            return null;
        }
        $types = array_values(array_filter($types, static fn ($t): bool => $t !== 'null'));
        return count($types) === 1 && in_array($types[0], self::HEADER_TYPES, true) ? $types[0] : null;
    }

    /**
     * The argument at a `properties.a.properties.b` path, or null.
     *
     * @param list<string|int> $path
     */
    private static function valueAt(mixed $arguments, array $path): mixed {
        $value = $arguments;
        for ($i = 1; $i < count($path); $i += 2) {
            if ($value instanceof \stdClass) {
                $value = (array)$value;
            }
            if (!is_array($value) || !array_key_exists($path[$i], $value)) {
                return null;
            }
            $value = $value[$path[$i]];
        }
        return $value;
    }

    /** An integer (or an integral float from JSON decoding) as a decimal string, in the safe range. */
    private static function integerString(mixed $value): ?string {
        if (is_float($value) && floor($value) === $value && abs($value) <= self::MAX_SAFE_INTEGER) {
            $value = (int)$value;
        }
        if (!is_int($value) || abs($value) > self::MAX_SAFE_INTEGER) {
            return null;
        }
        return (string)$value;
    }
}
