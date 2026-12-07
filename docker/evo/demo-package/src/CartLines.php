<?php

namespace EvoShopDemo;

use Seiger\sCommerce\Facades\sCart;

/**
 * Removes one cart line. sCommerce's remove-from-cart takes a product id only and drops every
 * option of it (all towel colours), so the stand rebuilds the product's other lines after removing
 * it, with their quantities, through sCommerce's own cart calls.
 */
final class CartLines
{
    /**
     * The options of $productId that stay when its line $optionId goes.
     *
     * @param iterable<array<string, mixed>> $items mini cart items (id, option_id, quantity)
     * @return array<int, int> option id => quantity
     */
    public static function remaining(iterable $items, int $productId, int $optionId): array
    {
        $keep = [];
        foreach ($items as $item) {
            $option = (int) ($item['option_id'] ?? 0);
            if ((int) ($item['id'] ?? 0) === $productId && $option !== $optionId) {
                $keep[$option] = max(1, (int) ($item['quantity'] ?? 1));
            }
        }

        return $keep;
    }

    /** @return array{success: bool, message?: string, miniCart?: array} */
    public static function remove(int $productId, int $optionId): array
    {
        if ($productId < 1) {
            return ['success' => false, 'message' => 'No product given.'];
        }
        $keep = self::remaining(sCart::getMiniCart()['items'] ?? [], $productId, $optionId);
        $removed = sCart::removeProduct($productId);
        if (!($removed['success'] ?? false)) {
            return $removed;
        }
        // The request carries `product` and `option`, not sCart's own `productId`/`optionId`, which addProduct would prefer.
        foreach ($keep as $option => $quantity) {
            $added = sCart::addProduct($productId, $option, $quantity, 'quantity');
            if (!($added['success'] ?? false)) {
                return $added;
            }
        }

        return ['success' => true, 'miniCart' => sCart::getMiniCart()];
    }
}
