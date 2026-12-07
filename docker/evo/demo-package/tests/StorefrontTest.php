<?php

namespace EvoShopDemo\Tests;

use EvoShopDemo\Storefront;
use PHPUnit\Framework\TestCase;

final class StorefrontTest extends TestCase
{
    protected function tearDown(): void
    {
        unset($_GET['return']);
    }

    public function testReturnPathKeepsLocalPaths(): void
    {
        $_GET['return'] = '/checkout/';
        self::assertSame('/checkout/', (new Storefront())->returnPath());
    }

    /** Open redirects and markup fall back to the account page. */
    public function testReturnPathRefusesOtherTargets(): void
    {
        foreach (['https://evil.example/', '//evil.example/', '/a"onmouseover=x', 'checkout', ''] as $value) {
            $_GET['return'] = $value;
            self::assertSame('/account/', (new Storefront())->returnPath(), $value);
        }
    }

    public function testCostText(): void
    {
        $money = static fn (float $v): string => number_format($v, 2) . ' EUR';
        self::assertSame('3.90 EUR', Storefront::costText('3.90', $money));
        self::assertSame('free', Storefront::costText('0.00', $money));
        self::assertSame('free', Storefront::costText(null, $money));
    }

    public function testDeliveryAddressFields(): void
    {
        self::assertSame(['address', 'city', 'zip', 'country'], Storefront::DELIVERY_ADDRESS);
    }

    public function testMoney(): void
    {
        self::assertSame('1 234.50 €', (new Storefront())->money(1234.5));
        self::assertSame('9.00 CZK', (new Storefront())->money(9, 'CZK'));
    }
}
