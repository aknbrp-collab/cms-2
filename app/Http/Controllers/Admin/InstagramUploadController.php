<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Jobs\PrepareInstagramImport;
use App\Services\InstagramImports;
use App\Support\ChunkedUpload;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Upload an Instagram export in pieces, and serve its unpacked photos to the
 * import preview.
 */
class InstagramUploadController extends Controller
{
    public function upload(Request $request, InstagramImports $imports): JsonResponse
    {
        $result = ChunkedUpload::receive($request, (int) config('cms.backup_upload_max_mb') * 1024 * 1024);

        if ($result instanceof JsonResponse) {
            return $result;
        }

        $import = (string) Str::uuid();
        File::ensureDirectoryExists($imports->dir($import));
        File::move($result, $imports->dir($import).'/export.zip');

        $imports->setStatus($import, ['state' => 'queued', 'user_id' => $request->user()?->getKey()]);
        PrepareInstagramImport::dispatch($import);

        return response()->json(['done' => true, 'import' => $import]);
    }

    public function photo(Request $request, InstagramImports $imports, string $import, string $key, int $number): BinaryFileResponse
    {
        abort_unless(($imports->status($import)['user_id'] ?? null) === $request->user()?->getKey(), 404);
        abort_unless(preg_match('/^[0-9a-f]{40}$/', $key) === 1, 404);

        $file = collect($imports->manifest($import))->firstWhere('key', $key)['files'][$number] ?? null;
        abort_unless(is_string($file) && File::exists($file), 404);

        return response()->file($file, ['Cache-Control' => 'private, max-age=3600']);
    }
}
