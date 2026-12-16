<?php

namespace App\Support;

use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use RuntimeException;

final class InlineImage
{
    public static function fromPublicDisk(?string $relativePath): ?string
    {
        if ($relativePath === null || trim($relativePath) === '') {
            return null;
        }

        $relativePath = str_replace('\\', '/', ltrim($relativePath, '/'));
        if (in_array('..', explode('/', $relativePath), true)) {
            throw new InvalidArgumentException('Image paths must stay inside the public storage disk.');
        }

        $disk = Storage::disk('public');
        if (! $disk->exists($relativePath)) {
            return null;
        }

        return self::fromAbsolutePath($disk->path($relativePath));
    }

    public static function fromAbsolutePath(string $path): ?string
    {
        if (! is_file($path)) {
            return null;
        }

        $mimeType = (new \finfo(FILEINFO_MIME_TYPE))->file($path);
        if (! is_string($mimeType) || ! str_starts_with($mimeType, 'image/')) {
            throw new RuntimeException('An expected document image has an unsupported file type.');
        }

        $contents = file_get_contents($path);
        if ($contents === false) {
            throw new RuntimeException('An expected document image could not be read.');
        }

        return 'data:' . $mimeType . ';base64,' . base64_encode($contents);
    }
}
