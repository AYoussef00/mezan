<?php

namespace App\Support\Assistant;

use App\Models\Company;
use App\Models\User;
use App\Services\AttachmentService;
use App\Support\Storage\StorageDisks;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use RuntimeException;

/**
 * Keeps certificates uploaded during assistant setup until the organization
 * exists, then attaches those files to the company record.
 */
final class SetupCertificates
{
    public const MAX_FILES = 20;

    public function __construct(private AttachmentService $attachments) {}

    /**
     * @return array{disk: string, path: string, original_filename: string, mime_type: string, size_bytes: int}
     */
    public function stage(User $user, TemporaryUploadedFile $file): array
    {
        $originalName = $this->attachments->sanitizeFilename($file->getClientOriginalName());
        $mimeType = $file->getMimeType() ?: 'application/octet-stream';
        $size = (int) ($file->getSize() ?: 0);
        $extension = strtolower($file->getClientOriginalExtension() ?: $file->guessExtension() ?: 'bin');
        $disk = StorageDisks::attachments();
        $path = $file->storeAs('assistant-setup/'.$user->id, (string) Str::ulid().'.'.$extension, $disk);

        if ($path === false) {
            throw new RuntimeException("Unable to store [{$originalName}] on disk [{$disk}].");
        }

        return [
            'disk' => $disk,
            'path' => $path,
            'original_filename' => $originalName,
            'mime_type' => $mimeType,
            'size_bytes' => $size,
        ];
    }

    /**
     * @param  list<array{disk?: string, path?: string, original_filename?: string, mime_type?: string, size_bytes?: int}>  $files
     */
    public function attachToCompany(Company $company, User $user, array $files): void
    {
        foreach ($files as $file) {
            if (! $this->isStagedFile($file)) {
                continue;
            }

            $this->attachments->attachStoredFile($company, [
                'disk' => (string) $file['disk'],
                'path' => (string) $file['path'],
                'original_filename' => (string) $file['original_filename'],
                'mime_type' => (string) ($file['mime_type'] ?? 'application/octet-stream'),
                'size_bytes' => (int) ($file['size_bytes'] ?? 0),
            ], $user->id);
        }
    }

    /**
     * @param  array<string, mixed>|null  $state
     */
    public function discardFromState(?array $state): void
    {
        $files = is_array($state['files'] ?? null) ? $state['files'] : [];

        foreach ($files as $file) {
            if (! $this->isStagedFile($file)) {
                continue;
            }

            Storage::disk((string) $file['disk'])->delete((string) $file['path']);
        }
    }

    /**
     * @param  array<string, mixed>  $file
     */
    public function discardStaged(array $file): void
    {
        if ($this->isStagedFile($file)) {
            Storage::disk((string) $file['disk'])->delete((string) $file['path']);
        }
    }

    private function isStagedFile(mixed $file): bool
    {
        return is_array($file)
            && filled($file['disk'] ?? null)
            && filled($file['path'] ?? null)
            && filled($file['original_filename'] ?? null);
    }
}
