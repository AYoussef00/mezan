<?php

/**
 * ZATCA Fatoora e-invoicing (Saudi Arabia).
 *
 * Each Saudi company self-onboards its own Fatoora CSID inside Settings → ZATCA.
 * Simplified (B2C): TLV QR always; Reporting when credentials + XAdES are ready.
 * Standard (B2B): XAdES + Clearance required before treating the invoice as
 * authority-cleared (credentials mandatory).
 */
return [

    'enabled' => (bool) env('ZATCA_ENABLED', true),

    /*
    | Simulation (developer portal) vs production Fatoora base paths.
    | The compliance CSID endpoint lives under the same host with a different
    | path segment — see App\Services\Zatca\FatooraClient.
    */
    'environments' => [
        'simulation' => [
            'base_url' => env('ZATCA_SIMULATION_BASE_URL', 'https://gw-fatoora.zatca.gov.sa/e-invoicing/simulation'),
            'certificate_template' => env('ZATCA_SIMULATION_TEMPLATE', 'PREZATCA-Code-Signing'),
            'portal_url' => 'https://fatoora.zatca.gov.sa/',
        ],
        'production' => [
            'base_url' => env('ZATCA_PRODUCTION_BASE_URL', 'https://gw-fatoora.zatca.gov.sa/e-invoicing/core'),
            'certificate_template' => 'ZATCA-Code-Signing',
            'portal_url' => 'https://fatoora.zatca.gov.sa/',
        ],
    ],

    'http_timeout' => (int) env('ZATCA_HTTP_TIMEOUT', 30),

    /*
    | CSR subject defaults used when a company generates a new device certificate.
    | Organization identifier must be the 15-digit VAT TRN for Saudi taxpayers.
    */
    'csr' => [
        'solution_name' => env('ZATCA_SOLUTION_NAME', 'MEZAN'),
        'industry' => env('ZATCA_INDUSTRY', 'Accounting Software'),
        'country' => 'SA',
    ],

    'xml_disk' => env('ZATCA_XML_DISK', 'local'),
    'xml_directory' => 'zatca/xml',

    /*
    | Submission recovery. A worker holds a document for lease_seconds; an
    | expired lease means the worker died. Automatic attempts stop at
    | max_attempts and the document waits for a person.
    */
    'submission' => [
        'lease_seconds' => (int) env('ZATCA_LEASE_SECONDS', 300),
        'max_attempts' => (int) env('ZATCA_MAX_ATTEMPTS', 6),
        'backoff_seconds' => [60, 300, 900, 1800, 3600],
        'stale_queued_minutes' => 10,
        'stale_retry_minutes' => 180,
    ],

];
