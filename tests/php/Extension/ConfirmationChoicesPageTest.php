<?php

declare(strict_types=1);

namespace SilverShop\OrderConfirmation\Tests\Extension;

use SilverShop\Model\Order;
use SilverShop\Model\OrderItem;
use SilverShop\OrderConfirmation\Tests\Stub\GiftOrderStub;
use SilverShop\OrderConfirmation\Tests\Stub\PersonalisedItemStub;
use SilverShop\OrderConfirmation\Tests\Stub\ScheduledOrderStub;
use SilverShop\Page\CheckoutPage;
use SilverShop\Page\Product;
use SilverStripe\Dev\FunctionalTest;
use SilverStripe\View\SSViewer;

/**
 * Renders the confirmation and failed-payment pages for an order with a delivery window, gift options and an
 * engraved line. The optional modules' order API and include templates are stubbed (none is installed here);
 * tests/php/themes/page provides the main Page template the clean room lacks.
 */
class ConfirmationChoicesPageTest extends FunctionalTest
{
    public const PAGE_THEME = 'silvershop-suite/order-confirmation:/tests/php/themes/page';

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
        SSViewer::set_themes([OrderChoicesTest::MODULES_THEME, self::PAGE_THEME, SSViewer::DEFAULT_THEME]);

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

    public function testConfirmationShowsTheCheckoutChoices(): void
    {
        $order = $this->makeOrder('Paid', [
            'StubWindow' => 'Thursday 10 December 2026 · 10:00–12:00',
            'IsGift' => true,
            'GiftTo' => 'Sam',
            'GiftMessage' => 'Happy birthday!',
        ]);

        $body = $this->getBody('complete', $order);

        $this->assertStringContainsString('class="order-confirmation__window"', $body);
        $this->assertStringContainsString('Chosen delivery time', $body);
        $this->assertStringContainsString('<strong>Thursday 10 December 2026 · 10:00–12:00</strong>', $body);
        $this->assertStringContainsString('class="order-confirmation__gift"', $body);
        $this->assertStringContainsString('To: Sam', $body);
        $this->assertStringContainsString('Happy birthday!', $body);
        $this->assertStringContainsString('class="order-confirmation__personalisation"', $body);
        $this->assertMatchesRegularExpression(
            '#order-confirmation__personalised-title">Ring</span>\s*<dl class="personalisation-summary">#',
            $body
        );
        $this->assertStringContainsString('Engraving', $body);
        $this->assertStringContainsString('A &amp; B', $body, 'The engraving text is escaped');
        $this->assertStringNotContainsString('order-confirmation__personalised-title">Mug', $body);

        // Delivery window first, then the addresses, then the gift: all inside the Delivery section.
        $delivery = (string) strstr($body, 'class="order-confirmation__delivery"');
        $this->assertLessThan(strpos($delivery, 'silvershop-receipt--addresses'), strpos($delivery, '__window'));
        $this->assertGreaterThan(strpos($delivery, 'silvershop-receipt--addresses'), strpos($delivery, '__gift'));
        $this->assertLessThan(strpos($delivery, 'order-confirmation__payment'), strpos($delivery, '__gift'));
    }

    public function testAsSoonAsPossibleAndPickupWording(): void
    {
        $order = $this->makeOrder('Paid', ['StubWindow' => 'As soon as possible', 'StubPickup' => true]);

        $body = $this->getBody('complete', $order);

        $this->assertStringContainsString('Chosen pick-up time', $body);
        $this->assertStringContainsString('<strong>As soon as possible</strong>', $body);
        $this->assertStringNotContainsString('Chosen delivery time', $body);
    }

    public function testNothingExtraWhenNothingWasChosen(): void
    {
        $order = $this->makeOrder('Paid', [], false);

        $body = $this->getBody('complete', $order);

        $this->assertStringContainsString('order-confirmation--success', $body);
        $this->assertStringNotContainsString('order-confirmation__window', $body);
        $this->assertStringNotContainsString('order-confirmation__gift', $body);
        $this->assertStringNotContainsString('order-confirmation__personalisation', $body);
    }

    public function testFailedPaymentShowsTheEngravingButNotTheDelivery(): void
    {
        $order = $this->makeOrder('Unpaid', [
            'StubWindow' => 'Thursday 10 December 2026 · 10:00–12:00',
            'IsGift' => true,
            'GiftMessage' => 'Happy birthday!',
        ]);

        // The unified page in its failed state, and the failed / retry page.
        foreach (['complete', 'failed'] as $action) {
            $body = $this->getBody($action, $order);

            $this->assertStringContainsString('class="order-confirmation__personalisation"', $body, $action);
            $this->assertStringContainsString('A &amp; B', $body, $action);
            $this->assertStringNotContainsString('order-confirmation__window', $body, $action);
            $this->assertStringNotContainsString('order-confirmation__gift', $body, $action);
        }
    }

    public function testPageStillRendersWithoutTheModuleIncludes(): void
    {
        // The order carries the data, but the gift-wrap and personalisation includes are not there.
        SSViewer::set_themes([self::PAGE_THEME, SSViewer::DEFAULT_THEME]);
        $order = $this->makeOrder('Paid', [
            'StubWindow' => 'Thursday 10 December 2026 · 10:00–12:00',
            'IsGift' => true,
            'GiftMessage' => 'Happy birthday!',
        ]);

        $body = $this->getBody('complete', $order);

        $this->assertStringContainsString('class="order-confirmation__window"', $body);
        $this->assertStringNotContainsString('order-confirmation__gift', $body);
        $this->assertStringNotContainsString('order-confirmation__personalisation', $body);
    }

    private function getBody(string $action, Order $order): string
    {
        $response = $this->get('checkout/' . $action . '/' . $order->ID . '?t=' . $order->GuestToken);
        $this->assertSame(200, $response->getStatusCode(), $action . ' page renders');

        return (string) $response->getBody();
    }

    /**
     * An order with a plain line and an engraved line (unless $withLines is false).
     *
     * @param array<string, mixed> $fields
     */
    private function makeOrder(string $status, array $fields = [], bool $withLines = true): Order
    {
        $order = Order::create();
        $order->Status = $status;
        $order->update($fields);
        $order->write();

        if ($withLines) {
            $this->addLine($order, 'Mug');
            $this->addLine($order, 'Ring', [['label' => 'Engraving', 'value' => 'A & B']]);
        }

        return $order;
    }

    /**
     * @param array<int, array<string, string>> $personalisation
     */
    private function addLine(Order $order, string $title, array $personalisation = []): void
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
    }
}
