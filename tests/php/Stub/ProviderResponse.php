<?php

declare(strict_types=1);

namespace SilverShop\OrderConfirmation\Tests\Stub;

use Omnipay\Common\Message\AbstractResponse;
use Omnipay\Common\Message\RedirectResponseInterface;
use SilverStripe\Dev\TestOnly;

/**
 * What the {@see ProviderGateway} answers.
 */
class ProviderResponse extends AbstractResponse implements RedirectResponseInterface, TestOnly
{
    public function isSuccessful(): bool
    {
        return $this->data['step'] !== 'start' && in_array($this->data['status'], ['paid', 'authorized'], true);
    }

    public function isRedirect(): bool
    {
        return $this->data['step'] === 'start';
    }

    public function getRedirectUrl(): string
    {
        return 'https://provider.example.com/pay';
    }

    public function getTransactionReference(): string
    {
        return 'tr_test';
    }

    public function getMessage(): string
    {
        return (string) $this->data['status'];
    }
}
