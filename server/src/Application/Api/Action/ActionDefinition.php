<?php

namespace Zieren\WYT\Application\Api\Action;

use DateTimeImmutable;
use Zieren\WYT\Application\Command\Command;
use Zieren\WYT\Domain\Security\TokenLevel;

/** One thing a parent can do: its name, inputs, who may do it, and the command it becomes. */
final class ActionDefinition
{
    /**
     * @param ?TokenLevel $level the least token level that may run it (for any input); null means never by token
     * @param list<Field> $fields
     * @param \Closure(array<string, mixed>): Command $build receives the parsed input
     * @param (\Closure(array<string, mixed>, DateTimeImmutable): ?TokenLevel)|null $levelFor the level this input
     *        needs, when it depends on the input (null result: never by token); $level is then the least it can be
     */
    public function __construct(
        public readonly string $name,
        public readonly ?TokenLevel $level,
        public readonly array $fields,
        private readonly \Closure $build,
        private readonly ?\Closure $levelFor = null
    ) {
    }

    /**
     * @param array<array-key, mixed> $input
     * @return array<string, mixed> the declared fields only, typed
     * @throws \InvalidArgumentException naming the first field that does not fit
     */
    public function parse(array $input): array
    {
        $parsed = [];
        foreach ($this->fields as $field) {
            $parsed[$field->name] = $field->parse($input);
        }
        return $parsed;
    }

    /** Whether the level needed is only known once the input is read. */
    public function levelDependsOnInput(): bool
    {
        return $this->levelFor !== null;
    }

    /** @param array<string, mixed> $parsed */
    public function levelFor(array $parsed, DateTimeImmutable $now): ?TokenLevel
    {
        return $this->levelFor === null ? $this->level : ($this->levelFor)($parsed, $now);
    }

    /** @param array<string, mixed> $parsed */
    public function command(array $parsed): Command
    {
        return ($this->build)($parsed);
    }

    /** @return array{name: string, level: ?string, fields: list<array{name: string, type: string, required: bool}>} */
    public function describe(): array
    {
        return [
            'name' => $this->name,
            'level' => $this->level?->value,
            'fields' => array_map(static fn (Field $field): array => $field->describe(), $this->fields),
        ];
    }
}
