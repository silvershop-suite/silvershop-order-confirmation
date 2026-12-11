<?php

declare(strict_types=1);

namespace SilverShop\OrderConfirmation\Tests\Email;

use PHPUnit\Framework\Attributes\DataProvider;
use SilverShop\Checkout\OrderEmailNotifier;
use SilverShop\Checkout\OrderProcessor;
use SilverStripe\Core\Config\Config;

/**
 * What the shop itself gets: core's settings for that, at the moment of the confirmation.
 */
class ShopCopyTest extends EmailFlowTestCase
{
    public function testTheNotificationWaitsForTheConfirmation(): void
    {
        Config::modify()->set(OrderProcessor::class, 'send_admin_notification', true);
        $order = $this->order('Provider');
        $this->returnFromProvider($order, 'canceled');
        $this->assertSent();

        $this->payAgain($order, 'Provider');
        $this->messageFromProvider($order, 'paid');
        $this->messageFromProvider($order);
        $this->assertSent('receipt > ' . self::CUSTOMER, 'new order > ' . self::SHOP);
    }

    public function testTheNotificationForAnOrderThatIsPaidAtOnce(): void
    {
        Config::modify()->set(OrderProcessor::class, 'send_admin_notification', true);
        $this->order('Dummy');

        $this->assertSent('receipt > ' . self::CUSTOMER, 'new order > ' . self::SHOP);
    }

    public function testTheNotificationIsSentOnce(): void
    {
        Config::modify()->set(OrderProcessor::class, 'send_admin_notification', true);
        $order = $this->order('BankTransfer');
        $this->capture($order);

        $this->assertSent(
            'confirmation > ' . self::CUSTOMER,
            'new order > ' . self::SHOP,
            'payment received > ' . self::CUSTOMER
        );
    }

    /**
     * @return array<string, array{0: string, 1: array<int, string>}>
     */
    public static function provideCopies(): array
    {
        $copy = ' > ' . self::CUSTOMER . ' + ' . self::SHOP;

        return [
            "core's setting for the confirmation" => [
                'bcc_confirmation_to_admin',
                ['receipt' . $copy, 'confirmation' . $copy, 'payment received > ' . self::CUSTOMER],
            ],
            "core's setting for the receipt" => [
                'bcc_receipt_to_admin',
                ['receipt' . $copy, 'confirmation' . $copy, 'payment received' . $copy],
            ],
        ];
    }

    /**
     * The confirmation replaces both, so either setting gives the shop its copy.
     *
     * @param array<int, string> $expected
     */
    #[DataProvider('provideCopies')]
    public function testACopyOfTheConfirmation(string $setting, array $expected): void
    {
        Config::modify()->set(OrderEmailNotifier::class, $setting, true);
        $this->order('Dummy');
        $this->capture($this->order('BankTransfer'));

        $this->assertSent(...$expected);
    }
}
