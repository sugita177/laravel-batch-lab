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
    batch:memory-benchmark
    {--mode=chunkById :  実行モード (all|chunk|chunkById|lazy|cursor|builder)}
    {--chunk=1000 : チャンクサイズ}
')]
#[Description('大量データ読み込みにおけるメモリ使用量をベンチマークするバッチ')]
class MemoryBenchmarkCommand extends Command
{
    private function sumAll(): array
    {
        $processed = 0;
        $totalAmount = 0;
        $orders = Order::all();
        foreach ($orders as $order) {
            $totalAmount += $order->amount;
            $processed++;
        }
        return [$processed, $totalAmount];
    }

    private function sumByChunk(int $chunkSize): array
    {
        $processed = 0;
        $totalAmount = 0;
        Order::query()->chunk($chunkSize, function ($orders) use (&$totalAmount, &$processed) {
            foreach ($orders as $order) {
                $totalAmount += $order->amount;
                $processed++;
            }
        });
        return [$processed, $totalAmount];
    }

    private function sumByChunkId(int $chunkSize): array
    {
        $processed = 0;
        $totalAmount = 0;
        Order::query()->chunkById($chunkSize, function ($orders) use (&$totalAmount, &$processed) {
            foreach ($orders as $order) {
                $totalAmount += $order->amount;
                $processed++;
            }
        });
        return [$processed, $totalAmount];
    }

    private function sumByLazyById(int $chunkSize): array
    {
        $processed = 0;
        $totalAmount = 0;
        foreach (Order::query()->lazyById($chunkSize) as $order) {
            $totalAmount += $order->amount;
            $processed++;
        }
        return [$processed, $totalAmount];
    }

    private function sumByCursor(): array
    {
        $processed = 0;
        $totalAmount = 0;
        foreach (Order::query()->cursor() as $order) {
            $totalAmount += $order->amount;
            $processed++;
        }
        return [$processed, $totalAmount];
    }

    private function sumByBuilder(int $chunkSize): array
    {
        $processed = 0;
        $totalAmount = 0;
        DB::table('orders')->select(['id', 'amount'])->orderBy('id')->chunkById($chunkSize, function ($orders) use (&$totalAmount, &$processed) {
            foreach ($orders as $order) {
                $totalAmount += $order->amount;
                $processed++;
            }
        });
        return [$processed, $totalAmount];
    }

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $validator = Validator::make(
            ['mode' => $this->option('mode'), 'chunk' => $this->option('chunk')],
            [
                'mode' => ['required', 'in:all,chunk,chunkById,lazy,cursor,builder'],
                'chunk' => ['required', 'integer','min:1','max:10000'],
            ]
        );

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $message) {
                $this->error($message);
            }
            return self::INVALID;
        }

        $mode = $this->option('mode');
        $chunkSize = (int) $this->option('chunk');

        DB::disableQueryLog();

        // 計測の骨格イメージ
        $startNs = hrtime(true);
        
        try {
            [$processed, $totalAmount] = match($mode) {
                'all' => $this->sumAll(),
                'chunk' => $this->sumByChunk($chunkSize),
                'chunkById' => $this->sumByChunkId($chunkSize),
                'lazy' => $this->sumByLazyById($chunkSize),
                'cursor' => $this->sumByCursor(),
                'builder' => $this->sumByBuilder($chunkSize),
            };
        } catch (\Throwable $e) {
            $this->error("Benchmark failed [{$mode}]: {$e->getMessage()}");
            Log::channel('batch')->error('Benchmark failed', [
                'mode' => $mode,
                'error' => $e->getMessage(),
            ]);
            return self::FAILURE;
        }
        
        $durationMs = round((hrtime(true) - $startNs) / 1_000_000, 1);
        $peakMb = round(memory_get_peak_usage(true) / 1024 / 1024, 2);

        $this->table([
            'label','value'
        ], [
            ['Mode', $mode],
            ['ChunkSize', $chunkSize],
            ['Processed Count', $processed],
            ['Total Amount', $totalAmount],
            ['Duration (ms)', $durationMs],
            ['Peak Memory (MB)', $peakMb]
        ]);

        Log::channel('batch')->info('Batch completed', [
            'mode' => $mode,
            'chunk_size' => $chunkSize,
            'processed_count' => $processed,
            'total_amount' => $totalAmount,
            'duration_ms' => $durationMs,
            'peak_memory_mb' => $peakMb
        ]);

        $this->info("Done in {$durationMs} ms");
        $this->newLine(2);

        return self::SUCCESS;
    }
}
