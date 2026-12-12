<?php

namespace Zieren\WYT\Application\Api\Action;

/** One named input of an action. */
final class Field
{
    public function __construct(public readonly string $name, public readonly FieldType $type)
    {
    }

    /** @param array<array-key, mixed> $input */
    public function parse(array $input): mixed
    {
        return $this->type->parse($this->name, $input[$this->name] ?? null);
    }

    /** @return array{name: string, type: string, required: bool} */
    public function describe(): array
    {
        return ['name' => $this->name, 'type' => $this->type->label(), 'required' => $this->type->isRequired()];
    }
}
