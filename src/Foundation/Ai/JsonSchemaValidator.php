<?php

namespace Datacrest\Automation\Foundation\Ai;

/**
 * Validates decoded AI output against the subset of JSON Schema we use in prompts:
 * type (incl. ["string","null"]), properties, required, additionalProperties:false, items, enum,
 * minLength/maxLength, minItems/maxItems, minimum/maximum, pattern.
 * AI output is untrusted: OpenAI strict mode should already guarantee the shape, this re-checks it locally.
 */
final class JsonSchemaValidator
{
    /** @return list<string> errors (empty = valid) */
    public function validate(mixed $data, array $schema, string $path = '$'): array
    {
        $errors = [];
        $types  = (array) ($schema['type'] ?? []);
        if ($types !== [] && ! $this->matchesAnyType($data, $types)) {
            return ["{$path}: expected " . implode('|', $types) . ', got ' . get_debug_type($data)];
        }
        if (isset($schema['enum']) && ! in_array($data, $schema['enum'], true)) {
            $errors[] = "{$path}: value not allowed";
        }

        if (is_string($data)) {
            $len = mb_strlen($data);
            if (isset($schema['minLength']) && $len < $schema['minLength']) {
                $errors[] = "{$path}: shorter than {$schema['minLength']}";
            }
            if (isset($schema['maxLength']) && $len > $schema['maxLength']) {
                $errors[] = "{$path}: longer than {$schema['maxLength']}";
            }
            if (isset($schema['pattern']) && ! preg_match('/' . str_replace('/', '\/', $schema['pattern']) . '/u', $data)) {
                $errors[] = "{$path}: does not match pattern";
            }
        }

        if (is_int($data) || is_float($data)) {
            if (isset($schema['minimum']) && $data < $schema['minimum']) {
                $errors[] = "{$path}: below {$schema['minimum']}";
            }
            if (isset($schema['maximum']) && $data > $schema['maximum']) {
                $errors[] = "{$path}: above {$schema['maximum']}";
            }
        }

        if (is_array($data) && array_is_list($data) && in_array('array', $types, true)) {
            $n = count($data);
            if (isset($schema['minItems']) && $n < $schema['minItems']) {
                $errors[] = "{$path}: fewer than {$schema['minItems']} items";
            }
            if (isset($schema['maxItems']) && $n > $schema['maxItems']) {
                $errors[] = "{$path}: more than {$schema['maxItems']} items";
            }
            if (isset($schema['items'])) {
                foreach ($data as $i => $item) {
                    array_push($errors, ...$this->validate($item, $schema['items'], "{$path}[{$i}]"));
                }
            }
        } elseif (is_array($data) && in_array('object', $types, true)) {
            $props = $schema['properties'] ?? [];
            foreach ($schema['required'] ?? [] as $req) {
                if (! array_key_exists($req, $data)) {
                    $errors[] = "{$path}.{$req}: missing";
                }
            }
            foreach ($data as $k => $v) {
                if (isset($props[$k])) {
                    array_push($errors, ...$this->validate($v, $props[$k], "{$path}.{$k}"));
                } elseif (($schema['additionalProperties'] ?? true) === false) {
                    $errors[] = "{$path}.{$k}: not allowed";
                }
            }
        }

        return $errors;
    }

    private function matchesAnyType(mixed $v, array $types): bool
    {
        foreach ($types as $t) {
            $ok = match ($t) {
                'object'  => is_array($v) && ($v === [] || ! array_is_list($v)),
                'array'   => is_array($v) && array_is_list($v),
                'string'  => is_string($v),
                'integer' => is_int($v),
                'number'  => is_int($v) || is_float($v),
                'boolean' => is_bool($v),
                'null'    => $v === null,
                default   => false,
            };
            if ($ok) {
                return true;
            }
        }

        return false;
    }
}
