<?php

namespace EvoShopDemo;

use Illuminate\Support\Facades\DB;

/** The stand's trusted test customers (`demoStand.test_users`, e-mail addresses). */
final class TestUsers
{
    /** The e-mail of a trusted test customer, or null for everyone else (and for guests). */
    public static function emailOf(int $userId): ?string
    {
        if ($userId < 1) {
            return null;
        }
        $email = DB::table('user_attributes')->where('internalKey', $userId)->value('email');

        return self::trusted(is_string($email) ? $email : null, (array) config('cms.settings.demoStand.test_users', []));
    }

    /** @param list<string> $trusted @return string|null the e-mail when it is on the list (case-insensitive) */
    public static function trusted(?string $email, array $trusted): ?string
    {
        $trusted = array_map(static fn ($e) => strtolower(trim((string) $e)), $trusted);

        return $email !== null && $email !== '' && in_array(strtolower(trim($email)), $trusted, true) ? $email : null;
    }
}
