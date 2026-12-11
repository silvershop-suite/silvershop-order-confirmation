<?php

declare(strict_types=1);

namespace SilverShop\OrderConfirmation\Email;

use SilverShop\Model\Order;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Omnipay\GatewayInfo;
use SilverStripe\Omnipay\Model\Payment;

/**
 * What the customer has to do to pay, per payment method that is settled outside the shop (omnipay's manual methods):
 * the account number, the term, or that paying is possible at pick-up. Empty by default.
 *
 * <code>
 * SilverShop\OrderConfirmation\Email\PaymentText:
 *   texts:
 *     BankTransfer: 'Transfer {amount} to NL00 BANK 0123 4567 89 within 14 days, with order number {number}.'
 * </code>
 *
 * A shop with more languages translates it in its own lang files, under the name of the method:
 * `SilverShop\OrderConfirmation\Email\PaymentText: BankTransfer: '...'`.
 */
final class PaymentText
{
    use Configurable;

    /**
     * Payment method (the name in omnipay's `allowed_gateways`) => text, with {amount} and {number}.
     *
     * @var array<string, string>
     */
    private static array $texts = [];

    /**
     * The text for an order that is still to pay this way, otherwise empty.
     */
    public static function for_order(Order $order): string
    {
        $texts = array_filter((array) self::config()->get('texts'));
        if ($texts === [] || $order->IsPaid() || $order->TotalOutstanding(true) <= 0) {
            return '';
        }

        $payment = $order->Payments()
            ->filter('Status', 'Authorized')
            ->sort(['Created' => 'DESC', 'ID' => 'DESC'])
            ->first();
        $method = $payment instanceof Payment ? (string) $payment->Gateway : '';
        if (!isset($texts[$method]) || !GatewayInfo::isManual($method)) {
            return '';
        }

        return _t(self::class . '.' . $method, (string) $texts[$method], [
            'amount' => (string) $order->obj('TotalOutstanding')->Nice(),
            'number' => (string) $order->Reference,
        ]);
    }
}
