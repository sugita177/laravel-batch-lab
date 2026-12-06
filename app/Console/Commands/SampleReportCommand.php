<?php

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

#[Signature('
    batch:sample-report
    {--date= : 対象日(Y-m-d形式)。 未指定の場合は当日}
    {--count=10 : 処理するダミー件数。1〜100の範囲}
    {--dry-run : 実行せずに検証する}
')]
#[Description('ダミーデータのレポートバッチ')]
class SampleReportCommand extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $targetDate = $this->option('date') ?? now()->toDateString();
        $validator = Validator::make(
            ['date' => $targetDate, 'count' => $this->option('count')],
            [
                'date' => ['required','date_format:Y-m-d'],
                'count' => ['required', 'integer','min:1','max:100'],
            ]
        );

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $message) {
                $this->error($message);
            }
            return self::INVALID;
        }

        $count = (int) $this->option('count');
        $dryRun = (bool) $this->option('dry-run');
        $runId = Str::uuid()->toString();

        $startNs = hrtime(true);

        Log::channel('batch')->info('Batch started', [
            'run_id' => $runId,
            'command' => $this->getName(),
            'target_date' => $targetDate,
            'count' => $count,
            'dry_run' => $dryRun,
        ]);

        try {
            $this->withProgressBar(range(1, $count), function(int $i) use ($dryRun) {
                usleep(30_000);
                if (!$dryRun) {
                    // このバッチでは書き込みなどの副作用のある処理はしない
                }
            });
        } catch (\Throwable $e) {
            $this->newLine();
            $this->error("Batch failed [run_id={$runId}]: {$e->getMessage()}");

            Log::channel('batch')->error('Batch failed', [
                'run_id' => $runId,
                'command' => $this->getName(),
                'error' => $e->getMessage(),
            ]);
            return self::FAILURE;
        }
        $this->newLine(2);

        $durationMs = round((hrtime(true) - $startNs) / 1_000_000, 1);

        $this->table([
            'label','value'
        ], [
            ['Run ID',$runId],
            ['Target Date',$targetDate],
            ['Dry Run',$dryRun ? 'true':'false'],
            ['Processed Count',$count],
            ['Duration (ms)',$durationMs],
        ]);

        Log::channel('batch')->info('Batch completed', [
            'run_id' => $runId,
            'processed_count' => $count,
            'duration_ms' => $durationMs
        ]);

        $this->info("Done in {$durationMs} ms");

        return self::SUCCESS;
    }
}
