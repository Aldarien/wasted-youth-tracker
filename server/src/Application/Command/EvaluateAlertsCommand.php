<?php

namespace Zieren\WYT\Application\Command;

use Zieren\WYT\Application\ValueObject\RxResult;

/** Dispatched after each /v1/rx for a tracked child; carries the result already computed for the response. */
final class EvaluateAlertsCommand implements Command
{
    public function __construct(
        public readonly string $userId,
        public readonly RxResult $result
    ) {
    }
}
