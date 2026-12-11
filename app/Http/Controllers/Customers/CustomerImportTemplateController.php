<?php

namespace App\Http\Controllers\Customers;

use App\Models\Company;
use App\Services\Contacts\CustomerSpreadsheetImporter;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Streams the Excel template for the Customers page import. The column names
 * are the same ones the importer reads, so the file cannot drift from them.
 */
class CustomerImportTemplateController
{
    public function __invoke(Company $company): BinaryFileResponse
    {
        $importer = app(CustomerSpreadsheetImporter::class);
        $headers = $importer->templateHeaders();

        $path = tempnam(sys_get_temp_dir(), 'customers-import').'.xlsx';
        $writer = new Writer;
        $writer->openToFile($path);
        $writer->addRow(Row::fromValues($headers));

        foreach ($importer->templateExampleRows() as $example) {
            $writer->addRow(Row::fromValues(array_map(
                fn (string $header) => $example[$header] ?? '',
                $headers,
            )));
        }

        $writer->close();

        return response()->download($path, 'customers-import-template.xlsx', [
            'Cache-Control' => 'no-store',
        ])->deleteFileAfterSend(true);
    }
}
