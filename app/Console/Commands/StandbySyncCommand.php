<?php

namespace App\Console\Commands;

use App\Services\Standby\StandbyStatus;
use App\Services\Standby\StandbySync;
use App\Support\Standby;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Nightly job of a standby copy (docs/standby.md). Refuses to run anywhere
 * else: it replaces all data on this server.
 */
#[Signature('cms:standby-sync {--force : Restore the newest backup even when this copy already has it}')]
#[Description('Standby copy only: fetch the newest backup of the live server and restore it here')]
class StandbySyncCommand extends Command
{
    public function handle(StandbySync $sync, StandbyStatus $status): int
    {
        if (! Standby::enabled()) {
            $this->error('This is not a standby copy (CMS_STANDBY is not true). Nothing was changed.');

            return self::FAILURE;
        }

        // Not in the database, which is replaced while this runs. The system
        // releases the lock when the process ends, also after a power cut.
        $lock = fopen(storage_path('framework/standby-sync.lock'), 'c');

        if ($lock === false || ! flock($lock, LOCK_EX | LOCK_NB)) {
            $this->warn('A sync is already running.');

            return self::SUCCESS;
        }

        try {
            $state = $sync->run((bool) $this->option('force'));
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }

        $result = $status->get();

        if ($state === 'ok') {
            $this->info('Up to date with '.$result['backup'].'.');

            return self::SUCCESS;
        }

        $this->error(ucfirst($state).': '.$result['message']);

        return self::FAILURE;
    }
}
