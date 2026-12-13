<?php

namespace Zieren\WYT\Application\Alert;

/** How many open alerts anything asks for. The only place these numbers are written. */
final class AlertCaps
{
    /** The alerts of the alerts page, the API and the time requests that can still be answered. */
    public const OPEN = 200;

    /** The banner and the number in the header. */
    public const BANNER = 20;

    private function __construct()
    {
    }
}
