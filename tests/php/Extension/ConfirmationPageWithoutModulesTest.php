<?php

declare(strict_types=1);

namespace SilverShop\OrderConfirmation\Tests\Extension;

use SilverShop\Model\Order;
use SilverShop\Page\CheckoutPage;
use SilverShop\Page\Product;
use SilverStripe\Dev\FunctionalTest;
use SilverStripe\View\SSViewer;

/**
 * The confirmation pages without delivery-scheduling, gift-wrap or personalisation: the Order has none of their
 * methods, so the choice blocks stay off and the pages render as before (even when a theme ships the includes).
 */
class ConfirmationPageWithoutModulesTest extends FunctionalTest
{
    protected $usesDatabase = true;

    /** @var string[] */
    private array $themes = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->themes = SSViewer::get_themes();
        SSViewer::set_themes([
            OrderChoicesTest::MODULES_THEME,
            ConfirmationChoicesPageTest::PAGE_THEME,
            SSViewer::DEFAULT_THEME,
        ]);

        $checkout = CheckoutPage::get()->filter('URLSegment', 'checkout')->first();
        if (!$checkout) {
            $checkout = CheckoutPage::create();
            $checkout->Title = 'Checkout';
            $checkout->URLSegment = 'checkout';
            $checkout->write();
        }
        $checkout->publishSingle();
    }

    protected function tearDown(): void
    {
        SSViewer::set_themes($this->themes);
        parent::tearDown();
    }

    public function testOrderHasNoChoices(): void
    {
        $order = $this->makeOrder('Paid');

        $this->assertSame('', $order->ConfirmationDeliveryWindow());
        $this->assertFalse($order->ConfirmationIsPickup());
        $this->assertFalse($order->ConfirmationHasGift());
        $this->assertCount(0, $order->ConfirmationPersonalisedLines());
    }

    public function testPagesRenderWithoutTheChoiceBlocks(): void
    {
        foreach (['complete' => 'Paid', 'failed' => 'Unpaid'] as $action => $status) {
            $order = $this->makeOrder($status);

            $response = $this->get('checkout/' . $action . '/' . $order->ID . '?t=' . $order->GuestToken);
            $body = (string) $response->getBody();

            $this->assertSame(200, $response->getStatusCode(), $action);
            $this->assertStringContainsString('Ring', $body, $action);
            $this->assertStringNotContainsString('order-confirmation__window', $body, $action);
            $this->assertStringNotContainsString('order-confirmation__gift', $body, $action);
            $this->assertStringNotContainsString('order-confirmation__personalisation', $body, $action);
        }
    }

    private function makeOrder(string $status): Order
    {
        $order = Order::create();
        $order->Status = $status;
        $order->write();

        $product = Product::create();
        $product->Title = 'Ring';
        $product->BasePrice = 25;
        $product->write();
        $product->publishSingle();

        $item = $product->createItem(1);
        $item->OrderID = $order->ID;
        $item->write();

        return $order;
    }
}
