<?php
namespace Andmarruda\Lpb\Console;

use Andmarruda\Lpb\Contracts\LiveRepositoryInterface;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Delete live sessions older than live.retention_days (ADR 16).
 */
class LivePruneCommand extends Command
{
    protected $signature = 'lpb:live:prune {--days= : Retention in days, instead of live.retention_days}';

    protected $description = 'Delete old live build sessions and their operations';

    public function handle(LiveRepositoryInterface $sessions): int
    {
        $days = (int) ($this->option('days') ?? config('laravel-page-builder.live.retention_days', 30));
        $count = $sessions->prune(Carbon::now()->subDays($days));
        $this->info("Deleted {$count} live session(s).");
        return self::SUCCESS;
    }
}
