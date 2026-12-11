<?php

declare(strict_types=1);

namespace SilverShop\OrderConfirmation\Tests\Stub;

use RuntimeException;
use SilverShop\Model\Order;
use SilverStripe\Core\Extension;
use SilverStripe\Dev\TestOnly;

/**
 * Another module that fails after the order is written, while core can still undo it.
 *
 * @extends Extension<Order>
 */
class FailingOrderStub extends Extension implements TestOnly
{
    public static bool $isFailing = false;

    public function onAfterWrite(): void
    {
        if (self::$isFailing && $this->getOwner()->Status !== 'Cart') {
            throw new RuntimeException('Something else went wrong');
        }
    }
}
