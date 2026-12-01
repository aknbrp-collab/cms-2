<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use Throwable;

/**
 * Whether background jobs (emails, WhatsApp, SIAKAD calls, backups) are
 * being processed.
 */
class QueueHealth
{
    /**
     * @return array{ok: bool, message: string}
     */
    public static function check(): array
    {
        $connection = (string) config('queue.default');

        try {
            return match (config("queue.connections.{$connection}.driver")) {
                'sync' => ['ok' => true, 'message' => __('Jobs run immediately (sync).')],
                'redis' => self::horizon(),
                'database' => self::databaseQueue((string) config("queue.connections.{$connection}.table", 'jobs')),
                default => ['ok' => true, 'message' => $connection],
            };
        } catch (Throwable $exception) {
            return ['ok' => false, 'message' => __('Could not check the queue: :error', ['error' => $exception->getMessage()])];
        }
    }

    /**
     * @return array{ok: bool, message: string}
     */
    protected static function horizon(): array
    {
        $running = app(MasterSupervisorRepository::class)->all() !== [];

        return $running
            ? ['ok' => true, 'message' => __('Horizon is running.')]
            : ['ok' => false, 'message' => __('Horizon is not running: queued work (emails, WhatsApp, SIAKAD calls, backups) waits. Start it with Supervisor (deploy/horizon.conf).')];
    }

    /**
     * @return array{ok: bool, message: string}
     */
    protected static function databaseQueue(string $table): array
    {
        $oldest = DB::table($table)->whereNull('reserved_at')->min('available_at');
        $stuck = $oldest !== null && (int) $oldest < now()->subMinutes(5)->getTimestamp();

        return $stuck
            ? ['ok' => false, 'message' => __('Jobs have been waiting for more than 5 minutes: is the queue worker running (php artisan queue:work)?')]
            : ['ok' => true, 'message' => __('No jobs waiting too long.')];
    }
}
