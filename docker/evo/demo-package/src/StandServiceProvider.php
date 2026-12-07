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
 * - the courier's zip and country as flat delivery fields (`sCommerce.CheckoutValidationRules`);
 * - the Storefront helper the Latte templates call, and a sign-out link for customers;
 * - removing a single cart line (one towel colour): `POST shop/cart/remove-line` (CartLines).
 */
final class StandServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(Storefront::class, static fn () => new Storefront());
    }

    public function boot(): void
    {
        Route::middleware('web')->get('shop/logout', static function () {
            if (evo()->getLoginUserID('web')) {
                \UserManager::logout(['context' => 'web']);
            }

            return redirect('/');
        });

        Route::middleware('web')->post('shop/cart/remove-line', static function () {
            $result = CartLines::remove(request()->integer('product'), request()->integer('option'));

            return response()->json($result, $result['success'] ? 200 : 422);
        });

        Event::listen('sCommerce.ResolveCheckoutContext', static function (array $payload): void {
            $actor = (int) ($payload['context']['actorId'] ?? 0);
            $email = TestUsers::emailOf($actor);
            if ($email !== null) {
                $payload['context']['environment'] = 'test';
                $payload['context']['testRecipients'] = [$email];
            }
        });

        // The street and city go in sCommerce's own courier fields (delivery.courier.*), which aFina lifts
        // into the order snapshot. The courier has no zip or country field, and sCommerce keeps only the
        // checkout keys it has rules for, so those two stay flat with rules of their own.
        Event::listen('sCommerce.CheckoutValidationRules', static function (array $payload): void {
            foreach (Storefront::DELIVERY_ADDRESS as $key) {
                $payload['rules']['delivery.' . $key] ??= 'nullable|string|max:255';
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
