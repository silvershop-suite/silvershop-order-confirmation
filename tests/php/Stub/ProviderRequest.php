<?php

declare(strict_types=1);

namespace SilverShop\OrderConfirmation\Tests\Stub;

use Omnipay\Common\Message\AbstractRequest;
use SilverStripe\Dev\TestOnly;

/**
 * A question to the {@see ProviderGateway}.
 */
class ProviderRequest extends AbstractRequest implements TestOnly
{
    public function setStep(string $step): static
    {
        return $this->setParameter('step', $step);
    }

    /**
     * @return array<string, mixed>
     */
    public function getData(): array
    {
        return ['step' => $this->getParameter('step')];
    }

    /**
     * @param array<string, mixed> $data
     */
    public function sendData($data): ProviderResponse
    {
        return $this->response = new ProviderResponse($this, $data + [
            'status' => $data['step'] === 'capture' ? 'paid' : ProviderGateway::$status,
        ]);
    }
}
