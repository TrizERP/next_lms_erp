<?php

namespace App\Services\ImageLibrary;

use App\Models\ImageLibrary\ImageFile;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Where the library's files live and how to reach them.
 *
 * Two places, chosen per picture:
 *   public   public/image_library/{asset}/{kind}.{ext}      readable straight from the CDN. For CC0 / public-domain / CC BY
 *            pictures in the platform library, which a deck or video renderer fetches without a signed URL.
 *   private  image_library/{school}/{asset}/{kind}.{ext}    short-lived signed URLs only. For CC BY-SA (decks only),
 *            publisher-textbook pictures, and every school's own uploads - none of which may be world-readable.
 *
 * The disk is config('image_library.storage.disk') - Spaces in production - so a test can point it at `local`.
 * Keys use the asset id, never the SHA-256: identical bytes can belong to a public platform picture and a private school
 * copy at once, and they must not share (or delete) each other's object.
 */
final class ImageStorage
{
    public function disk(): string
    {
        return (string) config('image_library.storage.disk', 'digitalocean');
    }

    public function path(int $assetId, int $tenantId, string $kind, string $extension, bool $public): string
    {
        $file = $kind . '.' . $extension;

        return $public
            ? trim((string) config('image_library.storage.public_prefix'), '/') . "/{$assetId}/{$file}"
            : trim((string) config('image_library.storage.private_prefix'), '/') . "/{$tenantId}/{$assetId}/{$file}";
    }

    public function put(string $path, string $bytes, bool $public): void
    {
        Storage::disk($this->disk())->put($path, $bytes, $public ? 'public' : 'private');
    }

    public function get(string $path): string
    {
        return Storage::disk($this->disk())->get($path);
    }

    /** @param array<int,string> $paths */
    public function delete(array $paths): void
    {
        $paths = array_values(array_filter($paths));
        if ($paths !== []) {
            Storage::disk($this->disk())->delete($paths);
        }
    }

    /** A URL the browser, a deck renderer or a video renderer can fetch, or null when none can be made (no such object, local disk). */
    public function url(ImageFile $file): ?string
    {
        if ($file->is_public) {
            $base = rtrim((string) config('image_library.storage.public_base_url'), '/');

            return $base === '' ? null : $base . '/' . ltrim($file->path, '/');
        }

        try {
            return Storage::disk($file->disk)->temporaryUrl(
                $file->path,
                now()->addMinutes((int) config('image_library.storage.signed_url_minutes', 20))
            );
        } catch (Throwable) {
            // The local disk cannot sign URLs. Callers treat null as "no URL" rather than failing the whole listing.
            return null;
        }
    }
}
