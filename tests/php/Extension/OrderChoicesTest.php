<?php

declare(strict_types=1);

namespace SilverShop\OrderConfirmation\Tests\Extension;

use SilverShop\Model\Order;
use SilverShop\Model\OrderItem;
use SilverShop\OrderConfirmation\Tests\Stub\GiftOrderStub;
use SilverShop\OrderConfirmation\Tests\Stub\PersonalisedItemStub;
use SilverShop\OrderConfirmation\Tests\Stub\ScheduledOrderStub;
use SilverShop\Page\Product;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\View\SSViewer;

/**
 * What the customer chose in the checkout, as the Order exposes it to the confirmation templates: the delivery
 * window, the gift options and the personalised lines. The order API of the optional modules is stubbed, and so
 * are their include templates (tests/php/themes/modules), because none of those modules is installed here.
 */
class OrderChoicesTest extends SapphireTest
{
    public const MODULES_THEME = 'silvershop-suite/order-confirmation:/tests/php/themes/modules';

    protected $usesDatabase = true;

    protected static $required_extensions = [
        Order::class => [ScheduledOrderStub::class, GiftOrderStub::class],
        OrderItem::class => [PersonalisedItemStub::class],
    ];

    /** @var string[] */
    private array $themes = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->themes = SSViewer::get_themes();
    }

    protected function tearDown(): void
    {
        SSViewer::set_themes($this->themes);
        parent::tearDown();
    }

    public function testDeliveryWindowIsTheChosenWindow(): void
    {
        $order = $this->makeOrder(['StubWindow' => '  Thursday 10 December 2026 · 10:00–12:00 ']);

        $this->assertSame('Thursday 10 December 2026 · 10:00–12:00', $order->ConfirmationDeliveryWindow());
        $this->assertFalse($order->ConfirmationIsPickup());

        $order->StubPickup = true;
        $this->assertTrue($order->ConfirmationIsPickup());
    }

    public function testNoDeliveryWindowWhenNoneWasChosen(): void
    {
        $this->assertSame('', $this->makeOrder()->ConfirmationDeliveryWindow());
    }

    public function testGiftNeedsAGiftWithDetails(): void
    {
        $this->useModuleIncludes();

        $withMessage = $this->makeOrder(['IsGift' => true, 'GiftMessage' => 'Happy birthday!']);
        $this->assertTrue($withMessage->ConfirmationHasGift());
        $this->assertTrue($this->makeOrder(['IsGift' => true, 'GiftTo' => 'Sam'])->ConfirmationHasGift());
        $this->assertFalse($this->makeOrder(['IsGift' => true])->ConfirmationHasGift(), 'A gift without details');
        $this->assertFalse($this->makeOrder(['GiftMessage' => 'Not a gift'])->ConfirmationHasGift());
    }

    public function testGiftNeedsTheGiftDetailsInclude(): void
    {
        // Without the gift-wrap include the page would throw on `<% include %>`, so the block must stay off.
        $order = $this->makeOrder(['IsGift' => true, 'GiftMessage' => 'Happy birthday!']);

        $this->assertFalse($order->ConfirmationHasGift());
    }

    public function testPersonalisedLinesListOnlyThePersonalisedLines(): void
    {
        $this->useModuleIncludes();
        $order = $this->makeOrder();
        $plain = $this->addLine($order, 'Mug');
        $engraved = $this->addLine($order, 'Ring', [['label' => 'Engraving', 'value' => 'A & B']]);

        $lines = $order->ConfirmationPersonalisedLines();

        $this->assertCount(1, $lines);
        $this->assertSame((int) $engraved->ID, (int) $lines->first()->ID);
        $this->assertNotContains((int) $plain->ID, $lines->column('ID'));
    }

    public function testPersonalisedLinesNeedTheLineSummaryInclude(): void
    {
        $order = $this->makeOrder();
        $this->addLine($order, 'Ring', [['label' => 'Engraving', 'value' => 'A & B']]);

        $this->assertCount(0, $order->ConfirmationPersonalisedLines());
    }

    private function useModuleIncludes(): void
    {
        SSViewer::set_themes([self::MODULES_THEME, SSViewer::DEFAULT_THEME]);
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function makeOrder(array $fields = []): Order
    {
        $order = Order::create();
        $order->Status = 'Paid';
        $order->update($fields);
        $order->write();

        return $order;
    }

    /**
     * @param array<int, array<string, string>> $personalisation
     */
    private function addLine(Order $order, string $title, array $personalisation = []): OrderItem
    {
        $product = Product::create();
        $product->Title = $title;
        $product->BasePrice = 25;
        $product->write();
        $product->publishSingle();

        $item = $product->createItem(1);
        $item->OrderID = $order->ID;
        if ($personalisation) {
            $item->PersonalisationData = (string) json_encode($personalisation);
            $item->PersonalisationHash = substr(md5((string) $item->PersonalisationData), 0, 16);
        }
        $item->write();

        return $item;
    }
}
