<?php

namespace App\Support;

use App\Models\AuditLog;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Admin-editable platform settings, persisted in the `settings` table and cached.
 * Unknown / unset keys fall back to the defaults below, so a fresh install
 * (or a database without the table yet) behaves safely.
 */
class Settings
{
    /** When OFF (default) buyers pay sellers directly, outside neaby, for item orders. */
    public const BUYER_SELLER_PAYMENTS = 'payments.buyer_seller_on_platform';

    public const DEFAULTS = [
        self::BUYER_SELLER_PAYMENTS => false,
    ];

    private const CACHE_KEY = 'neaby.settings.v1';

    public static function all(): array
    {
        try {
            $stored = Cache::rememberForever(self::CACHE_KEY, fn () => Schema::hasTable('settings')
                ? Setting::query()->pluck('value', 'key')->all()
                : []);
        } catch (Throwable) {
            $stored = [];
        }

        return array_replace(self::DEFAULTS, $stored);
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        return self::all()[$key] ?? $default ?? (self::DEFAULTS[$key] ?? null);
    }

    public static function set(string $key, mixed $value, ?User $actor = null): void
    {
        $before = self::get($key);
        Setting::query()->updateOrCreate(['key' => $key], ['value' => $value, 'updated_by' => $actor?->id]);
        self::flush();
        if ($before !== $value) {
            AuditLog::create([
                'actor_id' => $actor?->id, 'action' => 'setting.updated', 'subject_type' => null, 'subject_id' => null,
                'meta' => ['key' => $key, 'from' => $before, 'to' => $value],
            ]);
        }
    }

    public static function flush(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    /**
     * Item purchases (buyer → seller) are charged on neaby only when an admin turns this on.
     * Platform fees (promotions, memberships, reseller / supplier plans) are not affected.
     */
    public static function buyerSellerPaymentsOnPlatform(): bool
    {
        return (bool) self::get(self::BUYER_SELLER_PAYMENTS, false);
    }
}
