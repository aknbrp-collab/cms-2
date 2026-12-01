<?php

namespace App\Models;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Throwable;

/**
 * An application-wide setting (key → value), cached. Secrets are written
 * encrypted with writeSecret() and read back with readSecret().
 *
 * @property string $key
 * @property string|null $value
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['key', 'value'])]
class AppSetting extends Model
{
    public const CACHE_KEY = 'cms:app-settings';

    protected $primaryKey = 'key';

    protected $keyType = 'string';

    public $incrementing = false;

    /**
     * Every setting, cached. Empty when the table does not exist yet (fresh
     * install, before migrating).
     *
     * @return array<string, string|null>
     */
    public static function values(): array
    {
        try {
            /** @var array<string, string|null> */
            return Cache::rememberForever(self::CACHE_KEY, fn () => static::query()->pluck('value', 'key')->all());
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * The stored value, or null when the setting was never saved.
     */
    public static function read(string $key): ?string
    {
        return self::values()[$key] ?? null;
    }

    public static function readSecret(string $key): ?string
    {
        $stored = self::read($key);

        if ($stored === null || $stored === '') {
            return null;
        }

        try {
            return Crypt::decryptString($stored);
        } catch (DecryptException) {
            return null;
        }
    }

    public static function write(string $key, ?string $value): void
    {
        static::query()->updateOrCreate(['key' => $key], ['value' => $value]);
        Cache::forget(self::CACHE_KEY);
    }

    public static function writeSecret(string $key, ?string $value): void
    {
        self::write($key, $value === null || $value === '' ? null : Crypt::encryptString($value));
    }
}
