<?php

namespace Zieren\WYT\Application\Api\Action;

/** One named input of an action. */
final class Field
{
    /** @param ?string $note what a client must know that the type cannot say, such as a conditional requirement */
    public function __construct(
        public readonly string $name,
        public readonly FieldType $type,
        public readonly ?string $note = null
    ) {
    }

    /** @param array<array-key, mixed> $input */
    public function parse(array $input): mixed
    {
        return $this->type->parse($this->name, $input[$this->name] ?? null);
    }

    /** @return array{name: string, type: string, required: bool, note?: string} */
    public function describe(): array
    {
        $description = ['name' => $this->name, 'type' => $this->type->label(), 'required' => $this->type->isRequired()];
        if ($this->note !== null) {
            $description['note'] = $this->note;
        }
        return $description;
    }
}
