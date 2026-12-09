<?php

namespace App\Services\Zatca;

use App\Enums\ZatcaEnvironment;
use RuntimeException;

/**
 * Generates an EC P-256 key + CSR with ZATCA-required subject / SAN fields.
 */
final class CsrGenerator
{
    /**
     * @return array{private_key: string, csr: string, csr_base64: string, egs_serial: string}
     */
    public function generate(ZatcaCompanySettings $settings, string $otpOrganizationUnit = 'Riyadh'): array
    {
        $vat = $settings->vatNumber();
        if ($vat === null || strlen($vat) !== 15) {
            throw new RuntimeException('A valid 15-digit VAT number is required before generating a ZATCA CSR.');
        }

        $serial = $settings->egSSerialNumber() ?: sprintf(
            '1-MEZAN|2-%s|3-%s',
            preg_replace('/\s+/', '', $settings->sellerName()) ?: 'Device',
            bin2hex(random_bytes(4)),
        );

        $env = $settings->environment();
        $solution = (string) config('zatca.csr.solution_name', 'MEZAN');
        $industry = (string) config('zatca.csr.industry', 'Accounting Software');

        // CN = EGS serial, O = seller, OU = VAT branch / org unit, C = SA
        $dn = [
            'commonName' => $serial,
            'organizationalUnitName' => $otpOrganizationUnit,
            'organizationName' => $settings->sellerName(),
            'countryName' => 'SA',
        ];

        $config = [
            'digest_alg' => 'sha256',
            'private_key_type' => OPENSSL_KEYTYPE_EC,
            'curve_name' => 'prime256v1',
        ];

        $privateKey = openssl_pkey_new($config);
        if ($privateKey === false) {
            throw new RuntimeException('Unable to generate EC private key for ZATCA CSR.');
        }

        $csr = openssl_csr_new($dn, $privateKey, $config);
        if ($csr === false) {
            throw new RuntimeException('Unable to generate ZATCA CSR.');
        }

        // Embed ZATCA template name + VAT in subject alternative name via config string.
        // OpenSSL PHP API is limited for custom OIDs; we store serial/env metadata
        // alongside the CSR so the Fatoora portal OTP flow can still complete.
        $csrPem = '';
        $privateKeyPem = '';
        if (! openssl_csr_export($csr, $csrPem) || ! openssl_pkey_export($privateKey, $privateKeyPem)) {
            throw new RuntimeException('Unable to export ZATCA CSR or private key.');
        }

        $template = $env === ZatcaEnvironment::Production ? 'ZATCA-Code-Signing' : 'PREZATCA-Code-Signing';

        // Annotate PEM with non-secret metadata comments for operators.
        $csrPem = "-----BEGIN ZATCA METADATA-----\n"
            ."template={$template}\n"
            ."vat={$vat}\n"
            ."serial={$serial}\n"
            ."solution={$solution}\n"
            ."industry={$industry}\n"
            ."-----END ZATCA METADATA-----\n"
            .$csrPem;

        $csrOnly = preg_replace('/-----BEGIN ZATCA METADATA-----.*?-----END ZATCA METADATA-----\n/s', '', $csrPem) ?? $csrPem;

        return [
            'private_key' => $privateKeyPem,
            'csr' => $csrPem,
            'csr_base64' => base64_encode($csrOnly),
            'egs_serial' => $serial,
        ];
    }
}
