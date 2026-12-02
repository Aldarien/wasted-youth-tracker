<?php

namespace Zieren\WYT\Application\Service;

/**
 * What bin/evaluate-alerts.php does after raising alerts: email (if configured) and push (if
 * configured), independently. An email failure does not stop the push; push never throws.
 */
final class AlertNotificationRunner
{
    public function __construct(
        private readonly ?AlertEmailDispatcher $email,
        private readonly ?AlertNtfyDispatcher $ntfy
    ) {
    }

    /**
     * @return array{emailed: ?int, pushed: ?int, emailError: ?\Throwable} null = channel not configured
     */
    public function run(): array
    {
        $emailed = null;
        $error = null;
        if ($this->email !== null) {
            try {
                $emailed = $this->email->dispatch();
            } catch (\Throwable $e) {
                $error = $e;
            }
        }
        $pushed = $this->ntfy?->dispatch();
        return ['emailed' => $emailed, 'pushed' => $pushed, 'emailError' => $error];
    }
}
