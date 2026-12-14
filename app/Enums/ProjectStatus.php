<?php

namespace App\Enums;

enum ProjectStatus: string
{
    case Active = 'active';
    case Building = 'building';
    case Suspended = 'suspended';
    case Error = 'error';
    case Unpaid = 'unpaid';

    /** @return string[] */
    public static function values(): array
    {
        return array_map(fn (self $case) => $case->value, self::cases());
    }

    /** Status project yang menempati slot kuota paket (akan segera aktif). */
    public static function occupyingQuota(): array
    {
        return [self::Active->value, self::Building->value];
    }

    /** Status project tertahan yang bisa diaktifkan kembali setelah pembayaran. */
    public static function reactivatable(): array
    {
        return [self::Suspended->value, self::Unpaid->value];
    }
}
