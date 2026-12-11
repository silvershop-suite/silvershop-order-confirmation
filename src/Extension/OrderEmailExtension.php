<?php

declare(strict_types=1);

namespace SilverShop\OrderConfirmation\Extension;

use SilverShop\Checkout\OrderProcessor;
use SilverShop\Model\Order;
use SilverShop\OrderConfirmation\Email\ConfirmationEmails;
use SilverShop\OrderConfirmation\Email\ConfirmationQueue;
use SilverShop\OrderConfirmation\Email\CoreEmails;
use SilverShop\OrderConfirmation\Email\PaymentText;
use SilverStripe\Core\Extension;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\ReadonlyField;
use SilverStripe\ORM\FieldType\DBDatetime;

/**
 * Keeps on the {@see Order} what became of its confirmation email, and tells {@see ConfirmationQueue} when the order is
 * placed or paid. {@see PaymentEmailExtension} does that for a payment.
 *
 * @property ?string $ConfirmationSent when the confirmation was sent
 * @property ?string $ConfirmationClaimed when a process started to send it
 * @property bool $ConfirmationFailed it was tried, but not sent
 * @property bool $ConfirmationOpen it said that something is still to pay; off again when the customer knows it arrived
 * @extends Extension<Order&static>
 */
class OrderEmailExtension extends Extension
{
    /** The customer has the confirmation. */
    public const SENT = 'sent';

    /** It is being sent right now. */
    public const SENDING = 'sending';

    /** It follows when the payment is confirmed. */
    public const LATER = 'later';

    /** There is nothing to say about an email. */
    public const NONE = 'none';

    /** Longer than this, and the process that was sending it must have died. */
    private const SENDING_MINUTES = 5;

    private static array $db = [
        'ConfirmationSent' => 'Datetime',
        'ConfirmationClaimed' => 'Datetime',
        'ConfirmationFailed' => 'Boolean',
        'ConfirmationOpen' => 'Boolean',
    ];

    private static array $casting = [
        'PaymentText' => 'Text',
    ];

    public function onPlaceOrder(): void
    {
        if (ConfirmationEmails::isEnabled()) {
            CoreEmails::hold($this->getOwner());
            ConfirmationQueue::singleton()->add((int) $this->getOwner()->ID);
        }
    }

    /**
     * Core calls this just before it sends its receipt.
     */
    public function onStatusChange(mixed $from, mixed $to): void
    {
        if ($to === 'Paid' && ConfirmationEmails::isEnabled()) {
            CoreEmails::hold($this->getOwner());
        }
    }

    public function onPaid(): void
    {
        if (ConfirmationEmails::isEnabled()) {
            ConfirmationQueue::singleton()->add((int) $this->getOwner()->ID);
        }
    }

    /**
     * What the thank-you page can say about the confirmation email, and be right: one of the constants above. Also when
     * the emails are left to core.
     */
    public function ConfirmationEmailState(): string
    {
        $order = $this->getOwner();
        $isOurs = ConfirmationEmails::isEnabled();
        if (trim((string) $order->getLatestEmail()) === '') {
            return self::NONE;
        }
        // First, because an earlier email doesn't change that: it said that something was still to pay.
        if ($this->isPending() && $this->isEmailedWhenPaid($isOurs)) {
            return self::LATER;
        }
        // Core sends a confirmation when the order is placed, if that is on, and keeps no record of it.
        if (
            $order->getField('ConfirmationSent')
            || $order->getField('ReceiptSent')
            || (!$isOurs && OrderProcessor::config()->get('send_confirmation'))
        ) {
            return self::SENT;
        }

        return $this->isBeingSent() ? self::SENDING : self::NONE;
    }

    /**
     * Whether this module sends the confirmation, when the order is certain.
     */
    public function HasConfirmationEmail(): bool
    {
        return ConfirmationEmails::isEnabled();
    }

    /**
     * How to pay an order that is still to pay: the shop's own text for the payment method, see {@see PaymentText}.
     */
    public function PaymentText(): string
    {
        return PaymentText::for_order($this->getOwner());
    }

    public function updateCMSFields(FieldList $fields): void
    {
        $order = $this->getOwner();
        if (!ConfirmationEmails::isEnabled() || !$order->isInDB() || $order->IsCart()) {
            return;
        }

        $fields->insertAfter('Status', ReadonlyField::create(
            'ConfirmationEmailInfo',
            _t(self::class . '.Title', 'Confirmation email'),
            $this->describe()
        ));
    }

    private function isPending(): bool
    {
        $order = $this->getOwner();

        return !$order->IsPaid() && $order->hasMethod('HasPendingPayments') && $order->HasPendingPayments();
    }

    /**
     * Whether the customer gets an email when the payment comes in: the confirmation, "payment received" after a
     * confirmation with something still to pay, or core's receipt.
     */
    private function isEmailedWhenPaid(bool $isOurs): bool
    {
        $order = $this->getOwner();
        if ($order->getField('ReceiptSent')) {
            return false;
        }
        if (!$isOurs) {
            return (bool) $order->config()->get('send_receipt');
        }

        return !$order->getField('ConfirmationSent')
            || ($order->getField('ConfirmationOpen') && ConfirmationEmails::config()->get('payment_received'));
    }

    private function describe(): string
    {
        $order = $this->getOwner();
        $sent = (string) ($order->getField('ConfirmationSent') ?: $order->getField('ReceiptSent'));
        $texts = [match (true) {
            $sent !== '' => _t(self::class . '.Sent', 'Sent on {date}', ['date' => $this->nice($sent)]),
            $this->isBeingSent() => _t(self::class . '.Sending', 'Being sent'),
            (string) $order->getField('ConfirmationClaimed') !== '' => _t(
                self::class . '.Failed',
                'Not sent: something went wrong. The details are in the log.'
            ),
            default => _t(self::class . '.NotSent', 'Not sent: the order is not paid or arranged yet'),
        }];
        if ($order->getField('ConfirmationSent') && $order->IsPaid()) {
            if ($order->getField('ConfirmationOpen')) {
                $texts[] = _t(self::class . '.PaymentNotSent', '"Payment received" not sent');
            } elseif ((string) $order->getField('ReceiptSent') > $sent) {
                $texts[] = _t(
                    self::class . '.PaymentSent',
                    '"Payment received" sent on {date}',
                    ['date' => $this->nice((string) $order->getField('ReceiptSent'))]
                );
            }
        }

        return implode('. ', $texts);
    }

    private function isBeingSent(): bool
    {
        $order = $this->getOwner();
        $claimed = (string) $order->getField('ConfirmationClaimed');

        return $claimed !== '' && !$order->getField('ConfirmationSent') && !$order->getField('ConfirmationFailed')
            && strtotime($claimed) > DBDatetime::now()->getTimestamp() - self::SENDING_MINUTES * 60;
    }

    private function nice(string $date): string
    {
        $field = DBDatetime::create();
        $field->setValue($date);

        return (string) $field->Nice();
    }
}
