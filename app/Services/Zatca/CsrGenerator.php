<?php

namespace App\Services\Zatca;

use Illuminate\Support\Str;
use RuntimeException;

/**
 * Generates a secp256k1 key + CSR carrying the ZATCA certificate template
 * extension and the EGS subject alternative name (serial, VAT, invoice types).
 */
final class CsrGenerator
{
    /**
     * @return array{private_key: string, csr: string, csr_base64: string, egs_serial: string}
     */
    public function generate(ZatcaCompanySettings $settings): array
    {
        $vat = $settings->vatNumber();
        if ($vat === null || strlen($vat) !== 15) {
            throw new RuntimeException(__('A valid 15-digit VAT number is required before generating a ZATCA CSR.'));
        }

        $solution = $this->clean((string) config('zatca.csr.solution_name', 'MEZAN'));
        $serial = $settings->egSSerialNumber() ?: sprintf('1-%s|2-%s|3-%s', $solution, '1.0', (string) Str::uuid());

        $template = (string) config('zatca.environments.'.$settings->environment()->value.'.certificate_template', 'ZATCA-Code-Signing');
        $branch = $this->clean($settings->branchName()) ?: 'Main Branch';
        // VAT groups (11th digit = 1) must put the group member TIN in the OU.
        $organizationUnit = substr($vat, 10, 1) === '1' ? $vat : $branch;

        $altNames = [
            'SN' => $serial,
            'UID' => $vat,
            'title' => $settings->invoiceTypes(),
            'registeredAddress' => $this->clean($settings->registeredAddress()) ?: 'Riyadh',
            'businessCategory' => $this->clean($settings->businessCategory()) ?: 'Trading',
        ];

        $configPath = $this->writeConfig($template, $altNames);

        try {
            $config = [
                'config' => $configPath,
                'digest_alg' => 'sha256',
                'private_key_type' => OPENSSL_KEYTYPE_EC,
                'curve_name' => 'secp256k1',
                'req_extensions' => 'v3_req',
            ];

            $privateKey = openssl_pkey_new($config);
            if ($privateKey === false) {
                throw new RuntimeException('Unable to generate EC private key for ZATCA CSR: '.openssl_error_string());
            }

            $dn = [
                'commonName' => $this->clean('MEZAN-'.$vat.'-'.substr(md5($serial), 0, 6)),
                'organizationalUnitName' => $organizationUnit,
                'organizationName' => $this->clean($settings->sellerName()) ?: 'Seller',
                'countryName' => 'SA',
            ];

            $csr = openssl_csr_new($dn, $privateKey, $config);
            if ($csr === false) {
                throw new RuntimeException('Unable to generate ZATCA CSR: '.openssl_error_string());
            }

            $csrPem = '';
            $privateKeyPem = '';
            if (! openssl_csr_export($csr, $csrPem) || ! openssl_pkey_export($privateKey, $privateKeyPem, null, $config)) {
                throw new RuntimeException('Unable to export ZATCA CSR or private key.');
            }
        } finally {
            @unlink($configPath);
        }

        return [
            'private_key' => $privateKeyPem,
            'csr' => $csrPem,
            'csr_base64' => base64_encode($csrPem),
            'egs_serial' => $serial,
        ];
    }

    /**
     * @param  array<string, string>  $altNames
     */
    private function writeConfig(string $template, array $altNames): string
    {
        $lines = [];
        foreach ($altNames as $key => $value) {
            $lines[] = $key.' = '.$value;
        }

        $config = implode("\n", [
            '[req]',
            'prompt = no',
            'utf8 = yes',
            'string_mask = utf8only',
            'distinguished_name = dn',
            'req_extensions = v3_req',
            '',
            '[dn]',
            'CN = EGS',
            '',
            '[v3_req]',
            '1.3.6.1.4.1.311.20.2 = ASN1:PRINTABLESTRING:'.$template,
            'subjectAltName = dirName:alt_names',
            '',
            '[alt_names]',
            ...$lines,
            '',
        ]);

        $path = tempnam(sys_get_temp_dir(), 'zatca-csr-');
        if ($path === false || file_put_contents($path, $config) === false) {
            throw new RuntimeException('Unable to write the temporary OpenSSL config for the ZATCA CSR.');
        }

        return $path;
    }

    /**
     * OpenSSL config values cannot carry newlines, '=' runs or non-printable characters.
     */
    private function clean(string $value): string
    {
        $value = preg_replace('/[\r\n"\\\\]+/', ' ', $value) ?? '';

        return trim(preg_replace('/\s+/', ' ', $value) ?? '');
    }
}
