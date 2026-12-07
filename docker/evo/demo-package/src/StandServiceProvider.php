<?php

namespace EvoShopDemo;

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * The stand's own glue, configured by `core/custom/config/cms/settings/demoStand.php` (written by
 * the demo entrypoint):
 *
 * - trusted test checkouts: sCommerce asks `sCommerce.ResolveCheckoutContext` listeners whether a
 *   checkout is live or test, and no package answers it, so the stand marks the orders of its test
 *   customers (Jana) as test orders, with her address as the only order mail recipient;
 * - towel colours: cart option ids of a product become variant SKUs (`sCommerce.ResolveLineIdentity`);
 * - the Storefront helper the Latte templates call, and a sign-out link for customers;
 * - until aFina binds it, the binding of aFina's InternalPayments that aVoucher's gift card needs.
 */
final class StandServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(Storefront::class, static fn () => new Storefront());

        // aFina (K21 to K25) binds Finance\InternalPayments, a class that does not exist, instead of
        // Finance\Internal\InternalPayments; aVoucher then finds no binding and leaves the gift card
        // payment unwired. Remove once aFina binds the right class.
        $internal = 'Elcreator\aFina\Finance\Internal\InternalPayments';
        if (class_exists($internal) && !$this->app->bound($internal)) {
            $this->app->singleton($internal);
        }
    }

    public function boot(): void
    {
        Route::middleware('web')->get('shop/logout', static function () {
            if (evo()->getLoginUserID('web')) {
                \UserManager::logout(['context' => 'web']);
            }

            return redirect('/');
        });

        Event::listen('sCommerce.ResolveCheckoutContext', static function (array $payload): void {
            $actor = (int) ($payload['context']['actorId'] ?? 0);
            $email = TestUsers::emailOf($actor);
            if ($email !== null) {
                $payload['context']['environment'] = 'test';
                $payload['context']['testRecipients'] = [$email];
            }
        });

        Event::listen('sCommerce.ResolveLineIdentity', static function (array $payload): void {
            $variant = Variants::forOption((string) ($payload['product']->sku ?? ''), (int) ($payload['optionId'] ?? 0));
            if ($variant !== null) {
                $payload['identity']['sku'] = $variant['sku'];
            }
        });
    }
}
