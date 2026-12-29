<?php

declare(strict_types=1);

namespace App\Modules\AuditTrails;

use BackedEnum;
use DateTimeInterface;
use JsonSerializable;
use stdClass;
use Stringable;
use UnitEnum;

/**
 * Filters excluded and sensitive attributes before data ever enters `audit_outbox`
 * or `audit_trails`. Respects model JSON/array casts (preserving object `{}` vs
 * array `[]` diffs and plain text strings), redacts nested sensitive keys, and
 * scrubs inline Bearer tokens across attributes and HTTP metadata.
 */
final class AuditAttributeSanitizer
{
    private const BEARER_PATTERN = '/\bBearer\s+[A-Za-z0-9\-._~+\/]+=*/i';

    private const REDACTED_VALUE = '[REDACTED]';

    /** @var array<string, true> */
    private array $globalExclusions = [];

    /**
     * @param  list<string>  $globalExclusions
     */
    public function __construct(array $globalExclusions = [])
    {
        foreach ($globalExclusions as $key) {
            $normalized = strtolower(trim($key));

            if ($normalized !== '') {
                $this->globalExclusions[$normalized] = true;
            }
        }
    }

    /**
     * Checks whether a column/attribute name (including primary keys) is excluded or sensitive.
     *
     * @param  list<string>  $moduleExclusions
     */
    public function isExcludedAttribute(string $attribute, array $moduleExclusions = []): bool
    {
        $normalized = strtolower(trim($attribute));

        if ($normalized === '') {
            return false;
        }

        return $this->isExcludedKey($normalized, $this->buildExclusionMap($moduleExclusions));
    }

    /**
     * Filters top-level model attributes, stripping any module-excluded or globally sensitive key.
     *
     * @param  array<string, mixed>  $attributes
     * @param  list<string>  $moduleExclusions
     * @param  list<string>  $jsonCastKeys
     * @return array<string, mixed>
     */
    public function sanitizeAttributes(array $attributes, array $moduleExclusions = [], array $jsonCastKeys = []): array
    {
        $excluded = $this->buildExclusionMap($moduleExclusions);
        $jsonKeys = $this->buildKeyMap($jsonCastKeys);
        $sanitized = [];

        foreach ($attributes as $key => $value) {
            $normalizedKey = strtolower(trim($key));

            if ($this->isExcludedKey($normalizedKey, $excluded)) {
                continue;
            }

            $sanitized[$key] = $this->normalizeValue($value, $excluded, 0, isset($jsonKeys[$normalizedKey]));
        }

        return $sanitized;
    }

    /**
     * Extracts ONLY changed non-excluded attributes for an `updated` or `restored` event.
     *
     * @param  array<string, mixed>  $original
     * @param  array<string, mixed>  $changes
     * @param  list<string>  $moduleExclusions
     * @param  list<string>  $jsonCastKeys
     * @return array{old: array<string, mixed>, new: array<string, mixed>}
     */
    public function extractChangedPair(
        array $original,
        array $changes,
        array $moduleExclusions = [],
        array $jsonCastKeys = [],
    ): array {
        $excluded = $this->buildExclusionMap($moduleExclusions);
        $jsonKeys = $this->buildKeyMap($jsonCastKeys);
        $oldValues = [];
        $newValues = [];

        foreach ($changes as $key => $newValue) {
            $normalizedKey = strtolower(trim($key));

            if ($this->isExcludedKey($normalizedKey, $excluded)) {
                continue;
            }

            $isJson = isset($jsonKeys[$normalizedKey]);

            $normalizedOld = array_key_exists($key, $original)
                ? $this->normalizeValue($original[$key], $excluded, 0, $isJson)
                : null;
            $normalizedNew = $this->normalizeValue($newValue, $excluded, 0, $isJson);

            if ($this->valuesEqual($normalizedOld, $normalizedNew)) {
                continue;
            }

            $oldValues[$key] = $normalizedOld;
            $newValues[$key] = $normalizedNew;
        }

        // Ignore noise-only timestamp touches (e.g. lockUser or password-only updates where
        // password was excluded and only updated_at remained).
        if (array_keys($newValues) === ['updated_at']) {
            return ['old' => [], 'new' => []];
        }

        return [
            'old' => $oldValues,
            'new' => $newValues,
        ];
    }

    public function sanitizeErrorMessage(string $message): string
    {
        return $this->sanitizeText($message, 1000) ?? '';
    }

    public function sanitizeText(?string $value, int $maxLength = 512): ?string
    {
        if ($value === null) {
            return null;
        }

        $cleaned = preg_replace(self::BEARER_PATTERN, 'Bearer ' . self::REDACTED_VALUE, $value) ?? $value;
        $trimmed = trim(preg_replace('/[\x00-\x1F\x7F]+/', ' ', $cleaned) ?? $cleaned);

        if ($trimmed === '') {
            return null;
        }

        return mb_substr($trimmed, 0, max(1, $maxLength));
    }

    /**
     * @param  list<string>  $moduleExclusions
     * @return array<string, true>
     */
    private function buildExclusionMap(array $moduleExclusions): array
    {
        $map = $this->globalExclusions;

        foreach ($moduleExclusions as $key) {
            $normalized = strtolower(trim($key));

            if ($normalized !== '') {
                $map[$normalized] = true;
            }
        }

        return $map;
    }

    /**
     * @param  list<string>  $keys
     * @return array<string, true>
     */
    private function buildKeyMap(array $keys): array
    {
        $map = [];

        foreach ($keys as $key) {
            $normalized = strtolower(trim($key));

            if ($normalized !== '') {
                $map[$normalized] = true;
            }
        }

        return $map;
    }

    /**
     * @param  array<string, true>  $excluded
     */
    private function isExcludedKey(string $normalizedKey, array $excluded): bool
    {
        if (isset($excluded[$normalizedKey])) {
            return true;
        }

        if ($normalizedKey === 'hash' || str_ends_with($normalizedKey, '_hash')) {
            return true;
        }

        foreach (['password', 'secret', 'token', 'cookie', 'api_key', 'private_key'] as $needle) {
            if (str_contains($normalizedKey, $needle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, true>  $excluded
     */
    private function normalizeValue(mixed $value, array $excluded, int $depth = 0, bool $isJsonAttribute = false): mixed
    {
        if ($depth >= 6) {
            return '[TRUNCATED]';
        }

        if ($value === null || is_bool($value) || is_int($value) || is_float($value)) {
            return $value;
        }

        if (is_string($value)) {
            $trimmed = trim($value);

            // Decode JSON-cast attributes preserving empty object ({}) vs empty array ([]) distinction
            if ($isJsonAttribute && $trimmed !== '' && ($trimmed[0] === '{' || $trimmed[0] === '[')) {
                $decoded = json_decode($trimmed, false);

                if (json_last_error() === JSON_ERROR_NONE && ($decoded instanceof stdClass || is_array($decoded))) {
                    return $this->normalizeJsonStructure($decoded, $excluded, $depth + 1);
                }
            }

            $redacted = preg_replace(self::BEARER_PATTERN, 'Bearer ' . self::REDACTED_VALUE, $value) ?? $value;

            // Plain text column: keep exact string (so "{}" -> "[]" diffs are never lost),
            // but still redact sensitive keys if the string happens to be a JSON payload with secrets.
            if (! $isJsonAttribute && $trimmed !== '' && ($trimmed[0] === '{' || $trimmed[0] === '[')) {
                $decoded = json_decode($trimmed, false);

                if (json_last_error() === JSON_ERROR_NONE && ($decoded instanceof stdClass || is_array($decoded))) {
                    $didRedact = false;
                    $scrubbed = $this->redactPlainJsonStructure($decoded, $excluded, $depth + 1, $didRedact);

                    if ($didRedact) {
                        $encoded = json_encode($scrubbed, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

                        if (is_string($encoded)) {
                            return $encoded;
                        }
                    }
                }
            }

            return $redacted;
        }

        if ($value instanceof stdClass) {
            return $this->normalizeJsonStructure($value, $excluded, $depth + 1);
        }

        if ($value instanceof DateTimeInterface) {
            return $value->format(DateTimeInterface::ATOM);
        }

        if ($value instanceof BackedEnum) {
            return $value->value;
        }

        if ($value instanceof UnitEnum) {
            return $value->name;
        }

        if ($value instanceof JsonSerializable) {
            return $this->normalizeValue($value->jsonSerialize(), $excluded, $depth + 1);
        }

        if (is_array($value)) {
            $result = [];

            foreach ($value as $k => $v) {
                if (is_string($k) && $this->isExcludedKey(strtolower(trim($k)), $excluded)) {
                    $result[$k] = self::REDACTED_VALUE;

                    continue;
                }

                $result[$k] = $this->normalizeValue($v, $excluded, $depth + 1);
            }

            return $result;
        }

        if ($value instanceof Stringable) {
            return $this->normalizeValue((string) $value, $excluded, $depth + 1);
        }

        return get_debug_type($value);
    }

    /**
     * Normalizes a decoded JSON value (stdClass or array) while preserving `{}` vs `[]`.
     *
     * @param  array<string, true>  $excluded
     */
    private function normalizeJsonStructure(mixed $value, array $excluded, int $depth): mixed
    {
        if ($depth >= 6) {
            return '[TRUNCATED]';
        }

        if ($value instanceof stdClass) {
            $vars = get_object_vars($value);

            if ($vars === []) {
                return new stdClass();
            }

            $result = [];

            foreach ($vars as $k => $v) {
                if ($this->isExcludedKey(strtolower(trim($k)), $excluded)) {
                    $result[$k] = self::REDACTED_VALUE;

                    continue;
                }

                $result[$k] = $this->normalizeJsonStructure($v, $excluded, $depth + 1);
            }

            return $result;
        }

        if (is_array($value)) {
            $result = [];

            foreach ($value as $k => $v) {
                if (is_string($k) && $this->isExcludedKey(strtolower(trim($k)), $excluded)) {
                    $result[$k] = self::REDACTED_VALUE;

                    continue;
                }

                $result[$k] = $this->normalizeJsonStructure($v, $excluded, $depth + 1);
            }

            return $result;
        }

        return $this->normalizeValue($value, $excluded, $depth);
    }

    /**
     * Walks a decoded plain-text JSON string and sets `$didRedact = true` ONLY when
     * an excluded key or Bearer token is actually redacted, preserving exact object/array shapes.
     *
     * @param  array<string, true>  $excluded
     */
    private function redactPlainJsonStructure(mixed $value, array $excluded, int $depth, bool &$didRedact): mixed
    {
        if ($depth >= 6) {
            return $value;
        }

        if ($value instanceof stdClass) {
            $copy = new stdClass();

            foreach (get_object_vars($value) as $k => $v) {
                if ($this->isExcludedKey(strtolower(trim($k)), $excluded)) {
                    $copy->{$k} = self::REDACTED_VALUE;
                    $didRedact = true;

                    continue;
                }

                $copy->{$k} = $this->redactPlainJsonStructure($v, $excluded, $depth + 1, $didRedact);
            }

            return $copy;
        }

        if (is_array($value)) {
            $copy = [];

            foreach ($value as $k => $v) {
                if (is_string($k) && $this->isExcludedKey(strtolower(trim($k)), $excluded)) {
                    $copy[$k] = self::REDACTED_VALUE;
                    $didRedact = true;

                    continue;
                }

                $copy[$k] = $this->redactPlainJsonStructure($v, $excluded, $depth + 1, $didRedact);
            }

            return $copy;
        }

        if (is_string($value)) {
            $replaced = preg_replace(self::BEARER_PATTERN, 'Bearer ' . self::REDACTED_VALUE, $value) ?? $value;

            if ($replaced !== $value) {
                $didRedact = true;
            }

            return $replaced;
        }

        return $value;
    }

    private function valuesEqual(mixed $a, mixed $b): bool
    {
        if ((is_scalar($a) || $a === null) && (is_scalar($b) || $b === null)) {
            return $a === $b;
        }

        if (is_scalar($a) || $a === null || is_scalar($b) || $b === null) {
            return false;
        }

        return json_encode($a) === json_encode($b);
    }
}
