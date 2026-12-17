<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;

class FamilyCache
{
    /**
     * Get the current cache version for a family, initializing atomically if missing.
     */
    public static function version(string $familyId): int
    {
        $key = self::versionKey($familyId);
        $seed = self::newSeed();

        Cache::add($key, $seed);

        return (int) Cache::get($key, $seed);
    }

    /**
     * Build a versioned, family-scoped cache key.
     */
    public static function key(string $familyId, string $suffix): string
    {
        return "family:{$familyId}:v".self::version($familyId).":{$suffix}";
    }

    /**
     * Atomically advance a family's cache version to invalidate all family-scoped caches.
     */
    public static function bump(string $familyId): int
    {
        $key = self::versionKey($familyId);
        $seed = self::newSeed();

        Cache::add($key, $seed);

        return (int) Cache::increment($key);
    }

    /**
     * Generate a collision-resistant positive integer seed for a new version counter.
     */
    protected static function newSeed(): int
    {
        return random_int(1_000_000, 999_999_999_999);
    }

    /**
     * Get the cache key storing a family's current version counter.
     */
    protected static function versionKey(string $familyId): string
    {
        return "family:{$familyId}:v";
    }
}
