<?php

declare(strict_types=1);

namespace SilverShop\OrderConfirmation\Extension;

use SilverShop\OrderConfirmation\Email\ConfirmationEmails;
use SilverShop\OrderConfirmation\Email\ConfirmationQueue;
use SilverStripe\Core\Extension;
use SilverStripe\Omnipay\Model\Payment;
use SilverStripe\ORM\DataObject;

/**
 * Tells {@see ConfirmationQueue} that a payment came in or was arranged. It watches the status instead of omnipay's
 * hooks `onAuthorized` and `onCaptured`: another module that fails in such a hook keeps the rest from being called.
 *
 * @extends Extension<Payment&static>
 */
class PaymentEmailExtension extends Extension
{
    /** Status => what it was before. A refund or a void that is refused also ends in one of these, but isn't news. */
    private const NEWS = [
        'Authorized' => ['', 'Created', 'PendingAuthorization'],
        'Captured' => ['', 'Created', 'PendingPurchase', 'PendingAuthorization', 'Authorized', 'PendingCapture'],
    ];

    public function onBeforeWrite(): void
    {
        $payment = $this->getOwner();
        $orderID = (int) $payment->getField('OrderID');
        $status = (string) $payment->getField('Status');
        if ($orderID === 0 || !isset(self::NEWS[$status]) || !ConfirmationEmails::isEnabled()) {
            return;
        }

        $changed = $payment->getChangedFields(['Status', 'OrderID'], DataObject::CHANGE_VALUE);
        $before = (string) ($changed['Status']['before'] ?? '');
        if (isset($changed['OrderID']) || (isset($changed['Status']) && in_array($before, self::NEWS[$status], true))) {
            ConfirmationQueue::singleton()->add($orderID);
        }
    }
}
