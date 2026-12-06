# Chapter 1: 最小環境の構築と Artisan コマンド基礎

- **学習日**: 2026-11-27 〜 2026-12-06
- **ブランチ**: `feat/chapter-01-setup`, `feat/chapter-01-artisan-command`

## 1. この章の目的・背景

- 最小構成の Docker 環境（PHP 8.4 CLI + MySQL 8.0 + Redis）で Laravel バッチ検証基盤を立ち上げる。
- Web（PHP-FPM）とは異なる CLI 常駐・長時間実行モデルの前提を押さえ、Artisan コマンドのシグネチャ設計、バリデーション、終了コード、構造化ログの基礎を固める。

## 2. 学んだ要点・仕組み

- **最小 Docker 構成（PHP CLI + 必須拡張）**:
  - `php:8.4-cli-alpine` に `pdo_mysql`, `pcntl`, `redis` のみを導入し、Nginx や Node.js 等の不要コンテナを排除。
  - `pcntl` はタイムアウト監視（`SIGALRM`）やグレースフルシャットダウン（`SIGTERM`）に必須。
  - Docker Compose ネットワーク内では `127.0.0.1` ではなくサービス名（`db`, `redis`）を指定する。
- **Artisan コマンド設計（Laravel 13 形式）**:
  - `#[Signature('...')]` / `#[Description('...')]` 属性でコマンド名・引数・オプションを定義する。
  - 値付きオプションはデフォルト値を含め文字列で受け取るため、`Validator::make()` で検証した上で `(int)` 等にキャストする。
  - 入力エラー時は例外を投げず `$validator->fails()` でハンドリングし、`self::INVALID`（終了コード `2`）を返す。
  - 実行中例外は `try / catch (\Throwable $e)` で捕捉し、コンソール出力と構造化エラーログを残した上で `self::FAILURE`（終了コード `1`）を返す。
- **可観測性（構造化ログと CLI 出力）**:
  - `config/logging.php` にバッチ専用 `batch` チャンネル（`daily`、`max_files` 指定）を分離。
  - `Str::uuid()` で `run_id` を発番し、開始・完了・失敗ログを同じ `run_id` で紐付けられるようにした。
  - メッセージは固定文言にし、可変値（`run_id`, `processed_count`, `duration_ms` など）はコンテキスト配列に入れる。

## 3. 検証結果・コマンド例

実装対象: `app/Console/Commands/SampleReportCommand.php`, `config/logging.php`

```bash
# ヘルプ確認
docker compose exec app php artisan batch:sample-report --help

# 正常系（--dry-run あり / なし）と終了コード確認
docker compose exec app php artisan batch:sample-report --count=15 --dry-run
echo "exit_code=$?"  # -> 0 (Command::SUCCESS)

docker compose exec app php artisan batch:sample-report --count=5
echo "exit_code=$?"  # -> 0 (Command::SUCCESS)

# 異常系（バリデーションエラー）と終了コード確認
docker compose exec app php artisan batch:sample-report --date=2026/99/99 --count=999
echo "exit_code=$?"  # -> 2 (Command::INVALID)

# バッチ専用ログの確認
tail -n 20 storage/logs/batch-*.log
```

- 実測結果メモ:
  - `--count=15 --dry-run`: 完了（`Duration (ms): 529.8`, `exit_code=0`）
  - `--count=5`: 完了（`Duration (ms): 197.8`, `exit_code=0`）
  - `--date=2026/99/99 --count=999`: `The date field must match the format Y-m-d.` / `The count field must not be greater than 100.` が出力され、`exit_code=2` を返却。
  - `storage/logs/batch-*.log` に同一 `run_id` で `Batch started` と `Batch completed` が JSON コンテキスト付きで記録されることを確認。

## 4. ハマりどころ・実務での注意点

- **Laravel スケルトン初期化時の上書き**: 既存ディレクトリへ `composer create-project` の結果を展開する際、スケルトン同梱の `AGENTS.md` 等で既存ファイルが上書きされないよう注意が必要。
- **`.env.example` の環境変数重複**: 同じキー（`QUEUE_CONNECTION` 等）が複数行あると後勝ちになり設定ミスを招くため、重複定義を残さない。
- **`Validator::make()` の罠**:
  - `$this->options()` を丸ごと渡すと標準オプションも混ざり、またデフォルト値フォールバック後の変数（`$targetDate`）が検証されない。検証対象のみを明示的な連想配列で渡す。
  - ルール側のキーに変数（`$targetDate`）ではなく項目名（`'date'`）を指定する。
- **`--dry-run` の設計方針**: ループ自体をスキップするのではなく、読み込み・バリデーション・計算は本番と同じパスを通し、DB 更新や外部通知などの**副作用直前**で分岐させる。
- **CLI 表示の工夫**: `$this->newLine(2)` は `withProgressBar()` の外側に出す。`$this->table()` では `bool` をそのまま渡すと `false` が空文字表示になるため `'true' : 'false'` に変換する。
