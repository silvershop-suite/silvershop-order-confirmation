<?php

declare(strict_types=1);

namespace SilverShop\OrderConfirmation\Tests\Stub;

use SilverShop\Model\OrderItem;
use SilverStripe\Core\Extension;
use SilverStripe\Dev\TestOnly;
use SilverStripe\Model\ArrayData;
use SilverStripe\Model\List\ArrayList;

/**
 * Test-only stand-in for the order line API of silvershop-suite/personalisation (not installed in the clean room):
 * the same field names, `PersonalisationSummary()` and `getIsPersonalised()`.
 *
 * @extends Extension<OrderItem>
 */
class PersonalisedItemStub extends Extension implements TestOnly
{
    private static array $db = [
        'PersonalisationData' => 'Text',
        'PersonalisationHash' => 'Varchar(32)',
    ];

    public function PersonalisationSummary(): ArrayList
    {
        $list = ArrayList::create();
        $data = json_decode((string) $this->getOwner()->getField('PersonalisationData'), true);
        foreach (is_array($data) ? $data : [] as $entry) {
            $list->push(ArrayData::create([
                'Label' => (string) ($entry['label'] ?? ''),
                'Value' => (string) ($entry['value'] ?? ''),
            ]));
        }

        return $list;
    }

    public function getIsPersonalised(): bool
    {
        return (string) $this->getOwner()->getField('PersonalisationHash') !== '';
    }
}
