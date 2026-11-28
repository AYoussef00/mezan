<?php

/**
 * ZATCA Fatoora e-invoicing (Saudi Arabia).
 *
 * Phase 1 in MIZAN = simplified (B2C) tax invoices: local TLV QR always, and
 * optional reporting to the Fatoora gateway once CSID credentials are onboarded.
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
        'solution_name' => env('ZATCA_SOLUTION_NAME', 'MIZAN'),
        'industry' => env('ZATCA_INDUSTRY', 'Accounting Software'),
        'country' => 'SA',
    ],

    'xml_disk' => env('ZATCA_XML_DISK', 'local'),
    'xml_directory' => 'zatca/xml',

];
