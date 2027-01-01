<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class PruneTrafficBatches extends Command
{
    protected $signature = 'traffic:prune-batches
        {--days=90 : Retain completed receipts newer than this many days}
        {--dry-run : Preview eligible receipts without deleting}';
    protected $description = 'Prune completed traffic batch receipts past the retention window';

    public function handle(): int
    {
        $days = filter_var($this->option('days'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 3650]]);
        if ($days === false) {
            $this->error('Specify a retention of 1 to 3650 days.');
            return self::FAILURE;
        }
        if (!Schema::hasTable('v2_traffic_batches') || !Schema::hasTable('v2_traffic_batch_tasks')) {
            $this->error('Traffic batch tables are missing.');
            return self::FAILURE;
        }

        $started = microtime(true);
        $cutoff = now()->subDays($days)->timestamp;
        // Only completed receipts without any outstanding task are eligible. Pending or
        // failed work keeps its receipt so the evidence and replay path stay intact.
        $eligible = DB::table('v2_traffic_batches')
            ->whereNotNull('completed_at')
            ->where('completed_at', '<', $cutoff)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('v2_traffic_batch_tasks')
                ->whereColumn('receipt_id', 'v2_traffic_batches.id'));
        $summary = (clone $eligible)->selectRaw('COUNT(*) AS n, MIN(completed_at) AS oldest, MAX(completed_at) AS newest, MAX(id) AS last_id')->first();
        $this->info(sprintf('Retention: %d days, eligible: %d, oldest: %s, newest: %s', $days, $summary->n,
            $summary->oldest === null ? '-' : date(DATE_ATOM, $summary->oldest),
            $summary->newest === null ? '-' : date(DATE_ATOM, $summary->newest)));

        if ($this->option('dry-run') || $summary->n === 0) {
            return self::SUCCESS;
        }

        $deleted = 0;
        (clone $eligible)->where('id', '<=', $summary->last_id)->select('id')
            ->chunkById(1000, function ($rows) use ($eligible, &$deleted) {
                $deleted += (clone $eligible)->whereIntegerInRaw('id', $rows->pluck('id'))->delete();
            });
        $this->info(sprintf('Deleted: %d in %.2f seconds', $deleted, microtime(true) - $started));
        return self::SUCCESS;
    }
}
