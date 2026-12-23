<?php

namespace App\Services\Zatca;

/**
 * ZATCA Phase-1 TLV QR payload (tags 1–5 required; 6+ when hash/signature available).
 *
 * @see https://zatca.gov.sa/en/E-Invoicing/Introduction/Guidelines/Documents/E-Invoicing%20Detailed%20Technical%20Guideline.pdf
 */
final class TlvQrEncoder
{
    /**
     * @param  array{
     *     seller_name: string,
     *     vat_number: string,
     *     timestamp: string,
     *     invoice_total: string,
     *     vat_total: string,
     *     invoice_hash?: string|null,
     *     signature?: string|null,
     *     public_key?: string|null,
     *     certificate_signature?: string|null,
     * }  $fields
     */
    public function encode(array $fields): string
    {
        $tlv = $this->tag(1, $fields['seller_name'])
            .$this->tag(2, $fields['vat_number'])
            .$this->tag(3, $fields['timestamp'])
            .$this->tag(4, $fields['invoice_total'])
            .$this->tag(5, $fields['vat_total']);

        if (! empty($fields['invoice_hash'])) {
            $tlv .= $this->tag(6, (string) $fields['invoice_hash']);
        }

        if (! empty($fields['signature'])) {
            $tlv .= $this->tag(7, (string) $fields['signature']);
        }

        if (! empty($fields['public_key'])) {
            $tlv .= $this->tag(8, (string) $fields['public_key']);
        }

        if (! empty($fields['certificate_signature'])) {
            $tlv .= $this->tag(9, (string) $fields['certificate_signature']);
        }

        return base64_encode($tlv);
    }

    /**
     * Decode a base64 TLV string back into tag => value (for tests / debugging).
     *
     * @return array<int, string>
     */
    public function decode(string $base64): array
    {
        $binary = base64_decode($base64, true);
        if ($binary === false) {
            throw new \InvalidArgumentException('Invalid ZATCA QR payload.');
        }

        $tags = [];
        $offset = 0;
        $length = strlen($binary);

        while ($offset + 2 <= $length) {
            $tag = ord($binary[$offset]);
            $len = ord($binary[$offset + 1]);
            $offset += 2;

            if ($offset + $len > $length) {
                throw new \InvalidArgumentException('Truncated ZATCA QR TLV.');
            }

            $tags[$tag] = substr($binary, $offset, $len);
            $offset += $len;
        }

        return $tags;
    }

    private function tag(int $tag, string $value): string
    {
        $bytes = $value;
        $len = strlen($bytes);

        if ($len > 255) {
            throw new \InvalidArgumentException("ZATCA TLV tag {$tag} exceeds 255 bytes.");
        }

        return chr($tag).chr($len).$bytes;
    }
}
