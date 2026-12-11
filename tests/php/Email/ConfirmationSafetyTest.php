<?php

declare(strict_types=1);

namespace SilverShop\OrderConfirmation\Tests\Email;

use Psr\Log\LoggerInterface;
use SilverShop\Cart\ShoppingCart;
use SilverShop\Checkout\OrderProcessor;
use SilverShop\Model\Order;
use SilverShop\OrderConfirmation\Email\ConfirmationClaim;
use SilverShop\OrderConfirmation\Email\ConfirmationEmails;
use SilverShop\OrderConfirmation\Email\ConfirmationQueue;
use SilverShop\OrderConfirmation\Tests\Stub\FailingOrderStub;
use SilverShop\OrderConfirmation\Tests\Stub\LogStub;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\ORM\DB;

/**
 * Never two, never for an order that isn't saved, and never a reason to lose an order or a payment.
 */
class ConfirmationSafetyTest extends EmailFlowTestCase
{
    // Placing an order that fails is undone by core, which needs a transaction of its own.
    protected $usesTransactions = false;

    protected static $required_extensions = [
        Order::class => [FailingOrderStub::class],
    ];

    private LogStub $log;

    protected function setUp(): void
    {
        parent::setUp();
        FailingOrderStub::$isFailing = false;
        $this->log = new LogStub();
        Injector::inst()->registerService($this->log, LoggerInterface::class);
    }

    protected function tearDown(): void
    {
        FailingOrderStub::$isFailing = false;
        parent::tearDown();
    }

    public function testOnlyOneProcessGetsTheClaim(): void
    {
        $order = $this->order('Provider');
        $other = $this->reload($order);

        $this->assertSame(ConfirmationClaim::FIRST, ConfirmationClaim::take($order));
        $this->assertNull(ConfirmationClaim::take($other), 'the other one has an older copy of the order');
        $this->assertNull(ConfirmationClaim::take($order));

        ConfirmationClaim::finish($order, false, false, false);
        $this->assertSame(ConfirmationClaim::AGAIN, ConfirmationClaim::take($other));
        $this->assertNull(ConfirmationClaim::take($order));

        ConfirmationClaim::finish($other, true, true, false);
        $this->assertNull(ConfirmationClaim::take($order));
        $this->assertTrue(ConfirmationClaim::takePayment($order));
        $this->assertFalse(ConfirmationClaim::takePayment($other));
    }

    /**
     * A process that learns about the payment while another one is sending.
     */
    public function testNothingIsSentWhileAnotherProcessIsSending(): void
    {
        $order = $this->order('Provider');
        ConfirmationClaim::take($order);

        $this->messageFromProvider($order, 'paid');
        $this->assertSame('Paid', $this->reload($order)->Status);
        $this->assertSent();
        $this->assertSame('sending', $this->reload($order)->ConfirmationEmailState());
    }

    /**
     * The shop marks the order as paid in the seconds that the confirmation is on its way: the customer still hears it.
     */
    public function testPaidWhileTheConfirmationIsOnItsWay(): void
    {
        $this->mailbox->whileSending = function (): void {
            $this->mailbox->whileSending = null;
            $order = Order::get()->sort('ID', 'DESC')->first();
            $order->Status = 'Paid';
            $order->write();
        };
        $this->order('BankTransfer');

        $this->assertSent('confirmation > ' . self::CUSTOMER, 'payment received > ' . self::CUSTOMER);
    }

    /**
     * Another copy of the order, loaded before the email was sent, is saved after it.
     */
    public function testAnOlderCopyOfTheOrderDoesNotUndoIt(): void
    {
        $order = $this->order('Provider');
        $older = $this->reload($order);
        $this->messageFromProvider($order, 'paid');

        $older->Notes = 'Ring the bell';
        $older->write();

        $this->assertNotEmpty($this->reload($order)->ConfirmationSent);
        $this->assertNotEmpty($this->reload($order)->ConfirmationClaimed);
    }

    /**
     * Core undoes placing the order when another module fails. There must be no email about it.
     */
    public function testNoEmailForAnOrderThatIsNotSaved(): void
    {
        Config::modify()->set(OrderProcessor::class, 'send_confirmation', true);
        FailingOrderStub::$isFailing = true;
        $order = $this->order('BankTransfer');

        $this->assertSame('Cart', $order->Status);
        $this->assertSent();

        // The next request loads the cart again.
        FailingOrderStub::$isFailing = false;
        Injector::inst()->unregisterNamedObject(ShoppingCart::class);
        $order = $this->order('BankTransfer');
        $this->assertSame('Unpaid', $order->Status);
        $this->assertSent('confirmation > ' . self::CUSTOMER);
    }

    public function testAMailServerThatDoesNotAnswerStopsNothing(): void
    {
        $this->mailbox->isDown = true;
        Config::modify()->set(OrderProcessor::class, 'send_admin_notification', true);
        $order = $this->order('Dummy');

        $this->assertSame('Paid', $order->Status);
        $this->assertSame('Captured', $this->lastPayment($order)->Status);
        $this->assertSent();
        $this->assertNull($order->ConfirmationSent);
        $this->assertNull($order->ReceiptSent);
        $this->assertTrue((bool) $order->ConfirmationFailed);
        $this->assertSame(2, $this->mailbox->attempts, 'the customer and the shop, each once');
        $this->assertStringContainsString(
            'The confirmation of order ' . $order->Reference . ' (ID ' . $order->ID . ') was not sent',
            implode("\n", $this->log->errors)
        );
        $this->assertStringContainsString('"mail.example.com:25" timed out.', implode("\n", $this->log->errors));

        // Nothing happens by itself, also not when the provider repeats its message.
        $this->mailbox->isDown = false;
        $this->messageFromProvider($order);
        $this->assertSent();

        $this->assertTrue(ConfirmationEmails::singleton()->resend($order));
        $this->assertSent('receipt > ' . self::CUSTOMER);
        $this->assertNotEmpty($this->reload($order)->ConfirmationSent);
        $this->assertFalse((bool) $this->reload($order)->ConfirmationFailed);
    }

    /**
     * The confirmation of a bank transfer failed. When the money arrives, the customer gets the whole confirmation.
     */
    public function testAFailedConfirmationIsMadeUpForWhenTheMoneyArrives(): void
    {
        Config::modify()->set(OrderProcessor::class, 'send_admin_notification', true);
        $this->mailbox->whileSending = null;
        $this->mailbox->isDown = true;
        $order = $this->order('BankTransfer');
        $this->mailbox->isDown = false;
        $this->capture($order);

        $this->assertSent('receipt > ' . self::CUSTOMER);
        $this->assertFalse((bool) $this->reload($order)->ConfirmationOpen);
    }

    public function testPaymentReceivedThatFailsCanBeSentAgain(): void
    {
        $order = $this->order('BankTransfer');
        $this->mailbox->isDown = true;
        $this->capture($order);
        $this->mailbox->isDown = false;

        $order = $this->reload($order);
        $this->assertSame('Paid', $order->Status);
        $this->assertNull($order->ReceiptSent);
        $this->assertTrue(ConfirmationEmails::singleton()->isPaymentReceivedDue($order));
        $this->assertTrue(ConfirmationEmails::singleton()->resendPaymentReceived($order));
        $this->assertFalse(ConfirmationEmails::singleton()->resendPaymentReceived($this->reload($order)));
        $this->assertSent('confirmation > ' . self::CUSTOMER, 'payment received > ' . self::CUSTOMER);
    }

    public function testAnAddressThatDoesNotExistStopsNothing(): void
    {
        $order = $this->order('Provider');
        DB::prepared_query('UPDATE "SilverShop_Order" SET "Email" = ? WHERE "ID" = ?', ['no address', $order->ID]);
        $this->messageFromProvider($order, 'paid');

        $this->assertSame('Paid', $this->reload($order)->Status);
        $this->assertTrue((bool) $this->reload($order)->ConfirmationFailed);
        $this->assertNotEmpty($this->log->errors);
    }

    public function testAnOrderWithoutAnAddressStopsNothing(): void
    {
        $order = $this->order('Provider');
        DB::prepared_query('UPDATE "SilverShop_Order" SET "Email" = NULL WHERE "ID" = ?', [$order->ID]);
        $this->messageFromProvider($order, 'paid');

        $this->assertSent();
        $this->assertSame('Paid', $this->reload($order)->Status);
        $this->assertSame('none', $this->reload($order)->ConfirmationEmailState());
        $this->assertStringContainsString('the order has no email address', implode("\n", $this->log->errors));
    }

    /**
     * Without a request, the emails wait for the end of the script.
     */
    public function testInATask(): void
    {
        $order = $this->order('Provider');
        $payment = $this->lastPayment($order);
        $payment->Status = 'Captured';
        $payment->write();
        OrderProcessor::create($this->reload($order))->completePayment();
        $this->assertSent();

        ConfirmationQueue::singleton()->run();
        $this->assertSent('receipt > ' . self::CUSTOMER);
        ConfirmationQueue::singleton()->run();
        $this->assertSent('receipt > ' . self::CUSTOMER);
    }
}
