<?php

namespace App\Security;

final class TokenGenerator
{
    /** Token crittograficamente sicuro di 10 caratteri esadecimali (40 bit). */
    public static function generate(): string
    {
        return bin2hex(random_bytes(5));
    }
}
