<?php

declare(strict_types=1);

namespace SilverShop\OrderConfirmation\Tests\Stub;

use SilverShop\Model\Order;
use SilverStripe\Core\Extension;
use SilverStripe\Dev\TestOnly;

/**
 * Test-only stand-in for the order API of silvershop-suite/gift-wrap (not installed in the clean room): the same
 * field names and `HasGiftDetails()`.
 *
 * @extends Extension<Order>
 */
class GiftOrderStub extends Extension implements TestOnly
{
    private static array $db = [
        'IsGift' => 'Boolean',
        'GiftMessage' => 'Text',
        'GiftTo' => 'Varchar(100)',
    ];

    public function HasGiftDetails(): bool
    {
        $owner = $this->getOwner();

        return (bool) $owner->getField('IsGift')
            && ((string) $owner->getField('GiftMessage') !== '' || (string) $owner->getField('GiftTo') !== '');
    }
}
