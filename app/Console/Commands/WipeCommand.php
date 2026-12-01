<?php

namespace App\Console\Commands;

use App\Services\DataWipe;
use App\Support\DataGroups;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;

/**
 * Delete data groups from the command line, like "Delete data" on the Data
 * page. Superadmin accounts, the sites and their settings always stay.
 */
#[Signature('cms:wipe
    {groups?* : Groups to delete (see --list)}
    {--list : Show the groups with their number of records}
    {--no-backup : Skip the backup taken first}
    {--force : Do not ask for confirmation}')]
#[Description('Delete groups of data (after a backup)')]
class WipeCommand extends Command
{
    public function handle(DataWipe $wipe): int
    {
        $counts = DataGroups::counts();

        if ($this->option('list') || $this->argument('groups') === []) {
            $this->table(['Group', 'Records', 'What'], collect(DataGroups::labels())->map(fn (string $label, string $group) => [
                "{$group} ({$label})", $counts[$group], DataGroups::descriptions()[$group],
            ])->values()->all());

            return self::SUCCESS;
        }

        /** @var list<string> $asked */
        $asked = (array) $this->argument('groups');
        $unknown = array_diff($asked, array_keys(DataGroups::TABLES));

        if ($unknown !== []) {
            $this->error('Unknown groups: '.implode(', ', $unknown).'. See php artisan cms:wipe --list.');

            return self::FAILURE;
        }

        $groups = DataGroups::normalize($asked);

        if (! $this->option('force') && ! $this->confirm('Permanently delete: '.implode(', ', $groups).'?')) {
            return self::FAILURE;
        }

        if (! $this->option('no-backup')) {
            $this->info('Backing up first…');

            if (Artisan::call('backup:run', ['--disable-notifications' => true]) !== 0) {
                $this->error('The backup failed, so nothing was deleted: '.trim(Artisan::output()));

                return self::FAILURE;
            }
        }

        foreach ($wipe->handle($groups, 'console') as $group => $count) {
            $this->line("{$group}: {$count} records deleted");
        }

        return self::SUCCESS;
    }
}
