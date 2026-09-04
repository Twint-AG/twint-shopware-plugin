<?php

declare(strict_types=1);

namespace Twint\ExpressCheckout\Exception;

class ExpressCheckoutUnavailableException extends PairingException
{
    public function __construct(
        private readonly string $snippetKey
    ) {
        parent::__construct($snippetKey);
    }

    public function getSnippetKey(): string
    {
        return $this->snippetKey;
    }
}
