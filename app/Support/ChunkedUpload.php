<?php

namespace App\Support;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;

/**
 * A large file sent from the browser in pieces of CHUNK_SIZE (each request
 * stays under the server's upload limit). Pieces must arrive in order; the
 * last one completes the file.
 */
class ChunkedUpload
{
    /** Bytes per piece; the browser uses the same value. */
    public const CHUNK_SIZE = 8 * 1024 * 1024;

    /**
     * Take one piece. Returns the path of the complete file after the last
     * piece, or a JSON response (more pieces expected, or a refusal).
     */
    public static function receive(Request $request, int $maxBytes, string $extension = '.zip'): string|JsonResponse
    {
        $data = $request->validate([
            'upload_id' => ['required', 'uuid'],
            'index' => ['required', 'integer', 'min:0'],
            'chunks' => ['required', 'integer', 'min:1', 'max:'.(int) ceil($maxBytes / self::CHUNK_SIZE)],
            'size' => ['required', 'integer', 'min:1', 'max:'.$maxBytes],
            'name' => ['required', 'string', 'max:255', 'ends_with:'.$extension.','.strtoupper($extension)],
            'chunk' => ['required', 'file', 'max:'.(int) ceil(self::CHUNK_SIZE / 1024)],
        ]);

        $dir = storage_path('app/private/chunked-uploads');
        $part = $dir.'/'.$data['upload_id'].'.part';
        File::ensureDirectoryExists($dir);

        if ((int) $data['index'] === 0) {
            self::removeStaleParts($dir);
            File::put($part, '');
        } elseif (! File::exists($part) || intdiv(File::size($part), self::CHUNK_SIZE) !== (int) $data['index']) {
            return self::refuse(__('The upload was interrupted. Start it again.'));
        }

        File::append($part, (string) file_get_contents($data['chunk']->getRealPath()));

        if ((int) $data['index'] < (int) $data['chunks'] - 1) {
            return response()->json(['done' => false]);
        }

        if (File::size($part) !== (int) $data['size']) {
            File::delete($part);

            return self::refuse(__('The uploaded file is incomplete. Try again.'));
        }

        return $part;
    }

    public static function refuse(string $message): JsonResponse
    {
        return response()->json(['message' => $message], 422);
    }

    protected static function removeStaleParts(string $dir): void
    {
        foreach (File::glob($dir.'/*.part') as $stale) {
            if (File::lastModified($stale) < now()->subDay()->getTimestamp()) {
                File::delete($stale);
            }
        }
    }
}
