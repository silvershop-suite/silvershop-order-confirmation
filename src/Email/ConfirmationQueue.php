<?php

declare(strict_types=1);

namespace SilverShop\OrderConfirmation\Email;

use Psr\Log\LoggerInterface;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Control\Middleware\HTTPMiddleware;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\Core\Injector\Injector;
use Throwable;

/**
 * The orders of this request that may need an email. They are handled when the request is done: the order and its
 * payment are saved then, so an email never tells about an order that doesn't exist, and a problem with the mail server
 * can't undo anything. The customer's next page already knows whether the email was sent.
 *
 * Outside a request (a task, a job) they are handled when the script ends, or when it calls
 * `ConfirmationQueue::singleton()->run()`.
 */
class ConfirmationQueue implements HTTPMiddleware
{
    use Injectable;

    /** @var array<int, int> */
    private array $orderIDs = [];

    /** A request can start another one, e.g. to make a static page. */
    private int $depth = 0;

    private static bool $isRegistered = false;

    public function add(int $orderID): void
    {
        if ($orderID <= 0) {
            return;
        }
        $this->orderIDs[$orderID] = $orderID;

        if (!self::$isRegistered) {
            self::$isRegistered = true;
            register_shutdown_function(static fn () => static::singleton()->run());
        }
    }

    public function process(HTTPRequest $request, callable $delegate): HTTPResponse
    {
        $this->depth++;
        try {
            return $delegate($request);
        } finally {
            $this->depth--;
            if ($this->depth === 0) {
                static::singleton()->run();
            }
        }
    }

    public function run(): void
    {
        while ($this->orderIDs !== []) {
            $orderID = (int) array_shift($this->orderIDs);
            try {
                if (ConfirmationEmails::isEnabled()) {
                    ConfirmationEmails::singleton()->handle($orderID);
                }
            } catch (Throwable $throwable) {
                Injector::inst()->get(LoggerInterface::class)->error(
                    'The emails of the order with ID ' . $orderID . ' were not handled: ' . $throwable->getMessage(),
                    ['exception' => $throwable]
                );
            }
        }
    }
}
