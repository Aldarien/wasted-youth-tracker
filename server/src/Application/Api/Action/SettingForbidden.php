<?php

namespace Zieren\WYT\Application\Api\Action;

/** The action may run, but not on this setting key: a token never writes it. */
final class SettingForbidden extends ActionForbidden
{
    public function __construct(public readonly string $key)
    {
        parent::__construct("setting $key");
    }
}
