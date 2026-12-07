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

    public function testMoney(): void
    {
        self::assertSame('1 234.50 €', (new Storefront())->money(1234.5));
        self::assertSame('9.00 CZK', (new Storefront())->money(9, 'CZK'));
    }
}
