<?php

namespace Zieren\WYT\Application\Api\Action;

use DateTimeImmutable;

/** The kinds of input an action field accepts, and how each is read from untrusted input. */
enum FieldType: string
{
    case String = 'string';
    case Int = 'int';
    case OptionalString = 'optionalString';
    case OptionalInt = 'optionalInt';
    case Date = 'date';
    case Bool = 'bool';

    public function isRequired(): bool
    {
        return match ($this) {
            self::OptionalString, self::OptionalInt, self::Bool => false,
            default => true,
        };
    }

    /** The type a client sees: an optional value is of its plain type and not required. */
    public function label(): string
    {
        return match ($this) {
            self::OptionalInt => 'int',
            self::OptionalString => 'string',
            default => $this->value,
        };
    }

    /**
     * @throws \InvalidArgumentException naming the field when the value does not fit
     */
    public function parse(string $field, mixed $value): mixed
    {
        return match ($this) {
            self::String => $this->string($field, $value),
            self::Int => $this->int($field, $value),
            self::OptionalString => $value === null || (is_string($value) && trim($value) === '') ? null : $this->string($field, $value),
            self::OptionalInt => $value === null || $value === '' ? null : $this->int($field, $value),
            self::Date => $this->date($field, $value),
            self::Bool => $value === null ? false : $this->bool($field, $value),
        };
    }

    private function string(string $field, mixed $value): string
    {
        if (!is_string($value) || trim($value) === '') {
            throw self::invalid($field);
        }
        return trim($value);
    }

    private function int(string $field, mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value)) {
            $int = filter_var($value, FILTER_VALIDATE_INT);
            if ($int !== false) {
                return $int;
            }
        }
        throw self::invalid($field);
    }

    private function date(string $field, mixed $value): DateTimeImmutable
    {
        $text = $this->string($field, $value);
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $text);
        if ($date === false || $date->format('Y-m-d') !== $text) {
            throw self::invalid($field);
        }
        return $date;
    }

    private function bool(string $field, mixed $value): bool
    {
        if (!is_bool($value)) {
            throw self::invalid($field);
        }
        return $value;
    }

    private static function invalid(string $field): \InvalidArgumentException
    {
        return new \InvalidArgumentException("Missing or invalid field: $field");
    }
}
