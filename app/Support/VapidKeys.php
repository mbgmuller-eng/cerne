<?php

namespace App\Support;

/**
 * Confere se a chave VAPID pública e a privada são um PAR. O validador da biblioteca de push só olha o formato e o tamanho: um par que não casa
 * passa nele, o navegador se inscreve com a chave pública e o serviço de push do navegador recusa ou "esquece" todo envio assinado com outra
 * privada, e a falha aparece só como "aparelho não existe mais".
 */
final class VapidKeys
{
    /** Verdadeiro quando a chave pública é exatamente a derivada da privada. Nunca devolve nem registra as chaves. */
    public static function matches(string $publicKey, string $privateKey): bool
    {
        $derived = self::publicFromPrivate($privateKey);

        return $derived !== null && hash_equals(self::decode($publicKey) ?? '', $derived);
    }

    /** Ponto público (65 bytes, 0x04 + x + y) da curva P-256 a partir dos 32 bytes da chave privada, ou nulo se não for possível. */
    public static function publicFromPrivate(string $privateKey): ?string
    {
        $d = self::decode($privateKey);

        if ($d === null || strlen($d) !== 32) {
            return null;
        }

        // ECPrivateKey (RFC 5915): versão 1, a chave, e o identificador da curva prime256v1.
        $der = "\x30\x31\x02\x01\x01\x04\x20".$d."\xA0\x0A\x06\x08\x2A\x86\x48\xCE\x3D\x03\x01\x07";
        $pem = "-----BEGIN EC PRIVATE KEY-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END EC PRIVATE KEY-----\n";

        $key = @openssl_pkey_get_private($pem);
        $ec = $key === false ? null : (openssl_pkey_get_details($key)['ec'] ?? null);

        if (! is_array($ec) || ! isset($ec['x'], $ec['y'])) {
            return null;
        }

        return "\x04".str_pad($ec['x'], 32, "\0", STR_PAD_LEFT).str_pad($ec['y'], 32, "\0", STR_PAD_LEFT);
    }

    private static function decode(string $value): ?string
    {
        $value = trim($value);

        if ($value === '') {
            return null;
        }

        $decoded = base64_decode(strtr($value, '-_', '+/'), true);

        return $decoded === false ? null : $decoded;
    }
}
