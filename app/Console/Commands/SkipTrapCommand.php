<?php

namespace App\Console\Commands;

use App\Models\Order;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

#[Signature('
    batch:skip-trap
    {--mode=chunk : chunk または chunkById}
')]
#[Description('Trigger a skip trap by force')]
class SkipTrapCommand extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $validator = Validator::make(
            ['mode' => $this->option('mode'),],
            ['mode' => 'in:chunk,chunkById'],
        );

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $message) {
                $this->error($message);
            }
            return self::INVALID;
        }

        $mode = $this->option('mode');

        DB::disableQueryLog();

        $baseQuery = Order::query()
            ->where('id', '<=', 1000)
            ->where('status', Order::STATUS_PENDING);

        $beforePending = (clone $baseQuery)->count();

        $updater = function ($orders) {
                        foreach ($orders as $order) {
                            $order->status = Order::STATUS_PROCESSING;
                            $order->save();
                        }
                    };

        try {
            match ($mode) {
                'chunk' => (clone $baseQuery)
                    ->chunk(100, $updater),
                'chunkById' => (clone $baseQuery)
                    ->chunkById(100, $updater),
            };
        } catch (\Throwable $e) {
            $this->error("Skip trap failed [{$mode}]: {$e->getMessage()}");
            Log::channel('batch')->error('Skip trap failed', [
                'mode' => $mode,
                'error' => $e->getMessage(),
            ]);
            return self::FAILURE;
        }

        $afterPending = (clone $baseQuery)->count();

        $updatedCount = $beforePending - $afterPending;

        if ($updatedCount === 0) {
            $this->error('No pending orders found.');
            return self::FAILURE;
        }

        $this->table([
            'label','value'
        ], [
            ['Mode', $mode],
            ['Before Pending', $beforePending],
            ['After Pending', $afterPending],
            ['Updated Count', $updatedCount],
        ]);

        Log::channel('batch')->info('Skip trap completed', [
            'mode' => $mode,
            'before_pending' => $beforePending,
            'after_pending' => $afterPending,
            'updated_count' => $updatedCount,
        ]);

        $this->info("Updated {$updatedCount} orders.");
        $this->newLine(2);
        return self::SUCCESS;
    }
}
