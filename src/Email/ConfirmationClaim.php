<?php

declare(strict_types=1);

namespace SilverShop\OrderConfirmation\Email;

use SilverShop\Model\Order;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\DB;
use SilverStripe\ORM\FieldType\DBDatetime;
use SilverStripe\ORM\Queries\SQLUpdate;

/**
 * Who sends an email of an order, and what came of it. The payment provider's message and the customer's return can
 * arrive at the same moment, in two processes. Each tries to claim the email with one UPDATE that only matches when
 * nobody has claimed it; the database lets one of them through.
 *
 * A process that dies while it is sending leaves its claim, so nothing is ever sent twice by itself. The order in the
 * CMS then says that the confirmation wasn't sent, and the shop decides.
 *
 * Only these columns are written, straight to the database: an order that is open somewhere else isn't touched.
 */
final class ConfirmationClaim
{
    /** Nobody tried to send it before. */
    public const FIRST = 'first';

    /** It was tried before, and failed. */
    public const AGAIN = 'again';

    /**
     * Claim the confirmation. Null when another process has it, or when it was sent.
     */
    public static function take(Order $order): ?string
    {
        $now = ['ConfirmationClaimed' => self::now(), 'ConfirmationFailed' => 0];
        if (self::update($order, $now, '"ConfirmationClaimed" IS NULL AND "ConfirmationSent" IS NULL') > 0) {
            return self::FIRST;
        }

        return self::update($order, $now, '"ConfirmationFailed" = 1 AND "ConfirmationSent" IS NULL') > 0
            ? self::AGAIN
            : null;
    }

    /**
     * Claim it whatever happened before: the shop asked for it.
     */
    public static function retake(Order $order): void
    {
        self::update($order, ['ConfirmationClaimed' => self::now(), 'ConfirmationFailed' => 0]);
    }

    /**
     * @param bool $isOpen The email said that something is still to pay
     * @param bool $isPaid The email said that the order is paid, so it is the receipt too
     */
    public static function finish(Order $order, bool $isSent, bool $isOpen, bool $isPaid): void
    {
        if (!$isSent) {
            // An earlier one that did arrive still counts.
            self::update($order, ['ConfirmationFailed' => 1], '"ConfirmationSent" IS NULL');

            return;
        }

        $values = ['ConfirmationSent' => self::now(), 'ConfirmationOpen' => (int) $isOpen];
        self::update($order, $isPaid ? $values + ['ReceiptSent' => self::now()] : $values);
    }

    /**
     * Claim "payment received", which is due once after a confirmation that said something was still to pay.
     */
    public static function takePayment(Order $order): bool
    {
        return self::update($order, ['ConfirmationOpen' => 0], '"ConfirmationOpen" = 1') > 0;
    }

    public static function finishPayment(Order $order, bool $isSent): void
    {
        self::update($order, $isSent ? ['ReceiptSent' => self::now()] : ['ConfirmationOpen' => 1]);
    }

    /**
     * @param array<string, mixed> $values
     */
    private static function update(Order $order, array $values, string $condition = ''): int
    {
        $table = DataObject::getSchema()->tableForField(Order::class, 'ConfirmationSent');
        $update = SQLUpdate::create('"' . $table . '"')->addWhere(['"ID"' => (int) $order->ID]);
        if ($condition !== '') {
            $update->addWhere($condition);
        }
        foreach ($values as $field => $value) {
            $update->assign('"' . $field . '"', $value);
        }
        $update->execute();

        return (int) DB::affected_rows();
    }

    private static function now(): string
    {
        return (string) DBDatetime::now()->Rfc2822();
    }
}
