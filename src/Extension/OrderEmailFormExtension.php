<?php

declare(strict_types=1);

namespace SilverShop\OrderConfirmation\Extension;

use SilverShop\Model\Order;
use SilverShop\OrderConfirmation\Email\ConfirmationEmails;
use SilverStripe\Control\Controller;
use SilverStripe\Core\Extension;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\Form;
use SilverStripe\Forms\FormAction;
use SilverStripe\Forms\GridField\GridFieldDetailForm_ItemRequest;

/**
 * Buttons at an order in the CMS to send the confirmation (again), and "payment received" when that failed.
 *
 * @extends Extension<GridFieldDetailForm_ItemRequest&static>
 */
class OrderEmailFormExtension extends Extension
{
    public function updateFormActions(FieldList $actions): void
    {
        $order = $this->getConfirmableOrder();
        if (!$order) {
            return;
        }

        $emails = ConfirmationEmails::singleton();
        if ($emails->isPaymentReceivedDue($order)) {
            $actions->insertAfter('MajorActions', $this->button(
                'doSendPaymentReceived',
                _t(self::class . '.SendPaymentReceived', 'Send "payment received"')
            ));
        }
        $actions->insertAfter('MajorActions', $this->button(
            'doSendOrderConfirmation',
            $order->getField('ConfirmationSent')
                ? _t(self::class . '.SendAgain', 'Send confirmation again')
                : _t(self::class . '.Send', 'Send confirmation')
        ));
    }

    /**
     * @param array<string, mixed> $data
     */
    public function doSendOrderConfirmation(array $data, Form $form): mixed
    {
        return $this->send($form, static fn (Order $order): bool => ConfirmationEmails::singleton()->resend($order));
    }

    /**
     * @param array<string, mixed> $data
     */
    public function doSendPaymentReceived(array $data, Form $form): mixed
    {
        return $this->send(
            $form,
            static fn (Order $order): bool => ConfirmationEmails::singleton()->resendPaymentReceived($order)
        );
    }

    /**
     * @param callable(Order): bool $send
     */
    private function send(Form $form, callable $send): mixed
    {
        $request = $this->getOwner();
        $order = $this->getConfirmableOrder();
        if (!$order) {
            return $request->httpError(403);
        }

        $isSent = $send($order);
        $message = $isSent
            ? _t(self::class . '.IsSent', 'Sent to {email}', ['email' => (string) $order->getLatestEmail()])
            : _t(self::class . '.IsNotSent', 'The email could not be sent. The details are in the log.');
        $form->sessionMessage($message, $isSent ? 'good' : 'bad');
        $controller = Controller::curr();
        $controller->getResponse()->addHeader('X-Status', rawurlencode($message));

        // Show what is saved now, not what the form had when it was opened.
        $fresh = Order::get()->byID($order->ID);
        foreach (['ConfirmationSent', 'ConfirmationClaimed', 'ConfirmationFailed', 'ConfirmationOpen'] as $field) {
            $order->setField($field, $fresh?->getField($field));
        }
        $order->setField('ReceiptSent', $fresh?->getField('ReceiptSent'));

        return $request->edit($controller->getRequest());
    }

    private function getConfirmableOrder(): ?Order
    {
        $order = $this->getOwner()->getRecord();

        return $order instanceof Order && $order->isInDB() && !$order->IsCart() && $order->canEdit()
            && ConfirmationEmails::isEnabled()
            ? $order
            : null;
    }

    private function button(string $action, string $title): FormAction
    {
        return FormAction::create($action, $title)
            ->setUseButtonTag(true)
            ->addExtraClass('btn-outline-secondary font-icon-p-mail');
    }
}
