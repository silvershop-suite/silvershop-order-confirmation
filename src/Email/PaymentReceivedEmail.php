<?php

declare(strict_types=1);

namespace SilverShop\OrderConfirmation\Email;

use SilverShop\Extension\ShopConfigExtension;
use SilverShop\Model\Order;
use SilverShop\Page\CheckoutPage;
use SilverStripe\Control\Director;
use SilverStripe\Control\Email\Email;
use SilverStripe\Core\Config\Configurable;

/**
 * The short second email, when the money arrives for an order that was confirmed as still to pay: the order number, the
 * amount and a link to the order. Not the whole confirmation again.
 *
 * It uses core's shared email header and footer, so it looks like the other emails of the shop. Two headers let
 * silvershop-suite/notification-log keep a record of it.
 */
class PaymentReceivedEmail
{
    use Configurable;

    public const NOTIFICATION_KEY = 'order.payment_received';

    /** The plain text has the same name with "Plain" after it. */
    private static string $template = 'SilverShop/OrderConfirmation/Email/PaymentReceivedEmail';

    public static function create_for(Order $order): Email
    {
        $template = (string) self::config()->get('template');
        $shop = Email::config()->get('admin_email');
        $email = Email::create()
            ->setHTMLTemplate($template)
            ->setPlainTemplate($template . 'Plain')
            ->setFrom(ShopConfigExtension::config()->get('email_from') ?: $shop ?: 'no-reply@' . self::host())
            ->setTo((string) $order->getLatestEmail())
            ->setSubject(_t(
                self::class . '.Subject',
                'Payment received for order #{OrderNo}',
                ['OrderNo' => (string) $order->Reference]
            ));
        if ($shop && CoreEmails::isReceiptCopied()) {
            $email->setBCC($shop);
        }

        $email->setData([
            'Order' => $order,
            // Also without a checkout page the order has a link, but nobody can open it.
            'OrderLink' => $order->hasMethod('ConfirmationLink') && CheckoutPage::get()->exists()
                ? Director::absoluteURL((string) $order->ConfirmationLink())
                : '',
            'BaseURL' => Director::absoluteBaseURL(),
        ]);

        $headers = $email->getHeaders();
        $headers->addTextHeader('X-SilverShop-Order-ID', (string) (int) $order->ID);
        $headers->addTextHeader('X-SilverShop-Notification-Key', self::NOTIFICATION_KEY);

        return $email;
    }

    private static function host(): string
    {
        $host = parse_url((string) Director::absoluteBaseURL(), PHP_URL_HOST);

        return is_string($host) && $host !== '' ? $host : 'localhost';
    }
}
