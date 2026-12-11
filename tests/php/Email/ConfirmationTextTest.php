<?php

declare(strict_types=1);

namespace SilverShop\OrderConfirmation\Tests\Email;

use PHPUnit\Framework\Attributes\DataProvider;
use SilverShop\Checkout\OrderProcessor;
use SilverShop\Model\Order;
use SilverShop\OrderConfirmation\Email\ConfirmationClaim;
use SilverShop\OrderConfirmation\Email\ConfirmationEmails;
use SilverShop\OrderConfirmation\Email\PaymentText;
use SilverStripe\Core\Config\Config;
use SilverStripe\i18n\i18n;
use SilverStripe\ORM\DB;
use SilverStripe\ORM\FieldType\DBDatetime;

/**
 * What the emails and the thank-you page say, in the language of the order, and that it is true.
 */
class ConfirmationTextTest extends EmailFlowTestCase
{
    private const SENT = 'A confirmation has been e-mailed to ' . self::CUSTOMER . '.';

    private const SENDING = 'We are e-mailing the confirmation to ' . self::CUSTOMER . '.';

    private const LATER = 'We will e-mail ' . self::CUSTOMER . ' the moment it is confirmed.';

    private const NOTHING = 'Keep the order reference in case you have a question.';

    public function testThePageOfAPaidOrder(): void
    {
        $this->assertPageSays(self::SENT, $this->order('Dummy'));
    }

    public function testThePageOfAnOrderToPayLater(): void
    {
        $this->assertPageSays(self::SENT, $this->order('BankTransfer'));
    }

    public function testThePageOfAReservedPayment(): void
    {
        $order = $this->order('PayLater');
        $this->returnFromProvider($order, 'authorized');

        $this->assertPageSays(self::SENT, $order);
    }

    public function testThePageOfAPendingPayment(): void
    {
        $order = $this->order('ProviderAsync');
        $this->returnFromProvider($order, 'open');
        $this->assertPageSays(self::LATER, $order);
        $this->assertStringContainsString('We e-mail your confirmation the moment', $this->thankYouPage($order));

        $this->messageFromProvider($order, 'paid');
        $this->assertPageSays(self::SENT, $order);
    }

    /**
     * Chose to pay later, has the confirmation, and is paying online after all: the short email follows.
     */
    public function testThePageOfAPendingPaymentAfterTheConfirmation(): void
    {
        $order = $this->order('BankTransfer');
        $this->payAgain($order, 'ProviderAsync');
        $this->assertPageSays(self::LATER, $order);

        Config::modify()->set(ConfirmationEmails::class, 'payment_received', false);
        $this->assertPageSays('', $order);
    }

    public function testThePageOfAFailedPaymentPromisesNothing(): void
    {
        $order = $this->order('Dummy', self::REFUSED_CARD);

        $this->assertPageSays('', $order);
    }

    public function testThePageWhenTheEmailCouldNotBeSent(): void
    {
        $this->mailbox->isDown = true;
        $order = $this->order('Dummy');

        $this->assertPageSays(self::NOTHING, $order);
        $this->assertStringNotContainsString('We e-mail', $this->thankYouPage($order));
    }

    /**
     * The customer is back while the process that got the provider's message is still sending.
     */
    public function testThePageWhileTheEmailIsBeingSent(): void
    {
        $order = $this->order('Provider');
        ConfirmationClaim::take($order);
        $this->returnFromProvider($order, 'paid');
        $this->assertPageSays(self::SENDING, $order);

        // That process must have died.
        DBDatetime::set_mock_now(date('Y-m-d H:i:s', DBDatetime::now()->getTimestamp() + 600));
        $this->assertPageSays(self::NOTHING, $order);
    }

    /**
     * With the setting off, the page goes by core's settings.
     */
    public function testThePageWhenCoreSendsTheEmails(): void
    {
        Config::modify()->set(ConfirmationEmails::class, 'enabled', false);
        $order = $this->order('BankTransfer');
        $this->assertSent();
        $this->assertPageSays(self::NOTHING, $order);

        Config::modify()->set(OrderProcessor::class, 'send_confirmation', true);
        $this->assertPageSays(self::SENT, $this->order('BankTransfer'));
        Config::modify()->set(OrderProcessor::class, 'send_confirmation', false);

        $order = $this->order('ProviderAsync');
        $this->returnFromProvider($order, 'open');
        $this->assertPageSays(self::LATER, $order);
        Config::modify()->set(OrderProcessor::class, 'send_confirmation', true);
        $this->assertPageSays(self::LATER, $order);
        Config::modify()->set(OrderProcessor::class, 'send_confirmation', false);
        Config::modify()->set(Order::class, 'send_receipt', false);
        $this->assertPageSays('', $order);
        $this->assertStringContainsString('it is safe to close this page.', $this->thankYouPage($order));
        Config::modify()->set(Order::class, 'send_receipt', true);

        $this->messageFromProvider($order, 'paid');
        $this->assertPageSays(self::SENT, $order);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string, 3: string, 4: string}>
     */
    public static function provideLanguages(): array
    {
        return [
            'English' => [
                'en_US', 'Payment received for order #', 'We have received your payment', 'Paid:', self::SENT,
            ],
            'Dutch' => [
                'nl_NL', 'Betaling ontvangen voor bestelling #', 'De betaling is ontvangen', 'Betaald:',
                'We hebben een bevestiging gestuurd naar ' . self::CUSTOMER,
            ],
            'German' => [
                'de_DE', 'Zahlung für Bestellung #', 'Ihre Zahlung ist eingegangen', 'Bezahlt:',
                'Eine Bestätigung wurde an ' . self::CUSTOMER . ' gesendet.',
            ],
            'French' => [
                'fr_FR', 'Paiement reçu pour la commande n° ', 'Nous avons reçu votre paiement', 'Payé:',
                'Une confirmation a été envoyée à ' . self::CUSTOMER,
            ],
            'Italian' => [
                'it_IT', "Pagamento ricevuto per l'ordine n. ", 'Abbiamo ricevuto il pagamento', 'Pagato:',
                'Abbiamo inviato una conferma a ' . self::CUSTOMER,
            ],
            'Spanish' => [
                'es_ES', 'Pago recibido del pedido n.º ', 'Hemos recibido el pago', 'Pagado:',
                'Hemos enviado una confirmación a ' . self::CUSTOMER,
            ],
        ];
    }

    #[DataProvider('provideLanguages')]
    public function testPaymentReceivedInTheLanguageOfTheOrder(
        string $locale,
        string $subject,
        string $title,
        string $paid,
        string $page
    ): void {
        i18n::set_locale($locale);
        $order = $this->order('BankTransfer');
        $this->assertSame($locale, $order->Locale);
        $this->assertStringContainsString($page, $this->thankYouPage($order));

        // Somebody of the shop, who works in another language.
        i18n::set_locale($locale === 'en_US' ? 'nl_NL' : 'en_US');
        $shop = i18n::get_locale();
        $this->setStatus($order, 'Paid');
        $this->assertSame($shop, i18n::get_locale(), 'the shop keeps its own language');

        $email = $this->lastEmail();
        $link = $this->reload($order)->ConfirmationLink();
        $this->assertStringStartsWith($subject . ($locale === 'de_DE' ? '' : $order->Reference), $email->getSubject());
        $this->assertStringContainsString($order->Reference, $email->getSubject());
        foreach ([(string) $email->getHtmlBody(), (string) $email->getTextBody()] as $body) {
            $this->assertStringContainsString($title, html_entity_decode($body, ENT_QUOTES | ENT_HTML5));
            $this->assertStringContainsString($paid, $body);
            $this->assertStringContainsString('$10.00', $body);
            $this->assertStringContainsString($order->Reference, $body);
            $this->assertStringContainsString($link, $body, 'a link that works without signing in');
            $this->assertStringNotContainsString('Mug', $body, 'not the whole order again');
        }
        $this->assertSame(
            'order.payment_received',
            $email->getHeaders()->get('X-SilverShop-Notification-Key')?->getBodyAsString()
        );
    }

    /**
     * The message of the payment provider has no language of its own.
     */
    public function testTheConfirmationAfterAMessageIsInTheLanguageOfTheOrder(): void
    {
        i18n::set_locale('nl_NL');
        $order = $this->order('Provider');
        $this->messageFromProvider($order, 'paid');

        $this->assertSame('Bestelling #' . $order->Reference . ' ontvangstbewijs', $this->lastEmail()->getSubject());
        $this->assertStringContainsString('Subtotaal', (string) $this->lastEmail()->getTextBody());
    }

    public function testAMember(): void
    {
        $member = $this->member('member@example.com');
        $this->logInAs($member);
        $order = $this->order('Provider', self::CARD, 'member@example.com');
        $this->messageFromProvider($order, 'paid');

        $this->assertSame((int) $member->ID, (int) $this->reload($order)->MemberID);
        $this->assertSent('receipt > member@example.com');
    }

    // ---- how to pay -------------------------------------------------------------------------------------------------

    public function testTheTextOfAPaymentMethod(): void
    {
        $this->assertSame('', $this->order('BankTransfer')->PaymentText(), 'empty by default');

        Config::modify()->set(PaymentText::class, 'texts', [
            'BankTransfer' => 'Transfer {amount} to <NL00> with {number}.',
            'Dummy' => 'Never shown: this is not a method to pay later.',
        ]);
        $order = $this->order('BankTransfer');
        $text = 'Transfer $10.00 to <NL00> with ' . $order->Reference . '.';
        $this->assertSame($text, $order->PaymentText());
        $this->assertStringContainsString($text, $this->thankYouPage($order));
        $this->assertStringContainsString('&lt;NL00&gt;', $order->obj('PaymentText')->forTemplate());

        $this->assertSame('', $this->order('Manual')->PaymentText(), 'another method');
        $this->assertSame('', $this->order('Dummy')->PaymentText());

        $this->capture($order);
        $this->assertSame('', $this->reload($order)->PaymentText(), 'paid');
        $this->assertStringNotContainsString('NL00', $this->thankYouPage($order));
    }

    /**
     * @param string $expected one of the sentences above; none of the others may be there
     */
    private function assertPageSays(string $expected, Order $order): void
    {
        $page = $this->thankYouPage($order);
        foreach ([self::SENT, self::SENDING, self::LATER, self::NOTHING] as $sentence) {
            $sentence === $expected
                ? $this->assertStringContainsString($sentence, $page)
                : $this->assertStringNotContainsString($sentence, $page);
        }
    }
}
