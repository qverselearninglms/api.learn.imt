<?php

namespace App\Modules\Document\Services;

use GuzzleHttp\Promise\Utils as PromiseUtils;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * WHERE STUDENT/ADMISSION DOCUMENTS ACTUALLY LIVE, AND HOW TO GET A URL:
 * shared by DocumentService (StudentDocument) and ApplicationService
 * (ApplicationDocument) so both upload/delete the same way regardless of
 * which module owns the document row. Driven entirely by
 * config('filesystems.documents') (env DOCUMENTS_DISK) — see that config
 * file's comment for the full explanation of each mode.
 *
 * The one thing to know if you're just trying to show a document/image to
 * the frontend: call urlFor($document->file_path, $fallbackRouteUrl). On
 * 'cloudinary' this returns the real, permanent, public URL that was
 * captured at upload time (no extra API call) — hand it straight to
 * <img src> or <a href>. On 'local' it returns $fallbackRouteUrl instead
 * (this app's own authenticated download route), since local disk has no
 * public URL at all.
 */
class DocumentStorage
{
    /**
     * Uploads the file and returns what to save into the document row's
     * file_path column — a full Cloudinary URL on 'cloudinary' (Cloudinary
     * hands back the real secure_url as part of the upload response, for
     * free, so there's no reason to store anything less than that), or the
     * usual relative storage key on every other disk ('local' by default).
     */
    public static function store(UploadedFile $file, string $folder, string $filename): string
    {
        if (config('filesystems.documents') === 'cloudinary') {
            // resource_type: 'auto' matters — student/admission documents
            // include PDFs and Word docs alongside images, and Cloudinary
            // defaults an upload to resource_type "image" (which REJECTS
            // non-image files) unless told to detect the type itself.
            return cloudinary()->upload($file->getRealPath(), [
                'folder' => $folder,
                'public_id' => pathinfo($filename, PATHINFO_FILENAME),
                'resource_type' => 'auto',
            ])->getSecurePath();
        }

        return $file->storeAs($folder, $filename, config('filesystems.documents'));
    }

    /**
     * Uploads several files concurrently instead of one at a time. A real
     * application submission attaches 4-8 documents; store()'d
     * sequentially, each is a blocking ~1s Cloudinary round-trip, so 8
     * documents alone can exceed a frontend's request timeout (confirmed
     * in production). Cloudinary's SDK already exposes
     * uploadAsync() (a Guzzle promise) under upload()'s hood, so issuing
     * every request before waiting on any of them takes roughly as long as
     * the slowest single upload instead of the sum of all of them - no
     * queue infrastructure needed for that win.
     *
     * @param array<string, array{0: UploadedFile, 1: string, 2: string}> $items keyed however the caller wants the results back - each value is [file, folder, filename], same arguments as store()
     * @return array<string, string> same keys as $items, each mapped to what store() would have returned for it
     */
    public static function storeMany(array $items): array
    {
        if ($items === []) {
            return [];
        }

        if (config('filesystems.documents') !== 'cloudinary') {
            return array_map(static fn (array $item) => self::store(...$item), $items);
        }

        $promises = [];
        foreach ($items as $key => [$file, $folder, $filename]) {
            $promises[$key] = cloudinary()->uploadApi()->uploadAsync($file->getRealPath(), [
                'folder' => $folder,
                'public_id' => pathinfo($filename, PATHINFO_FILENAME),
                'resource_type' => 'auto',
            ]);
        }

        // Never fails a submission because of the parallel path (2026-11-19):
        // if it throws, each file is uploaded on its own as before.
        try {
            $responses = PromiseUtils::unwrap($promises);
            $urls = array_map(static fn ($response) => (string) ($response['secure_url'] ?? ''), $responses);
            if (! in_array('', $urls, true)) {
                return $urls;
            }
            Log::warning('Parallel Cloudinary upload returned no URL; uploading one by one');
        } catch (\Throwable $e) {
            Log::warning('Parallel Cloudinary upload failed; uploading one by one', ['error' => $e->getMessage()]);
        }

        return array_map(static fn (array $item) => self::store(...$item), $items);
    }

    /**
     * Deletes the underlying file given whatever was saved into file_path
     * — detects which disk it actually belongs to from the value's own
     * shape (a URL vs. a relative key) rather than trusting the CURRENT
     * config('filesystems.documents'), so this keeps deleting old rows
     * correctly even after the disk setting is changed later.
     */
    public static function delete(string $storedPath): void
    {
        if (self::isUrl($storedPath)) {
            self::deleteFromCloudinary($storedPath);

            return;
        }

        Storage::disk(config('filesystems.documents'))->delete($storedPath);
    }

    /**
     * The URL to actually hand the frontend. $fallbackRouteUrl is only
     * used for a storage key that isn't already a URL (i.e. a 'local'-disk
     * row) — pass the app's own authenticated download route for it,
     * e.g. route('documents.download', ['document' => $document->id]).
     */
    public static function urlFor(string $storedPath, string $fallbackRouteUrl): string
    {
        return self::isUrl($storedPath) ? $storedPath : $fallbackRouteUrl;
    }

    /** Whether a stored file_path value is already a real URL (Cloudinary) vs. a relative storage key (local disk). */
    public static function isUrl(string $storedPath): bool
    {
        return str_starts_with($storedPath, 'http://') || str_starts_with($storedPath, 'https://');
    }

    /**
     * Cloudinary's destroy API needs the public_id AND the resource_type
     * (image/raw/video) it was uploaded under — both are recoverable
     * straight from the secure_url Cloudinary itself generated, since it
     * always follows .../{resource_type}/upload/[v{version}/]{public_id}.
     * {ext}. A row is only ever created with a URL Cloudinary produced
     * (see store() above), so this format is trusted, not guessed.
     */
    private static function deleteFromCloudinary(string $url): void
    {
        if (! preg_match('#/(image|raw|video)/upload/(?:v\d+/)?(.+?)(?:\.[a-zA-Z0-9]+)?$#', $url, $matches)) {
            Log::warning('Could not parse a Cloudinary public_id out of a stored document URL — skipping remote delete', ['url' => $url]);

            return;
        }

        // invalidate: true asks Cloudinary to purge the CDN edge cache too —
        // without it, destroy() correctly removes the asset (confirmed via
        // the Admin API — it 404s immediately after) but a previously
        // cached copy can keep being served from the CDN for a while.
        cloudinary()->destroy($matches[2], ['resource_type' => $matches[1], 'invalidate' => true]);
    }
}
