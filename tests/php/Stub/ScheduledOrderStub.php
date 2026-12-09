<?php

declare(strict_types=1);

namespace SilverShop\OrderConfirmation\Tests\Stub;

use SilverShop\Model\Order;
use SilverStripe\Core\Extension;
use SilverStripe\Dev\TestOnly;

/**
 * Test-only stand-in for the order API of silvershop-suite/delivery-scheduling (`SelectedWindowSummary()`) and
 * silvershop-suite/click-and-collect (`IsPickup()`), neither of which is installed in the clean room.
 *
 * @extends Extension<Order>
 */
class ScheduledOrderStub extends Extension implements TestOnly
{
    private static array $db = [
        'StubWindow' => 'Varchar(100)',
        'StubPickup' => 'Boolean',
    ];

    public function SelectedWindowSummary(): string
    {
        return (string) $this->getOwner()->getField('StubWindow');
    }

    public function IsPickup(): bool
    {
        return (bool) $this->getOwner()->getField('StubPickup');
    }
}
