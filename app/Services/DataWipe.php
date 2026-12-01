<?php

namespace App\Services;

use App\Support\Audit;
use App\Support\DataGroups;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * Delete the chosen data groups (DataGroups) in one transaction: rows in
 * foreign-key order, with the SEO data and file records of their models;
 * the files themselves are removed after the commit, so a failure leaves
 * every file in place. Run by the WipeData job after a backup.
 */
class DataWipe
{
    /**
     * @param  list<string>  $groups
     * @return array<string, int> rows deleted per group
     */
    public function handle(array $groups, ?string $actor = null): array
    {
        $groups = DataGroups::normalize($groups);
        $tables = DataGroups::tables($groups);
        $aliases = DataGroups::morphAliases($tables);
        $counts = array_intersect_key(DataGroups::counts(), array_flip($groups));
        $staffIds = in_array(DataGroups::STAFF, $groups, true) ? array_values(DataGroups::staffIds()->all()) : [];
        $folders = $this->mediaFolders($aliases);

        DB::transaction(function () use ($tables, $aliases, $staffIds) {
            $wipesAudit = in_array('audit_logs', $tables, true) && DB::getDriverName() === 'pgsql';

            if ($wipesAudit) {
                // The audit log is append-only; only this wipe may empty it.
                DB::statement('ALTER TABLE audit_logs DISABLE TRIGGER audit_logs_no_update_delete');
            }

            if ($aliases !== []) {
                Media::query()->whereIn('model_type', $aliases)->delete();
                DB::table('seo_meta')->whereIn('seoable_type', $aliases)->delete();
            }

            foreach ($this->deletionOrder($tables) as $table) {
                DB::table($table)->delete();
            }

            $this->deleteAccounts($staffIds);

            if ($wipesAudit) {
                DB::statement('ALTER TABLE audit_logs ENABLE TRIGGER audit_logs_no_update_delete');
            }
        });

        // After the commit: a failed transaction leaves every file in place.
        foreach ($folders as [$disk, $folder]) {
            Storage::disk($disk)->deleteDirectory($folder);
        }

        // Written last, so it stays even when the audit log itself was emptied.
        Audit::record('data.wiped', meta: ['groups' => $groups, 'rows' => $counts, 'files' => count($folders), 'by' => $actor]);

        return $counts;
    }

    /**
     * Tables in an order where every table comes before the tables it points at.
     *
     * @param  list<string>  $tables
     * @return list<string>
     */
    public function deletionOrder(array $tables): array
    {
        $pointsAt = [];
        foreach ($tables as $table) {
            $pointsAt[$table] = collect(Schema::getForeignKeys($table))
                ->pluck('foreign_table')
                ->filter(fn (string $target) => $target !== $table && in_array($target, $tables, true))
                ->unique()->values()->all();
        }

        $order = [];
        $remaining = $pointsAt;

        while ($remaining !== []) {
            // Tables nothing remaining points at can go now.
            $free = array_keys(array_filter(
                $remaining,
                fn (array $targets, string $table) => ! collect($remaining)->contains(fn (array $others) => in_array($table, $others, true)),
                ARRAY_FILTER_USE_BOTH,
            ));

            if ($free === []) {
                throw new RuntimeException('The tables point at each other in a circle: '.implode(', ', array_keys($remaining)));
            }

            foreach ($free as $table) {
                $order[] = $table;
                unset($remaining[$table]);
            }
        }

        return $order;
    }

    /**
     * Folders of the files of these models: each media record keeps its
     * file and conversions in its own folder.
     *
     * @param  list<string>  $aliases
     * @return list<array{0: string, 1: string}> disk, folder
     */
    protected function mediaFolders(array $aliases): array
    {
        if ($aliases === []) {
            return [];
        }

        $folders = [];

        foreach (Media::query()->whereIn('model_type', $aliases)->get() as $media) {
            $folder = dirname($media->getPathRelativeToRoot());

            if ($folder !== '.' && $folder !== '') {
                $folders[$media->disk.'|'.$folder] = [$media->disk, $folder];
            }
        }

        return array_values($folders);
    }

    /**
     * Staff accounts and what only belongs to them. What they wrote stays:
     * those references are set to null by the database.
     *
     * @param  list<string>  $ids
     */
    protected function deleteAccounts(array $ids): void
    {
        foreach (array_chunk($ids, 500) as $chunk) {
            DB::table('model_has_roles')->where('model_type', 'user')->whereIn('model_id', $chunk)->delete();
            DB::table('model_has_permissions')->where('model_type', 'user')->whereIn('model_id', $chunk)->delete();
            DB::table('sessions')->whereIn('user_id', $chunk)->delete();
            DB::table('notifications')->where('notifiable_type', 'user')->whereIn('notifiable_id', $chunk)->delete();
            DB::table('password_reset_tokens')->whereIn('email', DB::table('users')->whereIn('id', $chunk)->select('email'))->delete();
            DB::table('users')->whereIn('id', $chunk)->delete();
        }
    }
}
