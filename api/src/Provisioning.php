<?php
declare(strict_types=1);

namespace Lynx;

/**
 * Pre-provision helpers: product labels, default names, opaque claim QR payloads.
 * QR content is intentionally NOT an https:// web URL — Lynx Devices app scans it.
 */
final class Provisioning
{
    public const QR_SCHEME = 'lynxdevices';
    public const QR_KIND_CLAIM = 'claim';
    public const QR_VERSION = 1;

    /** Canonical connection_status wire values. */
    public const CONNECTION_STATUSES = [
        'not_connected',
        'connecting_wifi',
        'wifi_connected',
        'connecting_server',
        'connected_server',
        'softap_active',
    ];

    /** Human labels for UI / docs. */
    public const CONNECTION_STATUS_LABELS = [
        'not_connected' => 'Not connected',
        'connecting_wifi' => 'Connecting to Wifi',
        'wifi_connected' => 'Wifi Connected',
        'connecting_server' => 'Connecting to Server',
        'connected_server' => 'Connected to Server',
        'softap_active' => 'SoftAP Active',
    ];

    /**
     * Product label used in default display names (clear product + hyphen + last4).
     */
    public static function productLabel(string $deviceType): string
    {
        $deviceType = strtolower(trim($deviceType));
        return match ($deviceType) {
            'lynx_poolman' => 'Lynx PoolMan',
            'lynx_led' => 'Lynx LED',
            default => self::labelFromDeviceTypeKey($deviceType),
        };
    }

    /**
     * Default device name: `{product label}-{last4 of serial}`.
     * Example: Lynx PoolMan-A3F2
     */
    public static function defaultDisplayName(string $deviceType, string $serial): string
    {
        $serial = strtoupper(trim($serial));
        $alnum = preg_replace('/[^A-Z0-9]/', '', $serial) ?? '';
        $last4 = strlen($alnum) >= 4
            ? substr($alnum, -4)
            : str_pad($alnum !== '' ? $alnum : '0000', 4, '0', STR_PAD_LEFT);
        return self::productLabel($deviceType) . '-' . $last4;
    }

    /**
     * Opaque claim QR text for app scan (not a web URL).
     *
     * Format: lynxdevices:claim:1:<device_id>:<claim_secret>
     */
    public static function claimQrPayload(string $deviceId, string $claimSecret, int $version = self::QR_VERSION): string
    {
        $deviceId = strtolower(trim($deviceId));
        $claimSecret = trim($claimSecret);
        return self::QR_SCHEME . ':' . self::QR_KIND_CLAIM . ':' . $version
            . ':' . $deviceId . ':' . $claimSecret;
    }

    /**
     * Structured claim fields for API / NVS blob (same data as QR, without scheme).
     *
     * @return array{v: int, kind: string, device_id: string, claim_secret: string}
     */
    public static function claimQrObject(string $deviceId, string $claimSecret, int $version = self::QR_VERSION): array
    {
        return [
            'v' => $version,
            'kind' => self::QR_KIND_CLAIM,
            'device_id' => strtolower(trim($deviceId)),
            'claim_secret' => trim($claimSecret),
        ];
    }

    /**
     * Parse opaque QR text or legacy https claim URL / JSON object fields.
     *
     * @param array<string, mixed>|null $body optional JSON body fields
     * @return array{device_id: string, claim_secret: string, v: int}|null
     */
    public static function parseClaimInput(?string $rawPayload, ?array $body = null): ?array
    {
        if ($rawPayload !== null) {
            $raw = trim($rawPayload);
            if ($raw !== '') {
                $fromOpaque = self::parseOpaqueClaimPayload($raw);
                if ($fromOpaque !== null) {
                    return $fromOpaque;
                }
                $fromUrl = self::parseLegacyClaimUrl($raw);
                if ($fromUrl !== null) {
                    return $fromUrl;
                }
                // Compact JSON string pasted as payload
                if (str_starts_with($raw, '{')) {
                    $decoded = json_decode($raw, true);
                    if (is_array($decoded)) {
                        $fromJson = self::extractClaimFields($decoded);
                        if ($fromJson !== null) {
                            return $fromJson;
                        }
                    }
                }
            }
        }

        if ($body !== null) {
            return self::extractClaimFields($body);
        }

        return null;
    }

    /**
     * @param array<string, mixed> $body
     * @return array{device_id: string, claim_secret: string, v: int}|null
     */
    public static function extractClaimFields(array $body): ?array
    {
        $deviceId = null;
        foreach (['device_id', 'd'] as $key) {
            if (isset($body[$key]) && is_string($body[$key]) && trim($body[$key]) !== '') {
                $deviceId = strtolower(trim($body[$key]));
                break;
            }
        }
        $secret = null;
        foreach (['claim_secret', 'c', 'secret'] as $key) {
            if (isset($body[$key]) && is_string($body[$key]) && trim($body[$key]) !== '') {
                $secret = trim($body[$key]);
                break;
            }
        }
        if ($deviceId === null || $secret === null) {
            return null;
        }
        $version = isset($body['v']) ? (int) $body['v'] : self::QR_VERSION;
        return [
            'device_id' => $deviceId,
            'claim_secret' => $secret,
            'v' => $version,
        ];
    }

    /**
     * @return array{device_id: string, claim_secret: string, v: int}|null
     */
    public static function parseOpaqueClaimPayload(string $raw): ?array
    {
        // lynxdevices:claim:1:<uuid>:<secret>
        $parts = explode(':', $raw, 5);
        if (count($parts) === 5
            && strcasecmp($parts[0], self::QR_SCHEME) === 0
            && strcasecmp($parts[1], self::QR_KIND_CLAIM) === 0
        ) {
            $version = (int) $parts[2];
            $deviceId = strtolower(trim($parts[3]));
            $secret = trim($parts[4]);
            if ($deviceId !== '' && $secret !== '') {
                return [
                    'device_id' => $deviceId,
                    'claim_secret' => $secret,
                    'v' => $version > 0 ? $version : self::QR_VERSION,
                ];
            }
        }
        return null;
    }

    /**
     * Legacy PWA deep link still accepted by claim API for transition.
     *
     * @return array{device_id: string, claim_secret: string, v: int}|null
     */
    public static function parseLegacyClaimUrl(string $raw): ?array
    {
        if (!preg_match('#^https?://#i', $raw)) {
            return null;
        }
        $parts = parse_url($raw);
        if ($parts === false || empty($parts['query'])) {
            return null;
        }
        parse_str((string) $parts['query'], $q);
        $deviceId = isset($q['d']) ? strtolower(trim((string) $q['d'])) : '';
        $secret = isset($q['c']) ? trim((string) $q['c']) : '';
        $version = isset($q['v']) ? (int) $q['v'] : self::QR_VERSION;
        if ($deviceId === '' || $secret === '') {
            return null;
        }
        return [
            'device_id' => $deviceId,
            'claim_secret' => $secret,
            'v' => $version > 0 ? $version : self::QR_VERSION,
        ];
    }

    public static function normalizeConnectionStatus(mixed $raw): ?string
    {
        if (!is_string($raw) && !is_int($raw)) {
            return null;
        }
        $s = strtolower(trim((string) $raw));
        $s = str_replace([' ', '-'], '_', $s);
        // Accept human labels / aliases
        $aliases = [
            'not_connected' => 'not_connected',
            'notconnected' => 'not_connected',
            'connecting_to_wifi' => 'connecting_wifi',
            'connecting_wifi' => 'connecting_wifi',
            'wifi_connected' => 'wifi_connected',
            'connected_wifi' => 'wifi_connected',
            'connecting_to_server' => 'connecting_server',
            'connecting_server' => 'connecting_server',
            'connected_to_server' => 'connected_server',
            'connected_server' => 'connected_server',
            'softap_active' => 'softap_active',
            'softap' => 'softap_active',
        ];
        if (isset($aliases[$s])) {
            return $aliases[$s];
        }
        if (in_array($s, self::CONNECTION_STATUSES, true)) {
            return $s;
        }
        return null;
    }

    public static function connectionStatusLabel(string $status): string
    {
        return self::CONNECTION_STATUS_LABELS[$status] ?? $status;
    }

    private static function labelFromDeviceTypeKey(string $deviceType): string
    {
        if ($deviceType === '') {
            return 'Lynx Device';
        }
        // lynx_garden_water → Lynx Garden Water
        $parts = explode('_', $deviceType);
        if ($parts !== [] && strtolower($parts[0]) === 'lynx') {
            array_shift($parts);
        }
        $words = array_map(static function (string $p): string {
            return $p === '' ? '' : strtoupper($p[0]) . strtolower(substr($p, 1));
        }, $parts);
        $tail = trim(implode(' ', array_filter($words)));
        return $tail !== '' ? 'Lynx ' . $tail : 'Lynx Device';
    }
}
