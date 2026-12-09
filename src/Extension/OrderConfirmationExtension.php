<?php

declare(strict_types=1);

namespace SilverShop\OrderConfirmation\Extension;

use SilverShop\Model\Order;
use SilverShop\Model\OrderItem;
use SilverShop\Page\CheckoutPage;
use SilverStripe\Core\Extension;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Model\List\ArrayList;
use SilverStripe\View\TemplateEngine;

/**
 * Adds the unified post-payment confirmation behaviour to {@link Order}:
 *
 *  - unifies the post-payment landing (guest AND member) onto one `checkout/complete` URL via the core
 *    `updateLink` hook, so Omnipay's success return URL is the same page for everyone;
 *  - adds an opaque {@link $db GuestToken} so the confirmation (and the receipt email) works without a session
 *    and across devices;
 *  - resolves the status-aware confirmation state (success / pending / failed) from existing order primitives;
 *  - exposes what the customer chose in the checkout when the module that stores it is installed (delivery window,
 *    gift options, personalised lines), so the confirmation templates show it without a hard dependency.
 *
 * @extends Extension<Order>
 */
class OrderConfirmationExtension extends Extension
{
    public const STATE_SUCCESS = 'success';

    public const STATE_PENDING = 'pending';

    public const STATE_FAILED = 'failed';

    public const STATE_CANCELLED = 'cancelled';

    /** The gift block include of silvershop-suite/gift-wrap (wrapping, To / From, message). */
    public const GIFT_DETAILS_INCLUDE = 'SilverShop\\GiftWrap\\Includes\\GiftDetails';

    /** The per-line summary include of silvershop-suite/personalisation (e.g. an engraving). */
    public const PERSONALISATION_INCLUDE = 'SilverShop\\Personalisation\\Includes\\PersonalisationLineSummary';

    private static array $db = [
        'GuestToken' => 'Varchar(32)',
    ];

    private static array $indexes = [
        'GuestToken' => true,
    ];

    /**
     * Order statuses that mean the shop has accepted the order and is fulfilling it. An order in one of these is
     * never shown as a failed payment, even without a Paid date (manual / invoice orders are often moved on
     * before the money arrives). Merged into the Order config, so override it as
     * `SilverShop\Model\Order.fulfilment_statuses`.
     *
     * @var string[]
     */
    private static array $fulfilment_statuses = ['Processing', 'Sent', 'Complete'];

    /**
     * Unify the post-payment landing. Core's {@link Order::Link()} returns two different URLs (guest ->
     * checkout/order/{ID}, member -> account/order/{ID}); it ends with `$this->extend('updateLink', $link)`,
     * which calls this. We rewrite it to one guest-capable `checkout/complete/{ID}?t={token}` route for
     * everyone, so the payment success URL (= Order::Link()) and the receipt-email link agree.
     *
     * The member history view at account/order/{ID} is left untouched and keeps working.
     */
    public function updateLink(string &$link): void
    {
        $order = $this->getOwner();
        if (!$order->ID) {
            return;
        }

        $link = $this->buildActionLink('complete');
    }

    /**
     * Give every placed order a guest token. Mirrors core's Reference generation timing (both happen as the
     * order leaves the `Cart` state), so a normally-placed order always has token access without a session.
     */
    public function onBeforeWrite(): void
    {
        $order = $this->getOwner();
        $status = (string) $order->getField('Status');
        if (!$order->getField('GuestToken') && $status !== '' && $status !== 'Cart') {
            $order->setField('GuestToken', $this->generateGuestToken());
        }
    }

    /**
     * Make sure the order has both a guest token and a reference, writing once if either was missing.
     *
     * This is called at payment *initiation* (when the checkout payment form is built). With the default
     * `place_before_payment = false`, a declined/cancelled attempt leaves the order a `Cart` with no
     * Reference — generating one here means the failure page and support always have a reference to show
     * (PLAN-post-payment §5.2 / design-rationale §29.5).
     */
    public function ensureConfirmationAccess(): void
    {
        $order = $this->getOwner();
        if (!$order->ID) {
            return;
        }

        $changed = false;
        if (!$order->getField('GuestToken')) {
            $order->setField('GuestToken', $this->generateGuestToken());
            $changed = true;
        }
        if (!$order->getField('Reference')) {
            $order->generateReference();
            $changed = true;
        }

        if ($changed) {
            $order->write();
        }
    }

    /**
     * Resolve the status-aware confirmation state from existing order primitives.
     *
     *  - paid                          -> success
     *  - unpaid + a pending payment    -> pending   (async iDEAL/Mollie: redirect is a hint, webhook is truth)
     *  - unpaid + an authorized payment -> success  (pay-later / invoice / bank transfer on a manual gateway, or
     *                                                card funds reserved for a later capture: the order is placed
     *                                                and its payment is arranged, nothing went wrong)
     *  - already moved on by the shop  -> success   (Processing / Sent / Complete without a Paid date, e.g. a
     *                                                manual order the shop is fulfilling)
     *  - otherwise                     -> failed    (declined / cancelled / no successful attempt)
     *
     * The controller may override this to `cancelled` from an explicit `?status=` on the failure route.
     */
    public function getConfirmationState(): string
    {
        $order = $this->getOwner();
        if ($order->IsPaid()) {
            return self::STATE_SUCCESS;
        }
        if ($order->hasMethod('HasPendingPayments') && $order->HasPendingPayments()) {
            return self::STATE_PENDING;
        }
        $fulfilment = (array) $order->config()->get('fulfilment_statuses');
        if (in_array((string) $order->getField('Status'), $fulfilment, true)) {
            return self::STATE_SUCCESS;
        }
        if ($order->Payments()->filter('Status', 'Authorized')->exists()) {
            return self::STATE_SUCCESS;
        }

        return self::STATE_FAILED;
    }

    /**
     * Display-only status token for the status badge. Returns 'pending' when the order is `Unpaid` but still has
     * a payment being confirmed (asynchronous iDEAL / Mollie), otherwise the lower-cased order Status.
     *
     * The core `Order.Status` is left untouched (it stays `Unpaid` until the webhook flips it to `Paid`) — this
     * is purely a presentational mapping so templates can render `badge--status-{token}` (a `Pending` badge
     * reads as "in progress", not the amber "Unpaid" which looks like failure just after paying). Used on the
     * confirmation page and the account order-history view.
     *
     * The token keeps the order-status casing (`Paid`, `Unpaid`, `Sent`, …) so it matches the existing
     * `badge--status-<Status>` classes; the only synthesised value is `Pending`.
     */
    public function getDisplayStatus(): string
    {
        $order = $this->getOwner();
        $status = (string) $order->getField('Status');
        if ($status === 'Unpaid' && $order->hasMethod('HasPendingPayments') && $order->HasPendingPayments()) {
            return 'Pending';
        }

        return $status;
    }

    /**
     * The unified confirmation page link, guaranteed to carry a token (and reference). Server-side callers
     * (the failure-routing hooks, retry redirects) use this; templates can use `$Order.ConfirmationLink`.
     */
    public function ConfirmationLink(): string
    {
        $this->ensureConfirmationAccess();
        return $this->buildActionLink('complete');
    }

    /**
     * The failed-payment / retry page link, guaranteed to carry a token (and reference).
     */
    public function FailedLink(): string
    {
        $this->ensureConfirmationAccess();
        return $this->buildActionLink('failed');
    }

    /**
     * The lightweight status-poll endpoint link (used by the pending page to re-check for confirmation).
     */
    public function StatusLink(): string
    {
        return $this->buildActionLink('status');
    }

    /**
     * The delivery (or pick-up) moment the customer chose in the checkout, from silvershop-suite/delivery-scheduling:
     * the localised date and time window, or "As soon as possible". Empty without that module or a chosen window.
     */
    public function ConfirmationDeliveryWindow(): string
    {
        $order = $this->getOwner();
        if (!$order->hasMethod('SelectedWindowSummary')) {
            return '';
        }

        return trim((string) $order->SelectedWindowSummary());
    }

    /**
     * Whether the order is collected in store (silvershop-suite/click-and-collect), so the chosen window reads as a
     * pick-up time rather than a delivery time.
     */
    public function ConfirmationIsPickup(): bool
    {
        $order = $this->getOwner();

        return $order->hasMethod('IsPickup') && (bool) $order->IsPickup();
    }

    /**
     * Whether to show the gift options (silvershop-suite/gift-wrap): the order is a gift with a wrap, a message or
     * names, and that module's GiftDetails include is there to render them.
     */
    public function ConfirmationHasGift(): bool
    {
        $order = $this->getOwner();

        return $order->hasMethod('HasGiftDetails')
            && (bool) $order->HasGiftDetails()
            && $this->includeExists(self::GIFT_DETAILS_INCLUDE);
    }

    /**
     * The order lines the customer personalised (silvershop-suite/personalisation), e.g. with an engraving, in
     * order. Empty without that module (or its line summary include) or a personalised line.
     *
     * @return ArrayList<OrderItem>
     */
    public function ConfirmationPersonalisedLines(): ArrayList
    {
        $lines = ArrayList::create();
        if (!$this->includeExists(self::PERSONALISATION_INCLUDE)) {
            return $lines;
        }

        foreach ($this->getOwner()->Items() as $item) {
            if (!$item->hasMethod('PersonalisationSummary')) {
                continue;
            }
            if ($item->hasMethod('getIsPersonalised') && !$item->getIsPersonalised()) {
                continue;
            }
            if (count($item->PersonalisationSummary()) > 0) {
                $lines->push($item);
            }
        }

        return $lines;
    }

    /**
     * Whether an include template can be found, looked up the way `<% include %>` does. Including a template
     * that is missing throws, so the blocks of the optional modules check this first: the confirmation page must
     * render whether or not those modules (or a theme copy of their include) are installed.
     */
    protected function includeExists(string $template): bool
    {
        $engine = Injector::inst()->create(TemplateEngine::class);

        return $engine->hasTemplate([['type' => 'Includes', $template], $template]);
    }

    protected function buildActionLink(string $action): string
    {
        $order = $this->getOwner();
        $link = CheckoutPage::find_link(false, $action, $order->ID);
        $token = (string) $order->getField('GuestToken');
        if ($token !== '') {
            $link .= '?t=' . $token;
        }

        return $link;
    }

    protected function generateGuestToken(): string
    {
        // 16 random bytes -> 32 hex chars, fits Varchar(32). Opaque, WooCommerce order-key style.
        return bin2hex(random_bytes(16));
    }
}
