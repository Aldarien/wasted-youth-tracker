<?php

namespace Zieren\WYT\Application\Audit;

use DateTimeInterface;
use ReflectionClass;
use ReflectionParameter;
use Zieren\WYT\Application\Command\AddAccessRuleCommand;
use Zieren\WYT\Application\Command\Command;
use Zieren\WYT\Application\Command\GrantMinutesCommand;
use Zieren\WYT\Application\Command\QuickBlockCommand;
use Zieren\WYT\Application\Command\SetOverrideMinutesCommand;
use Zieren\WYT\Application\Command\SetOverrideSlotsCommand;
use Zieren\WYT\Application\Command\ClearOverridesCommand;
use Zieren\WYT\Application\Command\UnlockOverrideCommand;
use Zieren\WYT\Application\ValueObject\AccessRule;

/**
 * Turns a command into audit text: action (class short name), a subject and a JSON detail made of
 * its public properties. Secrets are replaced by "[redacted]" and never reach the log.
 */
final class CommandAuditFormatter
{
    public const REDACTED = '[redacted]';

    /** Property names (lower-cased, underscores and dashes removed) that always hold secrets. */
    private const SECRET_NAMES = [
        'password', 'passwordconfirm', 'passwd', 'passphrase', 'secret', 'secretkey', 'privatekey',
        'apikey', 'token', 'accesstoken', 'enrollmenttoken', 'authorization', 'signingkey', 'credential',
    ];

    /** Substrings that mark a name (or a config key) as secret. */
    private const SECRET_FRAGMENTS = ['password', 'passwd', 'secret', 'token', 'privatekey', 'apikey', 'credential'];

    public function action(Command $command): string
    {
        $name = strrchr($command::class, '\\');
        return $name === false ? $command::class : substr($name, 1);
    }

    /** @return array{subject: string, detail: string} */
    public function describe(Command $command): array
    {
        $properties = $this->redactedProperties($command);
        $subject = match (true) {
            $command instanceof UnlockOverrideCommand,
            $command instanceof SetOverrideMinutesCommand,
            $command instanceof SetOverrideSlotsCommand,
            $command instanceof ClearOverridesCommand =>
                sprintf('%s / limit %s / %s', $properties['userId'], $properties['limitId'], $properties['date']),
            $command instanceof GrantMinutesCommand =>
                sprintf('%s / limit %s / %s minutes', $properties['userId'], $properties['limitId'], $properties['minutes']),
            $command instanceof QuickBlockCommand =>
                sprintf('%s / limit %s', $properties['userId'], $properties['limitId']),
            // An entry for everyone has no child to name.
            $command instanceof AddAccessRuleCommand => $command->userId ?? $command->rule->pattern,
            default => $this->firstScalar($properties),
        };
        return [
            'subject' => $subject,
            'detail' => (string) json_encode($properties, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR),
        ];
    }

    /** @return array<string, mixed> */
    private function redactedProperties(Command $command): array
    {
        $sensitive = $this->sensitiveParameters($command);
        $out = [];
        foreach (get_object_vars($command) as $name => $value) {
            $out[$name] = $this->isSecretName($name) || isset($sensitive[$name])
                ? self::REDACTED
                : $this->plain($value);
        }
        // Config commands carry a key/value pair: hide the value when the key names a secret.
        if (isset($out['key'], $out['value']) && is_string($out['key']) && $this->isSecretName($out['key'])) {
            $out['value'] = self::REDACTED;
        }
        return $out;
    }

    /** @return array<string, true> constructor parameters marked #[\SensitiveParameter] */
    private function sensitiveParameters(Command $command): array
    {
        $constructor = (new ReflectionClass($command))->getConstructor();
        $names = [];
        foreach ($constructor?->getParameters() ?? [] as $parameter) {
            if ($this->hasSensitiveAttribute($parameter)) {
                $names[$parameter->getName()] = true;
            }
        }
        return $names;
    }

    private function hasSensitiveAttribute(ReflectionParameter $parameter): bool
    {
        return $parameter->getAttributes(\SensitiveParameter::class) !== [];
    }

    private function isSecretName(string $name): bool
    {
        $normalized = strtolower(str_replace(['_', '-', ' ', '.'], '', $name));
        if (in_array($normalized, self::SECRET_NAMES, true)) {
            return true;
        }
        foreach (self::SECRET_FRAGMENTS as $fragment) {
            if (str_contains($normalized, $fragment)) {
                return true;
            }
        }
        return false;
    }

    private function plain(mixed $value): mixed
    {
        if ($value === null || is_scalar($value)) {
            return $value;
        }
        if ($value instanceof DateTimeInterface) {
            return $value->format('c');
        }
        if (is_array($value)) {
            return array_map(fn (mixed $item): mixed => $this->plain($item), $value);
        }
        if ($value instanceof AccessRule) {
            $rule = ['mode' => $value->mode, 'kind' => $value->kind, 'pattern' => $value->pattern];
            return $value->until === null ? $rule : $rule + ['until' => date('c', $value->until)];
        }
        if (is_object($value)) {
            // Value objects (Minutes, SlotExpression, ...) expose a single public $value.
            $vars = get_object_vars($value);
            if (array_key_exists('value', $vars) && (is_scalar($vars['value']) || $vars['value'] === null)) {
                return $vars['value'];
            }
            return (new ReflectionClass($value))->getShortName();
        }
        return null;
    }

    /** @param array<string, mixed> $properties */
    private function firstScalar(array $properties): string
    {
        foreach ($properties as $value) {
            if (is_string($value) || is_int($value)) {
                return (string) $value;
            }
        }
        return '';
    }
}
