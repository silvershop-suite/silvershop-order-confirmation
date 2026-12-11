<?php

declare(strict_types=1);

namespace SilverShop\OrderConfirmation\Email;

use SilverShop\Checkout\OrderEmailNotifier;
use SilverShop\Checkout\OrderProcessor;
use SilverShop\Model\Order;
use SilverStripe\Config\Collections\MutableConfigCollectionInterface;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Config\Configurable;

/**
 * Keeps core from sending its own emails about a new or paid order while {@see ConfirmationEmails} is on. Core reads
 * its settings right after the hooks it calls, so switching them off there, for the rest of the request, is enough. It
 * works the same for a shop that has them on and for one that doesn't.
 */
final class CoreEmails
{
    use Configurable;

    /**
     * Not a setting: what the shop has for `OrderProcessor.send_admin_notification`, once that is switched off for this
     * request. Kept next to it in the configuration, so both always come and go together.
     */
    private static ?bool $shop_notification = null;

    /**
     * Call it in core's hooks `onPlaceOrder` and `onStatusChange`.
     */
    public static function hold(Order $order): void
    {
        $isNotified = self::isShopNotified();
        $config = Config::modify();
        $config->set(self::class, 'shop_notification', $isNotified);
        // A site can have its own class with its own values.
        foreach (array_unique([OrderProcessor::class, get_class(OrderProcessor::create($order))]) as $class) {
            $config->set($class, 'send_confirmation', false);
            $config->set($class, 'send_admin_notification', false);
        }
        foreach (array_unique([Order::class, get_class($order)]) as $class) {
            $config->set($class, 'send_receipt', false);
        }
    }

    /**
     * The shop wants core's email about a new order.
     */
    public static function isShopNotified(): bool
    {
        return (bool) (self::config()->get('shop_notification')
            ?? OrderProcessor::config()->get('send_admin_notification'));
    }

    /**
     * The shop wants a copy of the email that says an order is paid.
     */
    public static function isReceiptCopied(): bool
    {
        return (bool) OrderEmailNotifier::config()->get('bcc_receipt_to_admin');
    }

    /**
     * Send the confirmation with a copy to the shop, when it asked for one of core's confirmation or of its receipt.
     *
     * @template T
     * @param callable(): T $send
     * @return T
     */
    public static function withCopyToShop(callable $send): mixed
    {
        if (!self::isReceiptCopied() && !OrderEmailNotifier::config()->get('bcc_confirmation_to_admin')) {
            return $send();
        }

        return Config::withConfig(static function (MutableConfigCollectionInterface $config) use ($send): mixed {
            $config->set(OrderEmailNotifier::class, 'bcc_confirmation_to_admin', true);
            $config->set(OrderEmailNotifier::class, 'bcc_receipt_to_admin', true);

            return $send();
        });
    }
}
