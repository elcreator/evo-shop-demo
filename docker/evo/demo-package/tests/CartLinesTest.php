<?php

namespace EvoShopDemo\Tests;

use EvoShopDemo\CartLines;
use PHPUnit\Framework\TestCase;

final class CartLinesTest extends TestCase
{
    private const ITEMS = [
        ['id' => 7, 'option_id' => 1, 'quantity' => 2],
        ['id' => 7, 'option_id' => 2, 'quantity' => 1],
        ['id' => 7, 'option_id' => 3, 'quantity' => 4],
        ['id' => 9, 'option_id' => 0, 'quantity' => 1],
    ];

    /** Removing one towel colour keeps the other colours with their quantities. */
    public function testKeepsTheOtherOptionsOfTheProduct(): void
    {
        self::assertSame([1 => 2, 3 => 4], CartLines::remaining(self::ITEMS, 7, 2));
    }

    public function testProductWithoutOptionsLeavesNothing(): void
    {
        self::assertSame([], CartLines::remaining(self::ITEMS, 9, 0));
    }

    public function testOtherProductsAreNotTouched(): void
    {
        self::assertSame([], CartLines::remaining(self::ITEMS, 5, 1));
    }

    public function testQuantityIsAtLeastOne(): void
    {
        self::assertSame([2 => 1], CartLines::remaining([['id' => 7, 'option_id' => 1], ['id' => 7, 'option_id' => 2, 'quantity' => 0]], 7, 1));
    }
}
