<?php

namespace Database\Seeders;

use App\Models\Order;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class OrderSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        DB::disableQueryLog();

        $total = 100_000;
        $chunkSize = 1_000;
        $now = now()->toDateTimeString();

        // 既存データがある場合に重複しないよう TRUNCATE または件数チェックを入れる
        DB::table('orders')->truncate();

        // $total / $chunkSize 回ループし、1,000件分の連想配列を作って DB::table('orders')->insert($rows) を呼ぶ
        // order_no は sprintf('ORD-%08d', $seq) のようにすると高速かつ確実に一意になります
        // 8割を 'pending'、2割を 'completed' 等に混ぜておくと、条件絞り込みバッチの検証がしやすいです
        for ($offset = 0; $offset < $total; $offset += $chunkSize) {
            $rows = [];

            for ($i = 1; $i <= $chunkSize; $i++) {
                $seq = $offset + $i;
                $isCompleted = ($seq % 5 === 0);

                $rows[] = [
                    'order_no' => sprintf('ORD-%08d', $seq),
                    'status' => $isCompleted ? Order::STATUS_COMPLETED : Order::STATUS_PENDING,
                    'amount' => random_int(1_000, 50_000),
                    'processed_at' => $isCompleted ? $now : null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            DB::table('orders')->insert($rows);
        }
    }
}
