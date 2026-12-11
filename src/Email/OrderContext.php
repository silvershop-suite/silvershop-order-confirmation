<?php

declare(strict_types=1);

namespace SilverShop\OrderConfirmation\Email;

use SilverShop\Model\Order;
use SilverStripe\Admin\LeftAndMain;
use SilverStripe\i18n\i18n;
use SilverStripe\Versioned\Versioned;
use SilverStripe\View\Requirements;
use SilverStripe\View\Requirements_Backend;
use SilverStripe\View\SSViewer;

/**
 * Makes an email the same whoever causes it: the customer, the payment provider or somebody in the CMS. In the language
 * of the order, with the published texts, and with the templates of the website instead of those of the CMS.
 */
final class OrderContext
{
    /**
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public static function run(Order $order, callable $callback): mixed
    {
        $themes = SSViewer::get_themes();
        $requirements = Requirements::backend();
        $site = SSViewer::config()->uninherited('themes');
        $cms = (array) LeftAndMain::config()->uninherited('admin_themes');
        // Another module can have added to the themes of the CMS.
        $isFromCMS = $site && $cms !== [] && array_diff($cms, $themes) === [];
        if ($isFromCMS) {
            SSViewer::set_themes($site);
        }
        // Making an email empties the list of stylesheets and scripts of the page, and an error leaves it empty.
        Requirements::set_backend(Requirements_Backend::create());

        try {
            return Versioned::withVersionedMode(static function () use ($order, $callback): mixed {
                Versioned::set_stage(Versioned::LIVE);

                return self::inLanguage((string) $order->Locale, $callback);
            });
        } finally {
            Requirements::set_backend($requirements);
            if ($isFromCMS) {
                SSViewer::set_themes($themes);
            }
        }
    }

    /**
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    private static function inLanguage(string $locale, callable $callback): mixed
    {
        if ($locale === '') {
            return $callback();
        }

        $fluent = 'TractorCow\\Fluent\\State\\FluentState';
        if (class_exists($fluent)) {
            return $fluent::singleton()->withState(static function ($state) use ($locale, $callback): mixed {
                $state->setLocale($locale);

                return i18n::with_locale($locale, $callback);
            });
        }

        return i18n::with_locale($locale, $callback);
    }
}
