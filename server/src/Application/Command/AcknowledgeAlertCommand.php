<?php

namespace Zieren\WYT\Application\Command;

/** Dismisses one alert, or every open alert when alertId is null. */
final class AcknowledgeAlertCommand implements Command
{
    public function __construct(public readonly ?int $alertId)
    {
    }
}
