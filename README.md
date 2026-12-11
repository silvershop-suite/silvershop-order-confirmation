# silvershop-suite/order-confirmation

One status-aware **post-payment confirmation page** for [SilverShop](https://github.com/silvershop/silvershop-core) —
the same thank-you page for guests *and* members — plus a dedicated **failed-payment page with retry**. No core
fork: everything is wired through existing extension points.

## Why

Out of the box, SilverShop sends guests and members to two different pages after paying
(`checkout/order/{ID}` vs `account/order/{ID}`), guest access to an order is session-only (so an emailed link or
a cross-device open silently 404s), a failed or cancelled payment just dumps the customer back on `/checkout`,
and there is no neutral "we're confirming your payment" state for asynchronous methods (iDEAL / Mollie). This
module fixes all of that.

## What it does

1. **Unifies the landing.** An `Order` extension implements the core `updateLink` hook, so `Order::Link()` —
   which is the payment success/return URL — is one guest-capable `checkout/complete/{ID}?t={token}` route for
   **everyone**. The member order-history view at `account/order/{ID}` keeps working unchanged.
2. **Token guest access.** Adds an opaque `GuestToken` to `Order` (32 hex chars, WooCommerce order-key style),
   generated as the order leaves the cart (and at payment initiation — see below). The confirmation and the
   receipt-email link then work **without a session** and **across devices**, alongside the existing
   session/member access.
3. **Status-aware rendering.** One page with **success / pending / failed / cancelled** variants, resolved from
   existing primitives: `Order::IsPaid()` → success, `Payable::HasPendingPayments()` → pending, an
   `Authorized` payment (pay-by-invoice / bank transfer on a manual gateway, or reserved card funds) or an order
   the shop already moved to Processing / Sent / Complete (`Order.fulfilment_statuses`) → success, otherwise
   failed/cancelled. **Pending never claims success** — asynchronous payments show a neutral "confirming" state
   (the redirect is a hint; the webhook is the truth) with a lightweight `checkout/status/{ID}` JSON poll (and a
   `<meta refresh>` fallback) to re-check.
4. **Failed-payment page with retry.** An immediate error routes to `checkout/failed/{ID}?t={token}`, which
   re-exposes core's `OrderActionsForm` (pay again / choose another method) and guards against double-charging
   ("already paid"). The module sets **`Order.place_before_payment: true`** so the order is placed — and its
   Reference + GuestToken assigned — *before* the gateway is called; a declined/cancelled/abandoned attempt
   therefore leaves a recoverable `Unpaid` order with a reference to show (and is the correct model for async
   methods, where the order is `Unpaid` while the webhook is in flight). With `place_before_payment` on, an
   off-site gateway *cancel on return* lands on the unified complete page's failed/cancelled variant, which links
   on to this failed/retry page.

5. **One confirmation email, when the order is certain.** Optional, off by default: see
   [The confirmation email](#the-confirmation-email).

**Deferred in v1:** the guest *account-creation offer* (a prefilled register-from-order form) is left as a hidden
template slot with a hand-off `TODO`, because that registration flow will be owned by the planned
`silvershop-suite/auth` module. Guests still reach their order via the GuestToken link — only the up-sell is deferred.

## Installation

```bash
composer require silvershop-suite/order-confirmation
```

Then run `dev/build?flush=all`.

Requires `silvershop/core ^6.2` (CMS 6, PHP 8.3 / 8.4). Optional: `silvershop-suite/invoicing` (adds an invoice-PDF link
to the paid confirmation), `silvershop-suite/storefront` (ships the styled templates).

## The one mandatory config (shipped for you)

SilverStripe 6 defaults `Session.cookie_samesite` to `Strict`, which **drops the session cookie on the top-level
redirect back from an off-site payment gateway**, breaking the cart and the guest order view. This module ships
the fix so every install gets it:

```yaml
SilverStripe\Control\Session:
  cookie_samesite: 'Lax'
```

(Applied except under the `test` environment, so functional tests keep their own session defaults.)

## The confirmation email

Core can send a confirmation when an order is placed and a receipt when it is paid. This module places the order *before*
the payment, so core's confirmation also goes to a customer who stops at the bank, and a customer who pays gets two emails.
Turn this on to send one confirmation per order, when the order is certain:

```yaml
SilverShop\OrderConfirmation\Email\ConfirmationEmails:
  enabled: true
```

| Payment | The customer gets |
|---|---|
| Paid online | One email, when the payment has come in: by the customer's return or the provider's message, whichever is first |
| Pending | Nothing yet. The thank-you page says that an email follows |
| Stopped, failed or cancelled | Nothing. One email when the customer pays after all |
| Reserved (pay later) | One email, when the amount is reserved. Nothing when the shop charges it |
| Bank transfer, on account, pay at pick-up (omnipay's manual methods) | One email when ordered, with what is still to pay. A short "payment received" when the shop collects the payment or marks the order as paid |
| Nothing to pay | One email when ordered |

**Core's settings.** You don't have to change them:

| Setting | With `enabled: true` |
|---|---|
| `SilverShop\Checkout\OrderProcessor.send_confirmation`, `SilverShop\Model\Order.send_receipt` | Do nothing, whatever they are set to |
| `SilverShop\Checkout\OrderProcessor.send_admin_notification` | The shop's own email about a new order is sent together with the confirmation, so not for an order that isn't paid or arranged |
| `SilverShop\Checkout\OrderEmailNotifier.bcc_confirmation_to_admin`, `bcc_receipt_to_admin` | Either one gives the shop a copy of the confirmation. The second also of "payment received" |

With `enabled: false` nothing changes: core sends what you have set.

Emails that other modules send about a status stay on. Leave "Paid" out of core's `Order.log_status`, and keep the customer's
email for "Paid" off in `silvershop-suite/order-notifications`, or the customer hears the same thing twice.

**The emails.** Core's templates and subjects: `Order_ReceiptEmail` for an order that is paid, `Order_ConfirmationEmail` for the
others. The short one is `SilverShop/OrderConfirmation/Email/PaymentReceivedEmail`; turn it off with `payment_received: false`.
All are in the language of the order and with the website's templates, also when the payment provider or somebody in the CMS
is the cause.

**Never two.** The order keeps when the confirmation was sent (`ConfirmationSent`). A process claims it in the database before
it sends, so a message and a return that arrive together give one email.

**When the mail server doesn't work,** the order and the payment are not affected: emails are sent at the end of the request,
when everything is saved. The problem is logged and shown at the order in the CMS, where a button sends the email again.
Nothing is retried by itself, except that a customer who missed the confirmation of a bank transfer gets it when the money
arrives.

**In your own code.** An order without a payment, placed by your own code, is confirmed when it is paid. To decide yourself when an
order is certain, add an extension to `ConfirmationEmails` with `updateIsCertain(bool &$isCertain, Order $order)`. To send the
confirmation now: `ConfirmationEmails::singleton()->resend($order)`. A task or job sends its emails when the script ends; in a long
one, call `ConfirmationQueue::singleton()->run()`.

### How to pay, per payment method

Bank transfer and pay at pick-up are often one method, "Manual". With omnipay 6.1 they can be two, each with its own name and text:

```yaml
SilverStripe\Omnipay\Model\Payment:
  allowed_gateways: ['BankTransfer', 'PayInStore']
SilverStripe\Omnipay\GatewayInfo:
  BankTransfer:
    gateway_class: 'Manual'
    is_manual: true
  PayInStore:
    gateway_class: 'Manual'
    is_manual: true
SilverShop\OrderConfirmation\Email\PaymentText:
  texts:
    BankTransfer: 'Transfer {amount} to NL00 BANK 0123 4567 89 within 14 days, with order number {number}.'
```

The names that customers see, and the text in other languages, go in your own lang files:

```yaml
nl:
  Gateway:
    BankTransfer: 'Overboeking'
    PayInStore: 'Betalen in de winkel'
  SilverShop\OrderConfirmation\Email\PaymentText:
    BankTransfer: 'Maak {amount} binnen 14 dagen over naar NL00 BANK 0123 4567 89, met bestelnummer {number}.'
```

The text is on the thank-you page while something is still to pay, and in the email of `silvershop-suite/storefront-components`. Core's
own email has no place for it: add `$PaymentText` inside `<% with $Order %>` in your copy of `Order_ConfirmationEmail.ss`.

## Templates & theming

The module ships **functional, unstyled** default templates so it renders correctly headless:

- `templates/SilverShop/Page/Layout/CheckoutPage_complete.ss`
- `templates/SilverShop/Page/Layout/CheckoutPage_failed.ss`
- `templates/SilverShop/OrderConfirmation/Includes/WhatsNext.ss`
- `templates/SilverShop/OrderConfirmation/Includes/CreateAccountOffer.ss`
- `templates/SilverShop/OrderConfirmation/Includes/DeliveryWindow.ss`
- `templates/SilverShop/OrderConfirmation/Includes/GiftOptions.ss`
- `templates/SilverShop/OrderConfirmation/Includes/PersonalisedLines.ss`
- `templates/SilverShop/OrderConfirmation/Email/PaymentReceivedEmail.ss` and `PaymentReceivedEmailPlain.ss`

A theme overrides any of these by shipping the same path. The `silvershop-suite/storefront` theme supplies the
designed, branded versions (status hero, progress stepper, `badge--status-pending`, the account-creation offer).

The page only mentions an email when there is one. Your own template can do the same with `$Order.ConfirmationEmailState`: `sent`,
`sending` (right now, by another process), `later` (when the payment is confirmed) or `none`. It also works with the emails left to core.

### What the customer chose in the checkout

The confirmation shows the choices other suite modules store on the order, each only when that module is
installed (no dependency; without it the block renders nothing):

| Shown | From | Where | Order method |
|---|---|---|---|
| Chosen delivery or pick-up time (date and time window, or "as soon as possible") | `silvershop-suite/delivery-scheduling` (pick-up wording with `silvershop-suite/click-and-collect`) | Delivery section, success and pending | `ConfirmationDeliveryWindow()`, `ConfirmationIsPickup()` |
| Gift wrapping, To / From and the gift message, through that module's `GiftDetails` include | `silvershop-suite/gift-wrap` | Delivery section, success and pending | `ConfirmationHasGift()` |
| Personalisation per line (e.g. an engraving), through that module's `PersonalisationLineSummary` include | `silvershop-suite/personalisation` | Under the order lines, on every state and on the failed page | `ConfirmationPersonalisedLines()` |

The three includes take the order as scope, so a theme's own confirmation or account order view can use them too:

```ss
<% with $Order %>
    <% include SilverShop\OrderConfirmation\Includes\DeliveryWindow %>
    <% include SilverShop\OrderConfirmation\Includes\GiftOptions %>
    <% include SilverShop\OrderConfirmation\Includes\PersonalisedLines %>
<% end_with %>
```

The gift and personalisation blocks also check that the other module's include template can be found, because
including a missing template throws and would break the page.

## How it hooks in (no core fork)

| Piece | Hook |
|---|---|
| Unified landing | `Order::updateLink()` (core calls `$this->extend('updateLink', $link)` in `Order::Link()`) |
| Reference + guest token at initiation | `Order.place_before_payment: true` + `Order::onBeforeWrite()` (token as the order leaves `Cart`) |
| `complete` / `failed` / `status` actions | `ConfirmationControllerExtension` on `CheckoutPageController` |
| Immediate-error routing to the failed page | `CheckoutPageController::processPaymentResponse()` (the documented `PaymentForm` hook) |
| Pending re-check | `status` JSON endpoint + a capped JS poller (and a no-JS `<meta refresh>` fallback) |
| Moment of the confirmation email | `Order::onPlaceOrder()`, `onStatusChange()` and `onPaid()`, the status of a `Payment`, and a middleware that sends at the end of the request |
| Pending status badge | `Order::getDisplayStatus()` (display-only: `Unpaid` + pending payment → `pending`) |

## Licence

BSD-3-Clause.

## Credits

Built and maintained by **Remy Vaartjes** (<remy@xd.nl>) — part of the **SilverShop-Suite**.
