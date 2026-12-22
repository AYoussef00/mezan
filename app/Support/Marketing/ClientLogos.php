<?php

namespace App\Support\Marketing;

use App\Support\SiteSettings;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

final class ClientLogos
{
    public const SETTING_KEY = 'marketing_client_logos';

    private const DIR = 'marketing/clients';

    /**
     * @return list<string>
     */
    public static function all(): array
    {
        $saved = SiteSettings::get(self::SETTING_KEY, []);
        if (! is_array($saved)) {
            return [];
        }

        $paths = [];
        foreach ($saved as $item) {
            if (is_string($item) && self::isManagedPath($item)) {
                $paths[] = $item;
            }
        }

        return array_values($paths);
    }

    /**
     * @return list<string>
     */
    public static function urls(): array
    {
        return array_map(
            static fn (string $path): string => asset($path),
            self::all(),
        );
    }

    /**
     * @param  list<string>  $paths
     */
    public static function save(array $paths): void
    {
        $clean = array_values(array_filter(
            $paths,
            static fn (mixed $path): bool => is_string($path) && self::isManagedPath($path),
        ));

        SiteSettings::set(self::SETTING_KEY, $clean);
    }

    public static function store(TemporaryUploadedFile $upload): string
    {
        $directory = public_path(self::DIR);
        File::ensureDirectoryExists($directory);

        $extension = strtolower($upload->getClientOriginalExtension() ?: 'png');
        $filename = 'logo-'.strtolower((string) Str::ulid()).'.'.$extension;
        File::copy($upload->getRealPath(), $directory.DIRECTORY_SEPARATOR.$filename);

        return self::DIR.'/'.$filename;
    }

    public static function delete(string $path): void
    {
        if (! self::isManagedPath($path)) {
            return;
        }

        $fullPath = public_path($path);
        if (is_file($fullPath)) {
            File::delete($fullPath);
        }
    }

    public static function isManagedPath(string $path): bool
    {
        return str_starts_with($path, self::DIR.'/')
            && ! str_contains($path, '..');
    }
}
