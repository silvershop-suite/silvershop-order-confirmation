<?php

declare(strict_types=1);

namespace SilverShop\OrderConfirmation\Tests\Email;

use SilverShop\Model\Order;
use SilverShop\OrderConfirmation\Email\ConfirmationClaim;
use SilverShop\OrderConfirmation\Email\ConfirmationEmails;
use SilverShop\OrderConfirmation\Tests\Extension\ConfirmationChoicesPageTest;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Core\Config\Config;
use SilverStripe\ORM\FieldType\DBDatetime;
use SilverStripe\View\SSViewer;

/**
 * What the shop sees at an order in the CMS, and sending an email again from there.
 */
class OrderInTheCMSTest extends EmailFlowTestCase
{
    private const THEME = 'silvershop-suite/order-confirmation:/tests/php/themes/email';

    public function testAnOrderThatIsConfirmed(): void
    {
        $order = $this->order('BankTransfer');
        $page = $this->openInCMS($order);

        $this->assertMatchesRegularExpression('/Confirmation email.*Sent on /s', $page);
        $this->assertStringContainsString('Send confirmation again', $page);
        $this->assertStringNotContainsString('action_doSendPaymentReceived', $page);

        $this->send($order, 'doSendOrderConfirmation');
        $this->assertSent('confirmation > ' . self::CUSTOMER, 'confirmation > ' . self::CUSTOMER);
        $this->assertTrue((bool) $this->reload($order)->ConfirmationOpen, 'the short email still follows');
    }

    public function testAnOrderWhoseEmailFailed(): void
    {
        $this->mailbox->isDown = true;
        $order = $this->order('Dummy');
        $page = $this->openInCMS($order);
        $this->assertStringContainsString('Not sent: something went wrong.', $page);
        $this->assertStringContainsString('Send confirmation', $page);

        $response = $this->send($order, 'doSendOrderConfirmation');
        $this->assertStringContainsString('could not be sent', rawurldecode((string) $response->getHeader('X-Status')));
        $this->assertStringContainsString('Not sent: something went wrong.', (string) $response->getBody());

        $this->mailbox->isDown = false;
        $response = $this->send($order, 'doSendOrderConfirmation');
        $this->assertSame('Sent to ' . self::CUSTOMER, rawurldecode((string) $response->getHeader('X-Status')));
        $this->assertMatchesRegularExpression('/Confirmation email.*Sent on /s', (string) $response->getBody());
        $this->assertSent('receipt > ' . self::CUSTOMER);
    }

    public function testPaymentReceivedThatFailed(): void
    {
        $order = $this->order('BankTransfer');
        $this->mailbox->isDown = true;
        $this->setStatus($order, 'Paid');
        $this->mailbox->isDown = false;
        $page = $this->openInCMS($order);
        $this->assertStringContainsString('"Payment received" not sent', html_entity_decode($page));

        $response = $this->send($order, 'doSendPaymentReceived');
        $this->assertStringNotContainsString('action_doSendPaymentReceived', (string) $response->getBody());
        $this->assertSent('confirmation > ' . self::CUSTOMER, 'payment received > ' . self::CUSTOMER);
    }

    /**
     * The process that was sending it stopped halfway. Nobody knows whether the email left, so the shop decides.
     */
    public function testAnOrderThatWasLeftHalfway(): void
    {
        $order = $this->order('Provider');
        ConfirmationClaim::take($order);
        $this->assertStringContainsString('Being sent', $this->openInCMS($order));

        DBDatetime::set_mock_now(date('Y-m-d H:i:s', DBDatetime::now()->getTimestamp() + 600));
        $this->assertStringContainsString('Not sent: something went wrong.', $this->openInCMS($order));
    }

    public function testAnOrderThatIsNotCertain(): void
    {
        $page = $this->openInCMS($this->order('Provider'));

        $this->assertStringContainsString('Not sent: the order is not paid or arranged yet', $page);
    }

    public function testNothingIsAddedWithTheSettingOff(): void
    {
        Config::modify()->set(ConfirmationEmails::class, 'enabled', false);
        $page = $this->openInCMS($this->order('Dummy'));

        $this->assertStringNotContainsString('ConfirmationEmailInfo', $page);
        $this->assertStringNotContainsString('doSendOrderConfirmation', $page);
    }

    public function testOnlyForWhoMayOpenTheOrders(): void
    {
        $order = $this->order('BankTransfer');
        $this->logInAs($this->member('member@example.com'));
        $this->post($this->link($order) . '/ItemEditForm', ['action_doSendOrderConfirmation' => 1]);

        $this->assertSent('confirmation > ' . self::CUSTOMER);
    }

    /**
     * The shop saves the order as paid: the customer gets the email of the website, not one with the CMS's templates.
     */
    public function testAnEmailFromTheCMSHasTheTemplatesOfTheWebsite(): void
    {
        $order = $this->order('BankTransfer');
        Config::modify()->set(SSViewer::class, 'themes', [
            self::THEME, ConfirmationChoicesPageTest::PAGE_THEME, SSViewer::DEFAULT_THEME,
        ]);
        $this->logInWithPermission('ADMIN');
        $this->post($this->link($order) . '/ItemEditForm', ['Status' => 'Paid', 'action_doSave' => 1]);

        $this->assertSame('Paid', $this->reload($order)->Status);
        $this->assertSent('confirmation > ' . self::CUSTOMER, 'payment received > ' . self::CUSTOMER);
        $this->assertStringContainsString("The website's own email", (string) $this->lastEmail()->getHtmlBody());
    }

    private function openInCMS(Order $order): string
    {
        $this->logInWithPermission('ADMIN');
        $response = $this->get($this->link($order) . '/edit');
        $this->assertSame(200, $response->getStatusCode());

        return (string) $response->getBody();
    }

    private function send(Order $order, string $action): HTTPResponse
    {
        $this->logInWithPermission('ADMIN');

        return $this->post($this->link($order) . '/ItemEditForm', ['action_' . $action => 1]);
    }

    private function link(Order $order): string
    {
        return 'admin/orders/SilverShop-Model-Order/EditForm/field/SilverShop-Model-Order/item/' . $order->ID;
    }
}
