<?php

namespace App\Http\Controllers\Zatca;

use App\Enums\AuditAction;
use App\Enums\ZatcaRegulatoryPermission;
use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\ZatcaRegulatoryEvidenceFile;
use App\Services\Audit\AccountingAuditRecorder;
use App\Services\Zatca\ZatcaArtifactIntegrityException;
use App\Services\Zatca\ZatcaRegulatoryAccess;
use App\Services\Zatca\ZatcaRegulatoryEvidenceStore;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Serves a regulatory evidence file to a member allowed to read evidence,
 * only after its contents match the hash taken at upload.
 */
class ZatcaRegulatoryEvidenceController extends Controller
{
    public function __invoke(Request $request, Company $company, int $evidence, ZatcaRegulatoryEvidenceStore $store, AccountingAuditRecorder $audit): Response
    {
        abort_unless(ZatcaRegulatoryAccess::can($request->user(), $company, ZatcaRegulatoryPermission::Evidence), 403);

        $file = ZatcaRegulatoryEvidenceFile::query()
            ->where('company_id', $company->id)
            ->whereKey($evidence)
            ->firstOrFail();

        try {
            $contents = $store->readVerified($file);
        } catch (ZatcaArtifactIntegrityException) {
            abort(409, __('This evidence file failed its integrity check.'));
        }

        $audit->record($company->id, AuditAction::ZatcaRegulatoryEvidenceDownloaded, $file, [
            'phase_record_id' => $file->phase_record_id,
            'sha256' => $file->sha256,
        ]);

        return response($contents, 200, [
            'Content-Type' => $file->mime_type,
            'Content-Disposition' => 'attachment; filename="evidence-'.$file->id.'.'.pathinfo($file->path, PATHINFO_EXTENSION).'"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
