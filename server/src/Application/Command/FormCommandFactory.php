<?php

namespace Zieren\WYT\Application\Command;

use Zieren\WYT\Application\Api\Action\ActionCatalogue;

/**
 * The console's forms: the first button of the body (see ConsoleButtons) becomes its command, built by the catalogue.
 */
final class FormCommandFactory
{
    public function __construct(private readonly ActionCatalogue $catalogue = new ActionCatalogue())
    {
    }

    public function create(array $body): Command
    {
        return $this->catalogue->build(ConsoleButtons::firstOf($body), $body);
    }
}
