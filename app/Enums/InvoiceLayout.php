<?php

namespace App\Enums;

/**
 * The page layouts an invoice can print with, chosen per form style. Every
 * layout gets the same view data from InvoicePdfRenderer and includes the
 * shared pdf/invoices/partials; InvoiceLayoutParityTest renders each case, so
 * a layout that leaves out something the others print fails there.
 */
enum InvoiceLayout: string
{
    case Classic = 'classic';
    case Airy = 'airy';
    case Mono = 'mono';

    public function label(): string
    {
        return match ($this) {
            self::Classic => __('Classic'),
            self::Airy => __('Airy'),
            self::Mono => __('Mono'),
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Classic => __('Centered invoice title, VAT columns, bank details, and a client acknowledgment'),
            self::Airy => __('Open layout, logo top right, balance due'),
            self::Mono => __('Typewriter layout with bracket labels and clean totals'),
        };
    }

    /**
     * The Blade view that renders this layout.
     */
    public function view(): string
    {
        return match ($this) {
            self::Classic => 'pdf.invoices.invoice',
            self::Airy => 'pdf.invoices.airy',
            self::Mono => 'pdf.invoices.mono',
        };
    }
}
