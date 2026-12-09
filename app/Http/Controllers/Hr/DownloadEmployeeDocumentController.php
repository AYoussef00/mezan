<?php

namespace App\Http\Controllers\Hr;

use App\Http\Controllers\Controller;
use App\Hr\Models\EmployeeDocument;
use App\Models\Company;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DownloadEmployeeDocumentController extends Controller
{
    public function __invoke(Company $company, EmployeeDocument $document): StreamedResponse
    {
        abort_unless($company->usesHr(), 404);
        abort_unless($document->company_id === $company->id, 404);

        return Storage::disk($document->disk)->download(
            $document->path,
            $document->original_name,
        );
    }
}
