<?php

namespace App\Support\Analytics;

use Illuminate\Http\Request;

/**
 * Resolves a visitor country without storing the IP address.
 * CDN headers are trusted only as a two-letter code; private/local IPs stay local.
 */
final class VisitorCountry
{
    /**
     * @var list<string>
     */
    private const HEADERS = [
        'CF-IPCountry',
        'CloudFront-Viewer-Country',
        'X-AppEngine-Country',
        'X-Country-Code',
    ];

    /**
     * @return array{country_code: string|null, is_local: bool}
     */
    public static function fromRequest(Request $request): array
    {
        foreach (self::HEADERS as $header) {
            $code = strtoupper(trim((string) $request->headers->get($header, '')));

            if (preg_match('/^[A-Z]{2}$/', $code) === 1 && ! in_array($code, ['XX', 'T1', 'ZZ'], true)) {
                return [
                    'country_code' => $code,
                    'is_local' => false,
                ];
            }
        }

        return [
            'country_code' => null,
            'is_local' => self::isLocalIp($request->ip()),
        ];
    }

    public static function isLocalIp(?string $ip): bool
    {
        if ($ip === null || $ip === '') {
            return true;
        }

        return filter_var(
            $ip,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE,
        ) === false;
    }
}
