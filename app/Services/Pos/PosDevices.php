<?php

namespace App\Services\Pos;

use App\Models\Company;
use App\Models\PosRegister;
use Illuminate\Support\Str;

/**
 * Pairs one browser with one register. The plain token lives only on the
 * device; the server keeps its SHA-256, so a database leak cannot sell.
 * Pairing again revokes the previous device.
 */
final class PosDevices
{
    public const HEADER = 'X-Pos-Device';

    /** @return string the plain token, shown to the device once */
    public static function pair(PosRegister $register, string $label): string
    {
        $token = Str::random(48);
        $register->forceFill([
            'device_token_hash' => hash('sha256', $token),
            'device_label' => Str::limit($label, 110, ''),
            'paired_at' => now(),
            'last_seen_at' => now(),
        ])->save();

        return $token;
    }

    public static function unpair(PosRegister $register): void
    {
        $register->forceFill(['device_token_hash' => null, 'device_label' => null, 'paired_at' => null])->save();
    }

    public static function resolve(Company $company, ?string $token): ?PosRegister
    {
        if (! is_string($token) || strlen($token) !== 48) {
            return null;
        }

        return PosRegister::query()
            ->where('company_id', $company->id)
            ->where('is_active', true)
            ->where('device_token_hash', hash('sha256', $token))
            ->first();
    }
}
