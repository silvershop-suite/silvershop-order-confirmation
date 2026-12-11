<?php

declare(strict_types=1);

namespace SilverShop\OrderConfirmation\Email;

use Psr\Log\LoggerInterface;
use SilverShop\Checkout\OrderEmailNotifier;
use SilverShop\Model\Order;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Extensible;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\Core\Injector\Injector;
use Throwable;

/**
 * One confirmation per order, at the moment the order is certain:
 *
 *  - paid online: when the payment has come in. Not while it is pending, and never when it failed or was stopped;
 *  - an amount that is reserved (pay later): when it is reserved;
 *  - bank transfer, on account, pay at pick-up (omnipay's manual methods): when ordered, with what is still to pay.
 *    When that money arrives, a short second email says so;
 *  - nothing to pay: when ordered.
 *
 * Off by default. With it on, core's own `OrderProcessor.send_confirmation` and `Order.send_receipt` do nothing,
 * whatever they are set to ({@see CoreEmails}), so the customer never gets the same news twice. The emails themselves
 * stay core's: Order_ReceiptEmail for an order that is paid, Order_ConfirmationEmail for the others.
 *
 * An email is sent at the end of the request, when everything is saved ({@see ConfirmationQueue}). Two processes that
 * learn about the same payment can't both send it ({@see ConfirmationClaim}). A problem with an email is logged and
 * shown at the order in the CMS, where it can be sent again; it never reaches the payment or the order.
 *
 * Extensions: `updateIsCertain(bool &$isCertain, Order $order)`.
 */
class ConfirmationEmails
{
    use Configurable;
    use Extensible;
    use Injectable;

    /**
     * Send one confirmation per order, when the order is certain.
     */
    private static bool $enabled = false;

    /**
     * Also send the short "payment received" when the money arrives for an order that was confirmed as still to pay.
     */
    private static bool $payment_received = true;

    /**
     * Statuses in which an order is never confirmed.
     *
     * @var string[]
     */
    private static array $unconfirmed_statuses = ['Cart', 'MemberCancelled', 'AdminCancelled'];

    public static function isEnabled(): bool
    {
        return (bool) static::config()->get('enabled');
    }

    /**
     * Send what this order should have by now and doesn't have yet. It looks at the order as it is saved, so it doesn't
     * matter what happened, in which order, or how often this is called.
     */
    public function handle(int $orderID): void
    {
        $order = $this->load($orderID);
        if (!$order || !$this->isCertain($order)) {
            return;
        }

        // With a receipt and no confirmation, core confirmed this order before this module did.
        if (!$order->getField('ConfirmationSent') && !$order->getField('ReceiptSent')) {
            $attempt = ConfirmationClaim::take($order);
            if ($attempt === null) {
                return;
            }
            $this->confirm($order);
            if ($attempt === ConfirmationClaim::FIRST) {
                $this->notifyShop($order);
            }
            // The money can have arrived while the email was on its way.
            $order = $this->load($orderID);
        }

        if ($order && $this->isPaymentReceivedDue($order) && ConfirmationClaim::takePayment($order)) {
            $this->tellPaymentReceived($order);
        }
    }

    /**
     * The shop can count on this order: it is paid, or its payment is reserved or arranged.
     */
    public function isCertain(Order $order): bool
    {
        if (in_array((string) $order->Status, (array) static::config()->get('unconfirmed_statuses'), true)) {
            return false;
        }

        $isCertain = $order->IsPaid()
            || $order->Payments()->filter('Status', ['Authorized', 'Captured'])->exists();
        $this->extend('updateIsCertain', $isCertain, $order);

        return (bool) $isCertain;
    }

    /**
     * Send the confirmation now, also when it was sent before: for the shop, from the CMS.
     */
    public function resend(Order $order): bool
    {
        ConfirmationClaim::retake($order);

        return $this->confirm($order);
    }

    /**
     * The customer knows that something was still to pay, and it has been paid since.
     */
    public function isPaymentReceivedDue(Order $order): bool
    {
        return $order->IsPaid() && $order->getField('ConfirmationSent') && $order->getField('ConfirmationOpen')
            && static::config()->get('payment_received');
    }

    /**
     * Send "payment received" again after it failed: for the shop, from the CMS.
     */
    public function resendPaymentReceived(Order $order): bool
    {
        return $this->isPaymentReceivedDue($order) && ConfirmationClaim::takePayment($order)
            && $this->tellPaymentReceived($order);
    }

    protected function confirm(Order $order): bool
    {
        $isPaid = $order->IsPaid();
        $isOpen = !$isPaid && $order->TotalOutstanding(true) > 0;
        $isSent = $this->attempt(
            $order,
            'The confirmation',
            static function () use ($order, $isPaid): bool {
                $notifier = OrderEmailNotifier::create($order);

                // A copy for the shop: either of core's two settings is enough, as this email replaces both.
                return (bool) CoreEmails::withCopyToShop(
                    static fn (): bool|string => $isPaid ? $notifier->sendReceipt() : $notifier->sendConfirmation()
                );
            }
        );
        ConfirmationClaim::finish($order, $isSent, $isOpen, $isPaid);

        return $isSent;
    }

    protected function tellPaymentReceived(Order $order): bool
    {
        $isSent = $this->attempt(
            $order,
            '"Payment received"',
            static function () use ($order): bool {
                PaymentReceivedEmail::create_for($order)->send();

                return true;
            }
        );
        ConfirmationClaim::finishPayment($order, $isSent);

        return $isSent;
    }

    /**
     * Core's email to the shop about a new order, when the shop has that on.
     */
    protected function notifyShop(Order $order): void
    {
        if (CoreEmails::isShopNotified()) {
            $this->attempt(
                $order,
                "The shop's notification",
                static fn (): bool => (bool) OrderEmailNotifier::create($order)->sendAdminNotification(),
                false
            );
        }
    }

    /**
     * @param callable(): bool $send
     */
    private function attempt(Order $order, string $what, callable $send, bool $isToCustomer = true): bool
    {
        $reason = 'see the message before this one';
        if ($isToCustomer && trim((string) $order->getLatestEmail()) === '') {
            $reason = 'the order has no email address';
        } else {
            try {
                if (OrderContext::run($order, $send)) {
                    return true;
                }
            } catch (Throwable $throwable) {
                $reason = $throwable->getMessage();
            }
        }

        Injector::inst()->get(LoggerInterface::class)->error(sprintf(
            '%s of order %s (ID %d) was not sent: %s',
            $what,
            (string) $order->Reference,
            (int) $order->ID,
            $reason
        ));

        return false;
    }

    private function load(int $orderID): ?Order
    {
        $order = Order::get()->byID($orderID);

        return $order instanceof Order ? $order : null;
    }
}
