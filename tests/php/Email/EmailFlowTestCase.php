<?php

declare(strict_types=1);

namespace SilverShop\OrderConfirmation\Tests\Email;

use SilverShop\Cart\ShoppingCart;
use SilverShop\Model\Order;
use SilverShop\OrderConfirmation\Email\ConfirmationEmails;
use SilverShop\OrderConfirmation\Tests\Extension\ConfirmationChoicesPageTest;
use SilverShop\OrderConfirmation\Tests\Stub\MailboxStub;
use SilverShop\OrderConfirmation\Tests\Stub\ProviderGateway;
use SilverShop\Page\AccountPage;
use SilverShop\Page\CartPage;
use SilverShop\Page\CheckoutPage;
use SilverShop\Page\Product;
use SilverStripe\Control\Email\Email;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\FunctionalTest;
use SilverStripe\i18n\i18n;
use SilverStripe\Omnipay\GatewayInfo;
use SilverStripe\Omnipay\Model\Payment;
use SilverStripe\Omnipay\Service\ServiceFactory;
use SilverStripe\Security\Member;
use SilverStripe\Security\SecurityToken;
use SilverStripe\View\SSViewer;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mailer\Transport\NullTransport;

/**
 * Orders something the way a customer does: core's cart and checkout, omnipay and its payment endpoint, each in its own
 * request. Then it looks at what was emailed, to whom, and how often.
 */
abstract class EmailFlowTestCase extends FunctionalTest
{
    protected $usesDatabase = true;

    protected const CUSTOMER = 'ada@example.com';

    protected const SHOP = 'shop@example.com';

    protected const CARD = '4242424242424242';

    /** The test gateway refuses a card that ends in an odd number. */
    protected const REFUSED_CARD = '4111111111111111';

    protected MailboxStub $mailbox;

    /** @var string[] */
    private array $themes = [];

    private int $productID = 0;

    protected function setUp(): void
    {
        parent::setUp();
        if (!function_exists('bcadd')) {
            $this->markTestSkipped("Paying goes through omnipay, whose money library needs bcmath.");
        }
        $this->logOut();
        $this->autoFollowRedirection = false;
        SecurityToken::disable();
        ShoppingCart::singleton()->clear();
        ProviderGateway::$status = 'open';

        $provider = '\\' . ProviderGateway::class;
        $config = Config::modify();
        $config->set(ConfirmationEmails::class, 'enabled', true);
        $config->set(CheckoutPage::class, 'steps', []);
        $config->set(Email::class, 'admin_email', self::SHOP);
        $config->set(Payment::class, 'allowed_gateways', [
            'Dummy', 'Provider', 'ProviderAsync', 'PayLater', 'Manual', 'BankTransfer',
        ]);
        $config->set(GatewayInfo::class, 'Dummy', ['is_offsite' => false]);
        $config->set(GatewayInfo::class, 'Provider', ['gateway_class' => $provider]);
        $config->set(GatewayInfo::class, 'ProviderAsync', [
            'gateway_class' => $provider,
            'use_async_notification' => true,
        ]);
        $config->set(GatewayInfo::class, 'PayLater', ['gateway_class' => $provider, 'use_authorize' => true]);
        $config->set(GatewayInfo::class, 'BankTransfer', ['gateway_class' => 'Manual', 'is_manual' => true]);

        $this->themes = SSViewer::get_themes();
        SSViewer::set_themes([ConfirmationChoicesPageTest::PAGE_THEME, SSViewer::DEFAULT_THEME]);

        $dispatcher = Injector::inst()->get(EventDispatcherInterface::class . '.mailer');
        $this->mailbox = new MailboxStub(new NullTransport($dispatcher), $dispatcher);
        Injector::inst()->registerService($this->mailbox, MailerInterface::class);

        $pages = [CartPage::class => 'cart', CheckoutPage::class => 'checkout', AccountPage::class => 'account'];
        foreach ($pages as $class => $segment) {
            $page = $class::get()->filter('URLSegment', $segment)->first()
                ?? $class::create(['Title' => ucfirst($segment), 'URLSegment' => $segment]);
            $page->write();
            $page->publishSingle();
        }
        $product = Product::create(['Title' => 'Mug', 'URLSegment' => 'mug', 'BasePrice' => 10]);
        $product->write();
        $product->publishSingle();
        $this->productID = (int) $product->ID;
    }

    protected function tearDown(): void
    {
        SecurityToken::enable();
        if ($this->themes !== []) {
            SSViewer::set_themes($this->themes);
        }
        parent::tearDown();
    }

    // ---- what a customer, a payment provider and the shop do --------------------------------------------------------

    /**
     * Fill in the checkout and order, up to where the payment method takes over. A card is paid on the next page.
     */
    protected function order(string $method, string $card = self::CARD, string $email = self::CUSTOMER): Order
    {
        $this->get('cart/add/SilverShop-Page-Product/' . $this->productID);
        $contact = ['FirstName' => 'Ada', 'Surname' => 'Lovelace', 'Email' => $email];
        $address = [
            'Country' => 'NL',
            'Address' => 'Damrak 1',
            'City' => 'Amsterdam',
            'State' => 'NH',
            'PostalCode' => '1012 LG',
        ];
        $data = ['action_checkoutSubmit' => 1];
        foreach (
            [
                'CustomerDetails' => $contact,
                'ShippingAddress' => $address,
                'BillingAddress' => $address,
                'Payment' => ['PaymentMethod' => $method],
            ] as $component => $values
        ) {
            foreach ($values as $name => $value) {
                $data['SilverShop-Checkout-Component-' . $component . '_' . $name] = $value;
            }
        }
        $response = $this->post('checkout/OrderForm', $data);
        $this->assertSame(302, $response->getStatusCode(), 'the checkout accepts the order');

        if ($method === 'Dummy' && str_contains((string) $response->getHeader('Location'), 'checkout/payment')) {
            $response = $this->post('checkout/PaymentForm', $this->card($card) + ['action_submitpayment' => 1]);
            $this->assertSame(302, $response->getStatusCode(), 'the payment page accepts the card');
        }

        $order = Order::get()->sort('ID', 'DESC')->first();
        $this->assertInstanceOf(Order::class, $order);

        return $order;
    }

    /**
     * Pay a placed order (again) from its page.
     */
    protected function payAgain(Order $order, string $method, string $card = self::CARD): void
    {
        $this->get($this->reload($order)->FailedLink());
        $this->post('checkout/ActionsForm', $this->card($card) + [
            'OrderID' => $order->ID,
            'PaymentMethod' => $method,
            'action_dopayment' => 1,
        ]);
    }

    /**
     * The customer comes back from the payment provider.
     */
    protected function returnFromProvider(Order $order, string $status = ''): HTTPResponse
    {
        return $this->endpoint($order, 'complete', $status);
    }

    /**
     * The payment provider tells the shop that something changed. It has no session, and no language.
     */
    protected function messageFromProvider(Order $order, string $status = ''): HTTPResponse
    {
        $session = $this->mainSession;
        $this->mainSession = new \SilverStripe\Dev\TestSession();
        $locale = i18n::get_locale();
        i18n::set_locale('en_US');
        try {
            return $this->endpoint($order, 'notify', $status);
        } finally {
            i18n::set_locale($locale);
            $this->mainSession = $session;
        }
    }

    /**
     * The shop collects the money: it arrived on the bank account, or a reserved amount is charged.
     */
    protected function capture(Order $order): void
    {
        $payment = $this->lastPayment($order);
        $this->logInWithPermission('ADMIN');
        $response = ServiceFactory::create()->getService($payment, ServiceFactory::INTENT_CAPTURE)->initiate();
        $this->assertTrue($response->isSuccessful());
        $this->endOfRequest();
        $this->logOut();
    }

    /**
     * The shop changes the order's status in the CMS.
     */
    protected function setStatus(Order $order, string $status): void
    {
        $order = $this->reload($order);
        $order->Status = $status;
        $order->write();
        $this->endOfRequest();
    }

    /**
     * What the module does itself at the end of a real request. Not a class constant of the module, so that these tests
     * say what is wrong instead of stopping when the module doesn't have it.
     */
    protected function endOfRequest(): void
    {
        $queue = 'SilverShop\\OrderConfirmation\\Email\\ConfirmationQueue';
        if (class_exists($queue)) {
            $queue::singleton()->run();
        }
    }

    // ---- what came of it --------------------------------------------------------------------------------------------

    /**
     * @param string ...$expected as {@see MailboxStub::summary()} says it, in this order
     */
    protected function assertSent(string ...$expected): void
    {
        $this->assertSame($expected, $this->mailbox->summary());
    }

    protected function lastEmail(): Email
    {
        $this->assertNotEmpty($this->mailbox->emails, 'an email was sent');

        return $this->mailbox->emails[array_key_last($this->mailbox->emails)];
    }

    protected function reload(Order $order): Order
    {
        $order = Order::get()->byID($order->ID);
        $this->assertInstanceOf(Order::class, $order);

        return $order;
    }

    protected function lastPayment(Order $order): Payment
    {
        $payment = Payment::get()->filter('OrderID', $order->ID)->sort('ID', 'DESC')->first();
        $this->assertInstanceOf(Payment::class, $payment);

        return $payment;
    }

    /**
     * The words on the page after ordering.
     */
    protected function thankYouPage(Order $order, string $suffix = ''): string
    {
        $response = $this->get($this->reload($order)->ConfirmationLink() . $suffix);
        $this->assertSame(200, $response->getStatusCode());

        return trim((string) preg_replace('/\s+/', ' ', html_entity_decode(
            strip_tags((string) preg_replace('#<script.*?</script>#s', '', (string) $response->getBody())),
            ENT_QUOTES | ENT_HTML5
        )));
    }

    protected function member(string $email = self::CUSTOMER): Member
    {
        $member = Member::create(['FirstName' => 'Ada', 'Surname' => 'Lovelace', 'Email' => $email]);
        $member->write();

        return $member;
    }

    private function endpoint(Order $order, string $action, string $status): HTTPResponse
    {
        if ($status !== '') {
            ProviderGateway::$status = $status;
        }

        return $this->get('paymentendpoint/' . $this->lastPayment($order)->Identifier . '/' . $action);
    }

    /**
     * @return array<string, string>
     */
    private function card(string $number): array
    {
        return [
            'name' => 'Ada Lovelace',
            'number' => $number,
            'expiryMonth' => '12',
            'expiryYear' => (string) ((int) date('Y') + 1),
            'cvv' => '123',
        ];
    }
}
