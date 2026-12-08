# Chapter 2: 大量データ処理とメモリ管理

- **学習日**: 2026-12-06 〜 2026-12-08
- **ブランチ**: `feat/chapter-02-memory-management`

## 1. この章の目的・背景

- 10万件規模のデータを高速に生成し、`Model::all()` による OOM（メモリ枯渇）を実測で再現する。
- `chunk()` / `chunkById()` / `lazyById()` / `cursor()` / Query Builder の内部挙動（SQL・PDO バッファリング・モデル生成コスト）を比較する。
- 更新を伴う処理で `chunk()` を使った際に起きるレコードスキップの罠と、`EXPLAIN` による実行計画確認を習得する。

## 2. 学んだ要点・仕組み

- **高速バルクインサート（`OrderSeeder`）**:
  - `Model::create()` を10万回回すと N+1 INSERT・Eloquent 生成・クエリログ蓄積で極端に遅くなる。
  - `DB::disableQueryLog()` でクエリ履歴のメモリ蓄積を止め、`DB::table()->insert()` を 1,000件単位で分割実行することで MySQL プレースホルダ上限（65,535個）を回避しつつ高速投入できる（10万件で `3,406 ms`）。
  - Query Builder の `insert()` は `created_at` / `updated_at` を自動付与しないため明示設定が必要。
- **大量データ読み込み手法の比較**:
  - `Order::all()` は 10万個の Eloquent モデルを一斉に生成するため、`memory_limit = 128M` 環境では即座に OOM（`Model.php:810` のインスタンス生成で Fatal Error）になる。
  - `chunk()` は `LIMIT / OFFSET` を使うため、後半になるほど読み捨て行が増えて遅くなる。
  - `chunkById()` / `lazyById()` は `WHERE id > $lastId ORDER BY id LIMIT $size` のキーセットページネーションを使うため高速で、かつ更新を伴う処理でも安全。
  - `cursor()` は PDO 非バッファリングクエリで1行ずつフェッチするため省メモリだが、ループ中に同じ DB 接続で別クエリ（`UPDATE` 等）を発行できない制約がある（読み取り専用向き）。
  - `DB::table()->select(...)->chunkById()`（Query Builder）は Eloquent モデルを生成しないため圧倒的に高速・軽量。
- **更新を伴う処理での `chunk()` レコードスキップの罠**:
  - `WHERE status = 'pending'` のような条件カラムを更新しながら `chunk()`（OFFSET）を回すと、更新済みレコードが結果から抜けて後続レコードが繰り上がるため、次の `OFFSET` でレコードが丸ごとスキップされる。
  - クエリビルダはミュータブルなため、変数（`$baseQuery`）を使い回す場合は `(clone $baseQuery)` を使う。

## 3. 検証結果・コマンド例

実装対象: `app/Models/Order.php`, `database/migrations/2026_12_06_030358_create_orders_table.php`, `database/seeders/OrderSeeder.php`, `app/Console/Commands/MemoryBenchmarkCommand.php`, `app/Console/Commands/SkipTrapCommand.php`

### 3-1. 10万件ベンチマーク（`batch:memory-benchmark`）

```bash
# OOM 再現
docker compose exec app php artisan batch:memory-benchmark --mode=all
# -> PHP Fatal error: Allowed memory size of 134217728 bytes exhausted

# 省メモリ5手法の比較（100,000件, chunk=1000, Total Amount=2545660507 で全モード一致）
for m in chunk chunkById lazy cursor builder; do
  docker compose exec app php artisan batch:memory-benchmark --mode=$m
done
```

| モード | 所要時間 (ms) | ピークメモリ (MB) | 備考 |
| :--- | :---: | :---: | :--- |
| `all` | - | > 128 (OOM) | `Model.php:810` で Fatal Error |
| `chunk` | 2,788.2 | 30 | `OFFSET` 増大により `chunkById` の約2倍遅い |
| `chunkById` | 1,370.4 | 30 | キーセットページネーションで安定 |
| `lazy` (`lazyById`) | 1,334.4 | 30 | `LazyCollection` により `foreach` で記述可能 |
| `cursor` | 1,658.0 | 38 | 非バッファリングクエリ（読み取り専用向き） |
| `builder` | 72.6 | 28 | Query Builder + `select` 絞り込みで圧倒的に最速 |

### 3-2. `chunk()` レコードスキップ再現（`batch:skip-trap`）

対象: `id <= 1000` かつ `status = 'pending'`（800件）を 100件ずつ `processing` に更新。

```bash
docker compose exec app php artisan batch:skip-trap --mode=chunk
# -> Before Pending: 800 / Updated Count: 400 / After Pending: 400（半数スキップ）

docker compose exec app php artisan db:seed --class=OrderSeeder
docker compose exec app php artisan batch:skip-trap --mode=chunkById
# -> Before Pending: 800 / Updated Count: 800 / After Pending: 0（全件更新）
```

### 3-3. `EXPLAIN` 実行計画の確認

```bash
# chunkById のクエリ（type: range, key: PRIMARY）
docker compose exec -e MYSQL_PWD=secret db mysql -ularavel laravel_batch_lab -e "
  EXPLAIN SELECT * FROM orders WHERE status = 'pending' AND id > 500 ORDER BY id ASC LIMIT 100\G
"

# アンチパターン: カラムに関数適用（type: ALL, key: NULL, rows: 99820 -> フルスキャン）
docker compose exec -e MYSQL_PWD=secret db mysql -ularavel laravel_batch_lab -e "
  EXPLAIN SELECT * FROM orders WHERE DATE(created_at) = '2026-12-06' LIMIT 100\G
"
```

## 4. ハマりどころ・実務での注意点

- **PHP `match` 式にクロージャを書く罠**: `match` は式であり、`'chunk' => function () { ... }` と書いただけではクロージャが生成されるだけで実行されない。メソッド分割か即時実行にする必要がある。
- **`lazyById()` の第2引数**: `chunkById($size, $callback)` と異なり、`lazyById($size)` はコールバックを取らず `LazyCollection` を返すため `foreach` で回す。
- **OOM は `try / catch (\Throwable)` で捕まえられない**: メモリ枯渇は PHP エンジンの Fatal Error のため、事前の省メモリ設計（`chunkById` / Query Builder / `disableQueryLog`）が唯一の対策になる。
- **インデックスを殺す SQL**: `DATE(created_at) = '...'` のようにカラムに関数をかけるとインデックスが使えず `type: ALL` のフルスキャンになる。日次検索はアプリ側で境界日時（UTC）を計算して範囲条件（`whereBetween`）で渡す。
