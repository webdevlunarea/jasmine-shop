<?php

namespace App\Services;

final class FlashSalePricing
{
    /** @return array{sale_price:int, discount_percent:int, configured_discount_percent:int, minimum_price:int} */
    public static function calculate(int $regularPrice, int $discountPercent, int $minimumPrice = 0, int $existingDiscountPercent = 0): array
    {
        $regularPrice = max(0, $regularPrice);
        $discountPercent = min(99, max(0, $discountPercent));
        $minimumPrice = min($regularPrice, max(0, $minimumPrice));
        $discountedPrice = (int)round($regularPrice * (100 - $discountPercent) / 100);
        $existingDiscountPercent = min(100, max(0, $existingDiscountPercent));
        $existingSalePrice = (int)round($regularPrice * (100 - $existingDiscountPercent) / 100);
        $salePrice = min($existingSalePrice, max($discountedPrice, $minimumPrice));

        return [
            'sale_price' => $salePrice,
            'discount_percent' => $regularPrice > 0 ? (int)round(($regularPrice - $salePrice) * 100 / $regularPrice) : 0,
            'configured_discount_percent' => $discountPercent,
            'minimum_price' => $minimumPrice,
        ];
    }
}
