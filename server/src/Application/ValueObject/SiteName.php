<?php

namespace Zieren\WYT\Application\ValueObject;

use InvalidArgumentException;

/** A site as an activity lists it: a host name, read from whatever was typed or pasted. */
final class SiteName
{
    public readonly string $value;

    public function __construct(string $input)
    {
        $site = AccessRule::normalizeSite($input);
        if (str_contains($site, '/')) {
            throw new InvalidArgumentException('Enter only the site, like classroom.google.com, with nothing after it.');
        }
        $this->value = $site;
    }
}
