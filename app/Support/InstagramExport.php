<?php

namespace App\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use RuntimeException;
use ZipArchive;

/**
 * Reads the posts from an Instagram data export (.zip, JSON format, from
 * "Accounts Center → Your information and permissions → Download your
 * information").
 *
 * Posts are in content/posts_1.json (newer exports nest it in
 * your_instagram_activity/, sometimes inside a top folder), as a list of
 * {"media": [{"uri", "creation_timestamp", "title"}…], "title"?, "creation_timestamp"?}.
 * Media paths are relative to the export root.
 */
class InstagramExport
{
    public const IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp', 'heic'];

    public function __construct(protected string $zipPath) {}

    /**
     * The posts, oldest first.
     *
     * @return list<array{key: string, date: string, caption: string, images: list<string>, videos: int}>
     */
    public function posts(): array
    {
        $zip = $this->open();
        $names = [];

        for ($index = 0; $index < $zip->numFiles; $index++) {
            $names[] = str_replace('\\', '/', (string) $zip->getNameIndex($index));
        }

        $postFiles = array_values(array_filter($names, fn (string $name) => (bool) preg_match('#(^|/)content/posts_\d+\.json$#', $name)));

        if ($postFiles === []) {
            $zip->close();

            throw new RuntimeException(__('No posts found. Export your Instagram data in JSON format (not HTML) and upload the whole .zip.'));
        }

        $lookup = array_flip($names);
        $posts = [];

        foreach ($postFiles as $file) {
            $root = (string) preg_replace('#(your_instagram_activity/)?content/posts_\d+\.json$#', '', $file);
            $items = json_decode((string) $zip->getFromName($file), true);

            foreach (is_array($items) ? $items : [] as $item) {
                if (! is_array($item) || ! is_array($item['media'] ?? null) || $item['media'] === []) {
                    continue;
                }

                $media = array_values(array_filter($item['media'], 'is_array'));
                $first = $media[0] ?? [];
                $images = [];
                $videos = 0;

                foreach ($media as $entry) {
                    $uri = ltrim((string) ($entry['uri'] ?? ''), '/');
                    $path = isset($lookup[$root.$uri]) ? $root.$uri : (isset($lookup[$uri]) ? $uri : null);

                    if ($path === null) {
                        continue;
                    }

                    in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), self::IMAGE_EXTENSIONS, true)
                        ? $images[] = $path
                        : $videos++;
                }

                $timestamp = (int) ($item['creation_timestamp'] ?? $first['creation_timestamp'] ?? 0);

                $posts[] = [
                    'key' => sha1((string) ($first['uri'] ?? json_encode($item))),
                    'date' => Carbon::createFromTimestamp($timestamp ?: time())->toIso8601String(),
                    'caption' => self::fixEncoding(trim((string) ($item['title'] ?? $first['title'] ?? ''))),
                    'images' => $images,
                    'videos' => $videos,
                ];
            }
        }

        $zip->close();

        usort($posts, fn (array $a, array $b) => strcmp($a['date'], $b['date']));

        return array_values(collect($posts)->unique('key')->all());
    }

    /**
     * Copy the photos of the posts out of the zip into $dir/{key}/{n}.{ext}.
     *
     * @param  list<array{key: string, images: list<string>}>  $posts
     * @return array<string, list<string>> key => extracted file paths
     */
    public function extractImages(array $posts, string $dir): array
    {
        $zip = $this->open();
        $extracted = [];

        foreach ($posts as $post) {
            foreach ($post['images'] as $number => $entry) {
                $content = $zip->getFromName($entry);

                if ($content === false) {
                    continue;
                }

                $target = $dir.'/'.$post['key'].'/'.$number.'.'.strtolower(pathinfo($entry, PATHINFO_EXTENSION));
                File::ensureDirectoryExists(dirname($target));
                File::put($target, $content);
                $extracted[$post['key']][] = $target;
            }
        }

        $zip->close();

        return $extracted;
    }

    /**
     * Instagram writes UTF-8 text as escaped single bytes ("Ã©" for "é",
     * "ð\u009f\u0098\u008a" for an emoji). Turn those bytes back into UTF-8.
     */
    public static function fixEncoding(string $text): string
    {
        if ($text === '' || preg_match('/[^\x00-\xFF]/u', $text)) {
            return $text;
        }

        $bytes = mb_convert_encoding($text, 'ISO-8859-1', 'UTF-8');

        return mb_check_encoding($bytes, 'UTF-8') ? $bytes : $text;
    }

    /**
     * Title for an article: the first line of the caption without hashtags,
     * at most 100 characters.
     */
    public static function title(string $caption, Carbon $date): string
    {
        $line = Str::of($caption)->explode("\n")->map(fn (string $line) => trim((string) preg_replace('/#\w+/u', '', $line)))->first(fn (string $line) => $line !== '');

        return $line ? Str::limit(Str::squish($line), 100) : __('Instagram post :date', ['date' => $date->translatedFormat('d F Y')]);
    }

    /**
     * Hashtags and words of a caption, lower case, for category suggestions.
     *
     * @return list<string>
     */
    public static function words(string $caption): array
    {
        preg_match_all('/[\p{L}\p{N}]{3,}/u', Str::lower($caption), $matches);

        return array_values(array_unique($matches[0]));
    }

    protected function open(): ZipArchive
    {
        $zip = new ZipArchive;

        if ($zip->open($this->zipPath) !== true) {
            throw new RuntimeException(__('The file is not a readable .zip.'));
        }

        return $zip;
    }
}
