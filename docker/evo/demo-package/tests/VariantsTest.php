<?php

namespace EvoShopDemo\Tests;

use EvoShopDemo\Variants;
use PHPUnit\Framework\TestCase;

final class VariantsTest extends TestCase
{
    public function testTowelOptionsBecomeVariantSkus(): void
    {
        self::assertSame('HOME-TOWEL-SAGE', Variants::forOption('HOME-TOWEL', 1)['sku']);
        self::assertSame('HOME-TOWEL-SAND', Variants::forOption('HOME-TOWEL', 2)['sku']);
        self::assertSame('HOME-TOWEL-WHITE', Variants::forOption('HOME-TOWEL', 3)['sku']);
    }

    public function testSkuIsCaseInsensitive(): void
    {
        self::assertCount(3, Variants::of('home-towel'));
    }

    public function testOtherProductsAndUnknownOptionsHaveNoVariant(): void
    {
        self::assertSame([], Variants::of('HOME-MUG'));
        self::assertNull(Variants::forOption('HOME-MUG', 1));
        self::assertNull(Variants::forOption('HOME-TOWEL', 0));
        self::assertNull(Variants::forOption('HOME-TOWEL', 9));
    }
}
