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
        ],
        'production' => [
            'base_url' => env('ZATCA_PRODUCTION_BASE_URL', 'https://gw-fatoora.zatca.gov.sa/e-invoicing/core'),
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

];
