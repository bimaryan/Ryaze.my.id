<?php

namespace App\Enums;

enum HostingPlan: string
{
    case Free = 'free';
    case Starter = 'starter';
    case Pro = 'pro';
    case Business = 'business';

    /** @return string[] */
    public static function values(): array
    {
        return array_map(fn (self $case) => $case->value, self::cases());
    }

    /** @return string[] Plan berbayar yang bisa dibeli (selain free). */
    public static function purchasableValues(): array
    {
        return [self::Starter->value, self::Pro->value, self::Business->value];
    }

    public function isPurchasable(): bool
    {
        return $this !== self::Free;
    }
}
