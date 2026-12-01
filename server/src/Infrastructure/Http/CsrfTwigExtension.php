<?php

namespace Zieren\WYT\Infrastructure\Http;

use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;
use Zieren\WYT\Application\Service\CsrfTokenService;

/** Provides {{ csrf_field() }}: the hidden CSRF input required inside every POST form. */
final class CsrfTwigExtension extends AbstractExtension
{
    public function __construct(private readonly CsrfTokenService $tokens)
    {
    }

    public function getFunctions(): array
    {
        return [new TwigFunction('csrf_field', $this->tokens->field(...), ['is_safe' => ['html']])];
    }
}
