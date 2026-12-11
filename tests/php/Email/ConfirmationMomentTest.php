<?php

declare(strict_types=1);

namespace SilverShop\OrderConfirmation\Tests\Email;

use PHPUnit\Framework\Attributes\DataProvider;
use SilverShop\Checkout\OrderProcessor;
use SilverShop\Model\Order;
use SilverShop\Page\Product;
use SilverStripe\Core\Config\Config;

/**
 * One confirmation per order, at the moment the order is certain. Every case runs with the order placed before the
 * payment (this module's default) and after it, and with core's own emails on and off: the customer gets the same.
 */
class ConfirmationMomentTest extends EmailFlowTestCase
{
    private const PAID = 'receipt > ' . self::CUSTOMER;

    private const CONFIRMED = 'confirmation > ' . self::CUSTOMER;

    private const RECEIVED = 'payment received > ' . self::CUSTOMER;

    /**
     * @return array<string, array{0: bool, 1: bool}>
     */
    public static function provideSettings(): array
    {
        return [
            'placed before the payment, core emails on' => [true, true],
            'placed before the payment, core emails off' => [true, false],
            'placed after the payment, core emails on' => [false, true],
            'placed after the payment, core emails off' => [false, false],
        ];
    }

    private function set(bool $isPlacedFirst, bool $hasCoreEmails): void
    {
        Config::modify()->set(Order::class, 'place_before_payment', $isPlacedFirst);
        Config::modify()->set(Order::class, 'send_receipt', $hasCoreEmails);
        Config::modify()->set(OrderProcessor::class, 'send_confirmation', $hasCoreEmails);
    }

    #[DataProvider('provideSettings')]
    public function testACardThatIsPaidAtOnce(bool $isPlacedFirst, bool $hasCoreEmails): void
    {
        $this->set($isPlacedFirst, $hasCoreEmails);
        $order = $this->order('Dummy');

        $this->assertSame('Paid', $order->Status);
        $this->assertSent(self::PAID);
        $this->assertNotEmpty($order->ConfirmationSent);
        $this->assertNotEmpty($order->ReceiptSent, "it is core's receipt too");
        $this->assertFalse((bool) $order->ConfirmationOpen);
    }

    #[DataProvider('provideSettings')]
    public function testACardThatIsRefusedAndThenPaid(bool $isPlacedFirst, bool $hasCoreEmails): void
    {
        $this->set($isPlacedFirst, $hasCoreEmails);
        $order = $this->order('Dummy', self::REFUSED_CARD);

        $this->assertNotSame('Paid', $order->Status);
        $this->assertSent();
        $this->assertNull($order->ConfirmationSent);

        if ($isPlacedFirst) {
            $this->payAgain($order, 'Dummy', self::REFUSED_CARD);
            $this->assertSent();
            $this->payAgain($order, 'Dummy');
        } else {
            $this->order('Dummy');
        }

        $this->assertSame('Paid', $this->reload($order)->Status);
        $this->assertSent(self::PAID);
    }

    #[DataProvider('provideSettings')]
    public function testPaidAtTheProviderReturnFirst(bool $isPlacedFirst, bool $hasCoreEmails): void
    {
        $this->set($isPlacedFirst, $hasCoreEmails);
        $order = $this->order('Provider');
        $this->assertSent();

        $this->returnFromProvider($order, 'paid');
        $this->assertSame('Paid', $this->reload($order)->Status);
        $this->assertSent(self::PAID);

        $this->messageFromProvider($order);
        $this->messageFromProvider($order);
        $this->returnFromProvider($order);
        $this->assertSent(self::PAID);
    }

    #[DataProvider('provideSettings')]
    public function testPaidAtTheProviderMessageFirst(bool $isPlacedFirst, bool $hasCoreEmails): void
    {
        $this->set($isPlacedFirst, $hasCoreEmails);
        $order = $this->order('Provider');

        $this->messageFromProvider($order, 'paid');
        $this->assertSame('Paid', $this->reload($order)->Status);
        $this->assertSent(self::PAID);

        $this->returnFromProvider($order);
        $this->messageFromProvider($order);
        $this->assertSent(self::PAID);
    }

    /**
     * The customer is back before the bank has confirmed it.
     */
    #[DataProvider('provideSettings')]
    public function testPendingUntilTheMessage(bool $isPlacedFirst, bool $hasCoreEmails): void
    {
        $this->set($isPlacedFirst, $hasCoreEmails);
        $order = $this->order('ProviderAsync');
        $this->returnFromProvider($order, 'open');

        $this->assertSame('Unpaid', $this->reload($order)->Status, 'the order is placed');
        $this->assertSame('PendingPurchase', $this->lastPayment($order)->Status);
        $this->assertSent();

        $this->messageFromProvider($order);
        $this->assertSent();

        $this->messageFromProvider($order, 'paid');
        $this->assertSent(self::PAID);
        $this->messageFromProvider($order);
        $this->assertSent(self::PAID);
    }

    /**
     * @return array<string, array{0: bool, 1: bool, 2: string}>
     */
    public static function provideFailures(): array
    {
        $cases = [];
        foreach (self::provideSettings() as $name => $settings) {
            foreach (['canceled', 'expired', 'failed'] as $status) {
                $cases[$status . ', ' . $name] = [...$settings, $status];
            }
        }

        return $cases;
    }

    #[DataProvider('provideFailures')]
    public function testStoppedOrFailedAtTheProvider(bool $isPlacedFirst, bool $hasCoreEmails, string $status): void
    {
        $this->set($isPlacedFirst, $hasCoreEmails);
        $order = $this->order('Provider');
        $this->returnFromProvider($order, $status);
        $this->messageFromProvider($order);

        $this->assertNotSame('Paid', $this->reload($order)->Status);
        $this->assertSent();

        if ($isPlacedFirst) {
            $this->payAgain($order, 'Provider');
            $this->assertSent();
            $this->messageFromProvider($order, 'paid');
            $this->assertSame('Paid', $this->reload($order)->Status);
            $this->assertSent(self::PAID);
        }
    }

    /**
     * The provider sends the customer to the cancel address.
     */
    #[DataProvider('provideSettings')]
    public function testCancelledAtTheProvider(bool $isPlacedFirst, bool $hasCoreEmails): void
    {
        $this->set($isPlacedFirst, $hasCoreEmails);
        $order = $this->order('Provider');
        $this->get('paymentendpoint/' . $this->lastPayment($order)->Identifier . '/cancel');

        $this->assertSame('Void', $this->lastPayment($order)->Status);
        $this->assertSent();
    }

    /**
     * Two payments for one order: the customer tried again, and the first one came through after all.
     */
    public function testPaidTwice(): void
    {
        $order = $this->order('Provider');
        $first = $this->lastPayment($order);
        $this->payAgain($order, 'Provider');
        $this->messageFromProvider($order, 'paid');
        $this->assertSent(self::PAID);

        $this->get('paymentendpoint/' . $first->Identifier . '/notify');
        $this->assertSame('Captured', $first::get()->byID($first->ID)->Status);
        $this->assertSent(self::PAID);
    }

    /**
     * Pay later: the amount is reserved, and charged when the shop sends the order. That is no news for the customer.
     */
    #[DataProvider('provideSettings')]
    public function testReservedAndChargedLater(bool $isPlacedFirst, bool $hasCoreEmails): void
    {
        $this->set($isPlacedFirst, $hasCoreEmails);
        $order = $this->order('PayLater');
        $this->assertSent();

        $this->returnFromProvider($order, 'authorized');
        $this->messageFromProvider($order);
        $this->assertSame('Authorized', $this->lastPayment($order)->Status);
        $this->assertSent(self::CONFIRMED);
        $this->assertFalse((bool) $this->reload($order)->ConfirmationOpen, 'the customer has nothing left to do');

        $this->capture($order);
        $this->assertSame('Paid', $this->reload($order)->Status);
        $this->assertSent(self::CONFIRMED);
    }

    /**
     * Bank transfer, on account, pay at pick-up.
     */
    #[DataProvider('provideSettings')]
    public function testToPayLaterAndCollectedByTheShop(bool $isPlacedFirst, bool $hasCoreEmails): void
    {
        $this->set($isPlacedFirst, $hasCoreEmails);
        $order = $this->order('BankTransfer');

        $this->assertSame('Unpaid', $order->Status);
        $this->assertSent(self::CONFIRMED);
        $this->assertNotEmpty($order->ConfirmationSent);
        $this->assertNull($order->ReceiptSent);
        $this->assertTrue((bool) $order->ConfirmationOpen);
        $this->assertMatchesRegularExpression(
            '/Total outstanding: \$10\.00/',
            (string) $this->lastEmail()->getTextBody(),
            'it says what is still to pay'
        );

        $this->capture($order);
        $this->assertSame('Paid', $this->reload($order)->Status);
        $this->assertSent(self::CONFIRMED, self::RECEIVED);
        $this->assertNotEmpty($this->reload($order)->ReceiptSent);
    }

    #[DataProvider('provideSettings')]
    public function testToPayLaterAndMarkedAsPaid(bool $isPlacedFirst, bool $hasCoreEmails): void
    {
        $this->set($isPlacedFirst, $hasCoreEmails);
        $order = $this->order('Manual');
        $this->assertSent(self::CONFIRMED);

        $this->setStatus($order, 'Processing');
        $this->assertSent(self::CONFIRMED);
        $this->setStatus($order, 'Paid');
        $this->assertSent(self::CONFIRMED, self::RECEIVED);

        $this->setStatus($order, 'Sent');
        $this->setStatus($order, 'Paid');
        $this->setStatus($order, 'Complete');
        $this->assertSent(self::CONFIRMED, self::RECEIVED);
    }

    /**
     * Chose to pay later, and paid online after all.
     */
    public function testToPayLaterAndPaidOnline(): void
    {
        $order = $this->order('BankTransfer');
        $this->payAgain($order, 'Dummy');

        $this->assertSame('Paid', $this->reload($order)->Status);
        $this->assertSent(self::CONFIRMED, self::RECEIVED);
    }

    public function testTheShortEmailCanBeOff(): void
    {
        Config::modify()->set('SilverShop\\OrderConfirmation\\Email\\ConfirmationEmails', 'payment_received', false);
        $order = $this->order('BankTransfer');
        $this->capture($order);

        $this->assertSent(self::CONFIRMED);
    }

    #[DataProvider('provideSettings')]
    public function testAFreeOrder(bool $isPlacedFirst, bool $hasCoreEmails): void
    {
        $this->set($isPlacedFirst, $hasCoreEmails);
        $this->makeProductFree();
        $order = $this->order('BankTransfer');

        $this->assertSame('Paid', $order->Status);
        $this->assertSame(0, $order->Payments()->count());
        $this->assertSent(self::PAID);
    }

    public function testACancelledOrderIsNotConfirmed(): void
    {
        $order = $this->order('Provider');
        $this->setStatus($order, 'AdminCancelled');
        $payment = $this->lastPayment($order);
        $payment->Status = 'Authorized';
        $payment->write();
        $this->endOfRequest();

        $this->assertSent();
    }

    /**
     * Orders from before the setting was on.
     */
    public function testAnOrderThatCoreConfirmedIsLeftAlone(): void
    {
        $emails = 'SilverShop\\OrderConfirmation\\Email\\ConfirmationEmails';
        Config::modify()->set($emails, 'enabled', false);
        $order = $this->order('Dummy');
        $this->assertSent(self::PAID);
        $this->assertNull($order->ConfirmationSent);
        $this->assertNull($order->ConfirmationClaimed);

        Config::modify()->set($emails, 'enabled', true);
        $this->setStatus($order, 'Processing');
        $this->setStatus($order, 'Paid');
        $this->returnFromProvider($order);
        $this->assertSent(self::PAID);
    }

    public function testARefundIsNoConfirmation(): void
    {
        Config::modify()->set('SilverShop\\OrderConfirmation\\Email\\ConfirmationEmails', 'enabled', false);
        Config::modify()->set(Order::class, 'send_receipt', false);
        $order = $this->order('Dummy');
        Config::modify()->set('SilverShop\\OrderConfirmation\\Email\\ConfirmationEmails', 'enabled', true);

        // Part of it is paid back: omnipay puts the payment back to captured, with a lower amount.
        $payment = $this->lastPayment($order);
        $payment->Status = 'PendingRefund';
        $payment->write();
        $payment->Status = 'Captured';
        $payment->write();
        $this->endOfRequest();

        $this->assertSent();
    }

    private function makeProductFree(): void
    {
        Config::modify()->set(Order::class, 'allow_zero_order_total', true);
        Config::modify()->set(Product::class, 'allow_zero_price', true);
        $product = Product::get()->first();
        $product->BasePrice = 0;
        $product->write();
        $product->publishSingle();
    }
}
