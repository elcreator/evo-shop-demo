<?php

namespace EvoShopDemo;

/**
 * Colour variants as cart options. sCommerce 1.4 has no variable product type; a cart line keeps
 * the option id it was added with, and `sCommerce.ResolveLineIdentity` turns it into the variant
 * SKU that aFina and Dolibarr see (HOME-TOWEL option 2 -> HOME-TOWEL-SAND).
 */
final class Variants
{
    public const OPTIONS = [
        'HOME-TOWEL' => [
            1 => ['label' => 'Sage', 'sku' => 'HOME-TOWEL-SAGE', 'swatch' => '#9caf88'],
            2 => ['label' => 'Sand', 'sku' => 'HOME-TOWEL-SAND', 'swatch' => '#d8c3a5'],
            3 => ['label' => 'Chalk white', 'sku' => 'HOME-TOWEL-WHITE', 'swatch' => '#f4f1ea'],
        ],
    ];

    /** @return array<int, array{label: string, sku: string, swatch: string}> */
    public static function of(string $sku): array
    {
        return self::OPTIONS[strtoupper($sku)] ?? [];
    }

    /** @return array{label: string, sku: string, swatch: string}|null */
    public static function forOption(string $sku, int $optionId): ?array
    {
        return self::of($sku)[$optionId] ?? null;
    }
}
