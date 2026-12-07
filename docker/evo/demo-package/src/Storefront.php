<?php

namespace EvoShopDemo;

use Elcreator\aFina\SCommerce\Payments\CheckoutPayments;
use Illuminate\Support\Facades\DB;
use Seiger\sCommerce\Facades\sCart;
use Seiger\sCommerce\Facades\sCheckout;
use Seiger\sCommerce\Facades\sCommerce;
use Seiger\sCommerce\Models\sOrder;
use Seiger\sCommerce\Models\sProduct;
use Seiger\sCommerce\Payment\PaymentFlow;
use Seiger\sCommerce\Services\OrderReferenceFormatter;

/**
 * Read model for the Latte storefront (views/shop-*.latte): plain arrays, so the templates hold
 * markup only. Every call goes through sCommerce's own services (catalogue, cart, checkout,
 * payments ledger); nothing here changes an order.
 */
final class Storefront
{
    /** Flat delivery fields of a courier order (the courier has no field of its own for them), from the customer's address. */
    public const DELIVERY_ADDRESS = ['zip', 'country'];

    /** Pages of the storefront by alias, created by the seed. */
    public function url(string $alias): string
    {
        $id = (int) DB::table('site_content')->where('alias', $alias)->where('deleted', 0)->value('id');

        return $id > 0 ? (string) evo()->makeUrl($id) : '/';
    }

    /** @return list<array{id: int, title: string, url: string, intro: string, active: bool}> */
    public function categories(): array
    {
        $current = (int) (evo()->documentIdentifier ?? 0);
        $root = (int) sCommerce::config('basic.catalog_root', 1);

        return DB::table('site_content')->where('parent', $root)->where('published', 1)->where('deleted', 0)
            ->where('template', (int) DB::table('site_templates')->where('templatealias', 'shop-category')->value('id'))
            ->orderBy('menuindex')->get(['id', 'pagetitle', 'introtext'])
            ->map(fn ($c) => ['id' => (int) $c->id, 'title' => (string) $c->pagetitle, 'url' => (string) evo()->makeUrl($c->id),
                'intro' => (string) $c->introtext, 'active' => (int) $c->id === $current])->all();
    }

    /** @return list<array<string, mixed>> published products, of one category or all */
    public function products(?int $category = null, int $limit = 48): array
    {
        $query = sProduct::query()->where('published', 1)->orderBy('id');
        if ($category !== null) {
            $query->whereIn('id', DB::table('s_product_category')->where('category', $category)->pluck('product'));
        }

        return $query->limit($limit)->get()->map(fn (sProduct $p) => $this->card($p))->all();
    }

    /** @return array<string, mixed>|null the product of the current product page */
    public function currentProduct(): ?array
    {
        $id = (int) evo()->getPlaceholder('product');
        $product = $id > 0 ? sProduct::query()->find($id) : null;

        return $product ? $this->card($product, true) : null;
    }

    /** @return array<string, mixed> */
    private function card(sProduct $p, bool $full = false): array
    {
        $text = DB::table('s_product_translates')->where('product', $p->id)->whereIn('lang', ['base', 'en'])->first();
        $virtual = (int) $p->mode === sProduct::MODE_VIRTUAL;
        $card = [
            'id' => (int) $p->id,
            'sku' => (string) $p->sku,
            'title' => (string) ($text->pagetitle ?? $p->sku),
            'intro' => (string) ($text->introtext ?? ''),
            'price' => $this->money((float) $p->price_regular),
            'priceValue' => (float) $p->price_regular,
            'url' => (string) $p->link,
            'cover' => $p->cover ? (string) $p->coverSrc : '/assets/shop/placeholder.svg',
            'virtual' => $virtual,
            'variants' => Variants::of((string) $p->sku),
        ];
        if ($full) {
            $card['content'] = (string) ($text->content ?? '');
            $card['gallery'] = DB::table('s_galleries')->where('item_type', 'product')->where('parent', $p->id)->orderBy('position')
                ->pluck('file')->map(fn ($f) => str_starts_with((string) $f, 'assets/') ? '/' . $f : "/assets/sgallery/product/{$p->id}/$f")->all();
        }

        return $card;
    }

    public function money(float $amount, string $currency = 'EUR'): string
    {
        return number_format($amount, 2, '.', ' ') . ' ' . ($currency === 'EUR' ? '€' : $currency);
    }

    /** @return array{items: list<array<string, mixed>>, count: int, total: string, totalValue: float} */
    public function cart(): array
    {
        $cart = sCart::getMiniCart();
        $items = [];
        foreach ($cart['items'] ?? [] as $item) {
            $optionId = (int) ($item['option_id'] ?? 0);
            $variant = Variants::forOption((string) ($item['product_sku'] ?? $item['sku'] ?? ''), $optionId);
            $cover = (string) ($item['coverSrc'] ?? '');
            $items[] = [
                'id' => (int) ($item['id'] ?? 0),
                'optionId' => $optionId,
                'title' => (string) ($item['title'] ?? $item['sku'] ?? ''),
                'variant' => $variant['label'] ?? null,
                // The line SKU after sCommerce.ResolveLineIdentity: a towel colour has its own.
                'sku' => (string) ($item['sku'] ?? ''),
                'quantity' => (int) ($item['quantity'] ?? 1),
                'price' => $this->money((float) ($item['priceAsFloat'] ?? 0)),
                'sum' => $this->money((float) ($item['sumAsFloat'] ?? 0)),
                'cover' => $cover !== '' ? $cover : '/assets/shop/placeholder.svg',
                'link' => !empty($item['link']) ? (string) $item['link'] : '#',
                'virtual' => !($item['requires_shipping'] ?? true),
            ];
        }

        return ['items' => $items, 'count' => array_sum(array_column($items, 'quantity')),
            'total' => $this->money((float) ($cart['totalSum'] ?? 0)), 'totalValue' => (float) ($cart['totalSum'] ?? 0)];
    }

    /** Prepares the checkout session (sCheckout::initCheckout) and returns what the form needs. */
    public function checkout(): array
    {
        $cart = sCart::getMiniCart();
        if (($cart['items'] ?? []) === []) {
            return ['empty' => true];
        }
        $data = sCheckout::initCheckout();
        $deliveries = $data['requiresDelivery'] ? sCheckout::getDeliveries() : [];
        // getDeliveries() carries no price: read the flat cost of each method.
        $costs = DB::table('s_delivery_methods')->pluck('cost', 'name')->all();
        // aFina marks a method whose connection cannot take payments as available: false; never offer it.
        $payments = array_values(array_filter(sCheckout::getPayments(), static fn ($p) => ($p['available'] ?? true) !== false));

        return ['empty' => false, 'user' => $data['user'], 'requiresDelivery' => (bool) $data['requiresDelivery'],
            'deliveries' => array_map(fn ($d) => $d + ['costText' => self::costText($costs[$d['name'] ?? ''] ?? $d['cost'] ?? 0, $this->money(...))], $deliveries),
            'payments' => $payments, 'testMode' => $this->testMode()];
    }

    /** "free" or the money text of a delivery cost. */
    public static function costText(mixed $cost, callable $money): string
    {
        return (float) $cost > 0 ? $money((float) $cost) : 'free';
    }

    /** Whether the signed-in customer is a trusted test customer (their orders are test orders). */
    public function testMode(): bool
    {
        return TestUsers::emailOf((int) evo()->getLoginUserID('web')) !== null;
    }

    /** @return array{id: int, name: string, email: string}|null */
    public function user(): ?array
    {
        $id = (int) evo()->getLoginUserID('web');
        if ($id < 1) {
            return null;
        }
        $attributes = DB::table('user_attributes')->where('internalKey', $id)->first();

        return ['id' => $id, 'name' => (string) ($attributes->fullname ?? ''), 'email' => (string) ($attributes->email ?? '')];
    }

    /**
     * The order this session just placed ($_SESSION['orderNumber'], set by sCheckout), or the one whose
     * identifier the payment return URL carries (status only: gift card codes stay with the session).
     */
    public function lastOrder(): ?array
    {
        $identifier = (string) ($_GET['order'] ?? '');
        if ($identifier !== '') {
            return $this->orderByIdentifier($identifier);
        }
        $id = (int) ($_SESSION['orderNumber'] ?? 0);
        $order = $id > 0 ? sOrder::query()->find($id) : null;

        return $order ? $this->order($order) : null;
    }

    /** @return list<array<string, mixed>> the signed-in customer's orders, newest first */
    public function orders(): array
    {
        $id = (int) evo()->getLoginUserID('web');

        return $id < 1 ? [] : sOrder::query()->where('user_id', $id)->orderByDesc('id')->limit(20)->get()
            ->map(fn (sOrder $o) => $this->order($o))->all();
    }

    /** @return array<string, mixed> */
    public function order(sOrder $order): array
    {
        $summary = (new PaymentFlow())->summary($order);
        $outstanding = $summary->outstandingMinor() / 100;
        $payments = DB::table('s_order_payments')->where('order_id', $order->id)->orderBy('id')->get()
            ->map(fn ($p) => ['provider' => (string) $p->provider, 'status' => (string) $p->status,
                'amount' => $this->money((float) $p->amount, (string) ($p->currency ?: 'EUR'))])->all();
        $lines = array_map(fn ($l) => ['title' => (string) ($l['title'] ?? $l['sku'] ?? ''), 'sku' => (string) ($l['sku'] ?? ''),
            'quantity' => (int) ($l['quantity'] ?? 1), 'sum' => $this->money((float) ($l['sumAsFloat'] ?? 0))], (array) $order->products);
        $promo = $order->meta['avoucher']['promo'] ?? null;

        return [
            'id' => (int) $order->id,
            'identifier' => (string) $order->identifier,
            'number' => OrderReferenceFormatter::referenceWithPrefix($order->reference) ?? ('#' . $order->id),
            'date' => (string) $order->created_at,
            'total' => $this->money((float) $order->cost, (string) $order->currency),
            'paid' => $summary->outstandingMinor() <= 0 && $summary->capturedMinor > 0,
            'outstanding' => $outstanding,
            'outstandingText' => $this->money($outstanding, (string) $order->currency),
            'payments' => $payments,
            'lines' => $lines,
            'delivery' => (string) ($order->delivery_info['title'] ?? $order->delivery_info['method'] ?? ''),
            'deliveryCost' => (float) ($order->delivery_info['cost'] ?? 0) > 0 ? $this->money((float) $order->delivery_info['cost']) : null,
            'discount' => is_array($promo) && isset($promo['total']) ? $this->money((float) $promo['total'] / (($promo['minor'] ?? false) ? 100 : 1)) : null,
            'test' => ($order->meta['integration']['environment'] ?? 'live') === 'test',
            'paymentMessage' => (string) ($order->payment_info['message'] ?? ''),
            'paymentCode' => (string) ($order->payment_info['error_code'] ?? ''),
        ];
    }

    /**
     * The order's latest aFina payment for the thank-you page (status and pending_stage: a submitted
     * SEPA debit is `processing`, a payment page left before the end `awaiting_customer`), or null.
     *
     * @return array{payment_id: string, method: string, kind: string, status: string, pending_stage: ?string}|null
     */
    public function payment(string $identifier): ?array
    {
        $payments = CheckoutPayments::class;

        return $identifier !== '' && app()->bound($payments) ? app($payments)->orderPayment($identifier) : null;
    }

    /** An order for its pay page, by its identifier (the capability sCommerce's own pay links use). */
    public function orderByIdentifier(string $identifier): ?array
    {
        $order = $identifier !== '' ? sOrder::query()->where('identifier', $identifier)->whereNull('deleted_at')->first() : null;

        return $order ? $this->order($order) : null;
    }

    /** @return list<array<string, mixed>> methods that can pay the rest of an order (the gift card is entered at checkout) */
    public function payMethods(): array
    {
        return array_values(array_filter(sCheckout::getPayments(), static fn ($p) => ($p['available'] ?? true) !== false
            && !str_contains(strtolower((string) ($p['name'] ?? '') . ' ' . ($p['key'] ?? '')), 'giftcard')));
    }

    /** A local path to return to after signing in; anything else is the account page. */
    public function returnPath(): string
    {
        $path = (string) ($_GET['return'] ?? '');

        return preg_match('~^/[a-z0-9/_-]*$~', $path) ? $path : '/account/';
    }

    /** CSRF token of the session, for the storefront forms and scripts. */
    public function token(): string
    {
        return function_exists('csrf_token') ? (string) csrf_token() : '';
    }
}
