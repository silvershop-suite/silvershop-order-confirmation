<?php

declare(strict_types=1);

namespace SilverShop\OrderConfirmation\Tests\Stub;

use SilverStripe\Control\Email\Email;
use SilverStripe\Dev\TestMailer;
use SilverStripe\Dev\TestOnly;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\RawMessage;

/**
 * Keeps every email in the order it was sent, with its copies. It can be told not to answer, like a mail server that is
 * down, or to do something while an email is on its way.
 */
class MailboxStub extends TestMailer implements TestOnly
{
    public bool $isDown = false;

    /** @var (callable(Email): void)|null */
    public $whileSending = null;

    /** How often somebody tried, also without success. */
    public int $attempts = 0;

    /** @var array<int, Email> */
    public array $emails = [];

    public function send(RawMessage $message, ?Envelope $envelope = null): void
    {
        $this->attempts++;
        if ($this->isDown) {
            throw new TransportException('Connection to "mail.example.com:25" timed out.');
        }
        parent::send($message, $envelope);
        if ($message instanceof Email) {
            $this->emails[] = $message;
            if ($this->whileSending) {
                ($this->whileSending)($message);
            }
        }
    }

    /**
     * Per email: "receipt > ada@example.com", with the copy after it: "receipt > ada@example.com + shop@example.com".
     *
     * @return array<int, string>
     */
    public function summary(): array
    {
        $names = [
            'Order_ReceiptEmail' => 'receipt',
            'Order_ConfirmationEmail' => 'confirmation',
            'Order_AdminNotificationEmail' => 'new order',
            'PaymentReceivedEmail' => 'payment received',
        ];
        $addresses = static fn (array $list): string => implode(
            ', ',
            array_map(static fn (Address $address): string => $address->getAddress(), $list)
        );

        return array_map(static function (Email $email) use ($names, $addresses): string {
            $template = basename(str_replace('\\', '/', (string) $email->getHTMLTemplate()));
            $copy = $addresses($email->getBcc());

            return ($names[$template] ?? $template) . ' > ' . $addresses($email->getTo())
                . ($copy === '' ? '' : ' + ' . $copy);
        }, $this->emails);
    }
}
