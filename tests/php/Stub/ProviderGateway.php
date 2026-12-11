<?php

declare(strict_types=1);

namespace SilverShop\OrderConfirmation\Tests\Stub;

use Omnipay\Common\AbstractGateway;
use Omnipay\Common\Message\AbstractRequest;
use SilverStripe\Dev\TestOnly;

/**
 * A payment provider like Mollie: the customer pays on its own site. The customer's return and the provider's message
 * both make the shop ask what became of the payment; neither of them says so itself.
 */
class ProviderGateway extends AbstractGateway implements TestOnly
{
    /** What the provider knows about the payment: open, paid, authorized, canceled, expired or failed. */
    public static string $status = 'open';

    public function getName(): string
    {
        return 'Provider';
    }

    /**
     * @param array<string, mixed> $options
     */
    public function purchase(array $options = []): AbstractRequest
    {
        return $this->createRequest(ProviderRequest::class, ['step' => 'start'] + $options);
    }

    /**
     * @param array<string, mixed> $options
     */
    public function completePurchase(array $options = []): AbstractRequest
    {
        return $this->createRequest(ProviderRequest::class, ['step' => 'ask'] + $options);
    }

    /**
     * @param array<string, mixed> $options
     */
    public function authorize(array $options = []): AbstractRequest
    {
        return $this->purchase($options);
    }

    /**
     * @param array<string, mixed> $options
     */
    public function completeAuthorize(array $options = []): AbstractRequest
    {
        return $this->completePurchase($options);
    }

    /**
     * @param array<string, mixed> $options
     */
    public function capture(array $options = []): AbstractRequest
    {
        return $this->createRequest(ProviderRequest::class, ['step' => 'capture'] + $options);
    }
}
