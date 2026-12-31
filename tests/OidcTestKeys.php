<?php

declare(strict_types=1);

namespace App\Tests;

use Jose\Component\Core\JWK;
use Jose\Component\Core\Util\OKPKey;

/**
 * Clé de signature Ed25519 partagée par les tests (sodium — openssl_pkey_new
 * RSA est cassé localement, Ed25519 via sodium fonctionne partout).
 */
final class OidcTestKeys
{
    private static ?JWK $signingKey = null;

    public static function signingKey(): JWK
    {
        return self::$signingKey ??= OKPKey::generate(OKPKey::CURVE_ED25519);
    }
}