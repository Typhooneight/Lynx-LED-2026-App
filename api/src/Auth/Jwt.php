<?php
declare(strict_types=1);

namespace Lynx\Auth;

/**
 * Minimal JWT helpers for Apple client_secret (ES256) and id_token verify (RS256/ES256).
 * No composer dependency — Ace Host shared PHP.
 */
final class Jwt
{
    public static function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    public static function base64UrlDecode(string $data): string|false
    {
        $remainder = strlen($data) % 4;
        if ($remainder > 0) {
            $data .= str_repeat('=', 4 - $remainder);
        }
        return base64_decode(strtr($data, '-_', '+/'), true);
    }

    /**
     * @param array<string, mixed> $header
     * @param array<string, mixed> $payload
     */
    public static function signEs256(array $header, array $payload, string $pemPrivateKey): string
    {
        $header['alg'] = 'ES256';
        // Do not force "typ": Apple client_secret JWTs document only alg + kid.
        $segments = self::base64UrlEncode((string) json_encode($header, JSON_UNESCAPED_SLASHES))
            . '.'
            . self::base64UrlEncode((string) json_encode($payload, JSON_UNESCAPED_SLASHES));

        $key = openssl_pkey_get_private($pemPrivateKey);
        if ($key === false) {
            throw new \RuntimeException('Invalid ES256 private key');
        }

        $signature = '';
        $ok = openssl_sign($segments, $signature, $key, OPENSSL_ALGO_SHA256);
        if (!$ok) {
            throw new \RuntimeException('ES256 sign failed');
        }

        // Convert DER ECDSA signature to raw R||S (32+32) for JWT.
        $raw = self::derToJose($signature, 32);
        return $segments . '.' . self::base64UrlEncode($raw);
    }

    /**
     * Verify JWT (RS256 or ES256) against a PEM public key. Returns payload or null.
     *
     * @return array<string, mixed>|null
     */
    public static function verify(string $jwt, string $pemPublicKey): ?array
    {
        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            return null;
        }
        [$h64, $p64, $s64] = $parts;
        $headerJson = self::base64UrlDecode($h64);
        $payloadJson = self::base64UrlDecode($p64);
        $sig = self::base64UrlDecode($s64);
        if ($headerJson === false || $payloadJson === false || $sig === false) {
            return null;
        }
        $header = json_decode($headerJson, true);
        $payload = json_decode($payloadJson, true);
        if (!is_array($header) || !is_array($payload)) {
            return null;
        }

        $alg = (string) ($header['alg'] ?? '');
        $key = openssl_pkey_get_public($pemPublicKey);
        if ($key === false) {
            return null;
        }

        if ($alg === 'RS256') {
            $ok = openssl_verify($h64 . '.' . $p64, $sig, $key, OPENSSL_ALGO_SHA256);
            return $ok === 1 ? $payload : null;
        }

        if ($alg === 'ES256') {
            try {
                $der = self::joseToDer($sig, 32);
            } catch (\Throwable) {
                return null;
            }
            $ok = openssl_verify($h64 . '.' . $p64, $der, $key, OPENSSL_ALGO_SHA256);
            return $ok === 1 ? $payload : null;
        }

        return null;
    }

    /**
     * @return array<string, mixed>|null
     * @deprecated Use verify()
     */
    public static function verifyEs256(string $jwt, string $pemPublicKey): ?array
    {
        return self::verify($jwt, $pemPublicKey);
    }

    /**
     * Decode JWT payload without verifying (for kid lookup only).
     *
     * @return array{header: array<string, mixed>, payload: array<string, mixed>}|null
     */
    public static function decodeUnverified(string $jwt): ?array
    {
        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            return null;
        }
        $headerJson = self::base64UrlDecode($parts[0]);
        $payloadJson = self::base64UrlDecode($parts[1]);
        if ($headerJson === false || $payloadJson === false) {
            return null;
        }
        $header = json_decode($headerJson, true);
        $payload = json_decode($payloadJson, true);
        if (!is_array($header) || !is_array($payload)) {
            return null;
        }
        return ['header' => $header, 'payload' => $payload];
    }

    /** Convert ASN.1 DER ECDSA signature to raw R||S. */
    private static function derToJose(string $der, int $partLen): string
    {
        $offset = 0;
        if (($der[$offset++] ?? '') !== "\x30") {
            throw new \RuntimeException('Bad DER signature');
        }
        $len = ord($der[$offset++]);
        if ($len & 0x80) {
            $n = $len & 0x7f;
            $offset += $n;
        }
        if (($der[$offset++] ?? '') !== "\x02") {
            throw new \RuntimeException('Bad DER R');
        }
        $rLen = ord($der[$offset++]);
        $r = substr($der, $offset, $rLen);
        $offset += $rLen;
        if (($der[$offset++] ?? '') !== "\x02") {
            throw new \RuntimeException('Bad DER S');
        }
        $sLen = ord($der[$offset++]);
        $s = substr($der, $offset, $sLen);

        $r = ltrim($r, "\x00");
        $s = ltrim($s, "\x00");
        $r = str_pad($r, $partLen, "\x00", STR_PAD_LEFT);
        $s = str_pad($s, $partLen, "\x00", STR_PAD_LEFT);
        return $r . $s;
    }

    /** Convert raw R||S to ASN.1 DER for openssl_verify. */
    private static function joseToDer(string $jose, int $partLen): string
    {
        if (strlen($jose) !== $partLen * 2) {
            throw new \RuntimeException('Bad JOSE signature length');
        }
        $r = ltrim(substr($jose, 0, $partLen), "\x00");
        $s = ltrim(substr($jose, $partLen), "\x00");
        if ($r === '' || (ord($r[0]) & 0x80)) {
            $r = "\x00" . $r;
        }
        if ($s === '' || (ord($s[0]) & 0x80)) {
            $s = "\x00" . $s;
        }
        $seq = "\x02" . self::derLength(strlen($r)) . $r
            . "\x02" . self::derLength(strlen($s)) . $s;
        return "\x30" . self::derLength(strlen($seq)) . $seq;
    }

    private static function derLength(int $length): string
    {
        if ($length < 0x80) {
            return chr($length);
        }
        $bytes = ltrim(pack('N', $length), "\x00");
        return chr(0x80 | strlen($bytes)) . $bytes;
    }

    private static function derInteger(string $bytes): string
    {
        $bytes = ltrim($bytes, "\x00");
        if ($bytes === '') {
            $bytes = "\x00";
        }
        if ((ord($bytes[0]) & 0x80) !== 0) {
            $bytes = "\x00" . $bytes;
        }
        return "\x02" . self::derLength(strlen($bytes)) . $bytes;
    }

    /**
     * Build PEM public key from JWK n/e (RSA) or x/y (EC P-256).
     *
     * @param array<string, mixed> $jwk
     */
    public static function jwkToPem(array $jwk): ?string
    {
        $kty = (string) ($jwk['kty'] ?? '');

        if ($kty === 'RSA') {
            $n = self::base64UrlDecode((string) ($jwk['n'] ?? ''));
            $e = self::base64UrlDecode((string) ($jwk['e'] ?? ''));
            if ($n === false || $e === false || $n === '' || $e === '') {
                return null;
            }
            $rsaPublicKey = "\x30" . self::derLength(
                strlen(self::derInteger($n) . self::derInteger($e))
            ) . self::derInteger($n) . self::derInteger($e);

            // AlgorithmIdentifier for rsaEncryption
            $algId = hex2bin('300d06092a864886f70d0101010500');
            if ($algId === false) {
                return null;
            }
            $bitString = "\x03" . self::derLength(strlen($rsaPublicKey) + 1) . "\x00" . $rsaPublicKey;
            $spki = "\x30" . self::derLength(strlen($algId) + strlen($bitString)) . $algId . $bitString;

            return "-----BEGIN PUBLIC KEY-----\n"
                . chunk_split(base64_encode($spki), 64, "\n")
                . "-----END PUBLIC KEY-----\n";
        }

        if ($kty === 'EC' && ($jwk['crv'] ?? '') === 'P-256') {
            $x = self::base64UrlDecode((string) ($jwk['x'] ?? ''));
            $y = self::base64UrlDecode((string) ($jwk['y'] ?? ''));
            if ($x === false || $y === false || strlen($x) !== 32 || strlen($y) !== 32) {
                return null;
            }
            // Uncompressed EC point: 0x04 || X || Y
            $point = "\x04" . $x . $y;
            // SubjectPublicKeyInfo for P-256
            $algId = hex2bin('301306072a8648ce3d020106082a8648ce3d030107');
            if ($algId === false) {
                return null;
            }
            $bitString = "\x03" . self::derLength(strlen($point) + 1) . "\x00" . $point;
            $spki = "\x30" . self::derLength(strlen($algId) + strlen($bitString)) . $algId . $bitString;
            return "-----BEGIN PUBLIC KEY-----\n"
                . chunk_split(base64_encode($spki), 64, "\n")
                . "-----END PUBLIC KEY-----\n";
        }
        return null;
    }
}
