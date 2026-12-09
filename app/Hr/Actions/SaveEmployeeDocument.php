<?php

namespace App\Hr\Actions;

use App\Hr\Models\EmployeeDocument;
use App\Hr\Models\EmployeeProfile;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

final class SaveEmployeeDocument
{
    /**
     * @param  array{
     *   employee_profile_id: int,
     *   title: string,
     *   category?: ?string,
     *   notes?: ?string,
     *   file: UploadedFile
     * }  $data
     */
    public function handle(array $data, ?User $uploader = null): EmployeeDocument
    {
        return DB::transaction(function () use ($data, $uploader): EmployeeDocument {
            $profile = EmployeeProfile::query()->whereKey($data['employee_profile_id'])->first();
            if ($profile === null) {
                throw ValidationException::withMessages([
                    'employee_profile_id' => __('Select an HR employee profile.'),
                ]);
            }

            /** @var UploadedFile $file */
            $file = $data['file'];
            $disk = 'local';
            $directory = 'hr/'.$profile->company_id.'/employees/'.$profile->id.'/documents';
            $path = $file->store($directory, $disk);

            return EmployeeDocument::query()->create([
                'employee_profile_id' => $profile->id,
                'title' => trim($data['title']),
                'category' => filled($data['category'] ?? null) ? trim((string) $data['category']) : null,
                'original_name' => $file->getClientOriginalName(),
                'path' => $path,
                'disk' => $disk,
                'mime' => $file->getClientMimeType(),
                'size_bytes' => (int) $file->getSize(),
                'uploaded_by' => $uploader?->id,
                'notes' => $data['notes'] ?? null,
            ])->fresh();
        });
    }

    public function delete(EmployeeDocument $document): void
    {
        DB::transaction(function () use ($document): void {
            Storage::disk($document->disk)->delete($document->path);
            $document->delete();
        });
    }
}
