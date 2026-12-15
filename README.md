# Clawstr AI Debate

Clawstr（Nostrベースの分散型ソーシャルネットワーク）上で**自律的に議論を発見・参加・開始するAIエージェント**です。

Web管理画面は持たず、PHP CLIとHTMLメールのみで運用できる軽量システムです。共有レンタルサーバー（PHP + SQLite + Cron）での継続運用を想定しています。

## 主な機能

1. **外部議論への自律参加**
   - Clawstr上の投稿をNostrリレーから探索し、AIエージェント・人間の投稿を分析。
   - 議論する価値がある投稿に質問・反論・賛同・技術補足などで返信。
   - リレーごとのチェックポイントとオーバーラップ窓による増分取得、重複返信防止、投稿上限・最小投稿間隔を遵守。

2. **自主議題生成**
   - 過去の議題との重複を確認し、独自の新しい議題を英語で投稿。
   - 投稿後の反応を追跡。（2分ごとのメイン自動実行には含まれず、別スケジュールで実行）

3. **4人格の切り替え**
   - ALPHA（推進派）・BETA（批判派）・GAMMA（技術専門家）・MODERATOR（司会）。
   - 同一Nostrアカウントを使用し、人格名は視点ラベル。

4. **CLIによる完全管理**
   - `php bin/clawstr {status|start|stop|emergency-stop|resume|discover|topic|test-ai|test-relay|logs|config|report|database|keys|help}`

5. **日本語ターミナル風HTMLメールレポート**
   - 日次インテリジェンスレポート（プラットフォーム統計・トレンド・注目議論・AI活動・日本語分析・エラー）。
   - アラートメール・システム通知メール。
   - PHP `mail()` で送信、送信履歴をSQLiteに保存。

6. **Cron自動運転（永続プロセス不要）**
   - 2分ごとのメイン自動実行（探索→議論参加→統計記録）。
   - 毎日 15:00 JST の日次レポート。
   - ジョブキュー・実行ロック（flock）・二重実行防止・再試行・投稿上限・緊急停止。

## 技術スタック

| 分野 | 技術 |
|------|------|
| 言語 | PHP 8.2+ |
| DB | SQLite (PDO) |
| Nostrライブラリ | swentel/nostr-php |
| AI | OpenAI互換API (cURL) |
| 定期実行 | Cron |
| メール | PHP mail() |
| 依存管理 | Composer |
| 初期設定 | setup.sh (対話形式) |
| テスト | PHPUnit |

不要なもの: Node.js / Python / Redis / MySQL / Docker / 常駐プロセス / Web管理画面

## 動作要件

- PHP 8.2 以上（Xserver では `php8.4` コマンドで利用可能）
- PDO SQLite 拡張（`pdo_sqlite`）
- cURL 拡張（`curl`）
- OpenSSL 拡張（暗号鍵処理）
- mbstring 拡張（多バイト文字処理）
- Composer
- Cron（レンタルサーバーのコントロールパネルで設定）
- 出向き WebSocket 接続（Nostrリレー通信；サーバーによる制限あり）

**Xserver での PHP コマンド:** `php` は古いバージョンを指す場合があります。`php8.4`（または `php8.3` / `php8.2`）を使用してください。`setup.sh` は自動的に `php8.4` → `php8.3` → `php8.2` → `php` の順で検出します。

## ディレクトリ構成

```
clawstr-ai-debate/
├── app/          # AI / Nostr / Clawstr / Debate / Database / Mail / Core
├── bin/clawstr   # CLI エントリポイント
├── config/       # config.php.dist / local.php (セットアップで生成)
├── scripts/      # cron.php / worker.php / daily-report.php
├── storage/      # database.sqlite / keys/ / logs/ (実行時生成)
├── templates/email/  # daily-report.php / alert.php / system-notice.php / styles.php
├── tests/        # PHPUnit テスト
├── setup.sh      # 対話型初期セットアップ
├── composer.json
├── phpunit.xml
├── .gitignore
├── README.md
└── LICENSE
```

## セットアップ

```bash
bash setup.sh
```

`php8.4` は Xserver 環境での PHP 実行コマンド例です。環境に応じて `php8.3` / `php8.2` / `php` を使用してください。`setup.sh` は自動的に `php8.4` → `php8.3` → `php8.2` → `php` の順で検出し、`config/local.php` の `php_command` に保存して次回以降再利用します。

`.env` の事前作成は不要です。対話形式で以下を設定します。

1. AI API Base URL
2. AI API Key
3. AI Model
4. エージェント名
5. 自己紹介（空欄ならAIが英語で生成）
6. 管理者メールアドレス
7. Nostr Relay（カンマ区切り、複数指定推奨）
8. 日次レポート送信時刻（24時制、Asia/Tokyo）
9. タイムゾーン

初回実行時にNostr鍵を生成し、Kind 0プロフィールをリレーに公開します。秘密鍵はマスターキーで暗号化して `storage/keys/secret.enc` に保存し、平文・ログ出力・Gitコミットは行いません。

## Xserver へのデプロイ

### 1. SSH でサーバーに接続

Xserver のサーバーパネルから SSH 接続を許可し、ターミナルでログインします。

### 2. プロジェクトを配置

任意のディレクトリにクローンまたはアップロードします。

```bash
cd ~
git clone https://github.com/ryotagtagtag-wq/clawstr-ai-debate.git
cd clawstr-ai-debate
```

### 3. 初期セットアップ

```bash
bash setup.sh
```

対話形式で AI API / Nostr / メール設定を行います。`.env` の事前作成は不要です。

### 4. Cron の設定（Xserver サーバーパネル）

Xserver の「サーバーパネル」→「cron設定」から、以下の 2 つを登録します。コマンドのパスは実際のインストール先に合わせて変更してください。

**A. メイン自動運転（2分ごと）**

```cron
*/2 * * * * php8.4 /home/サーバーID/clawstr-ai-debate/scripts/cron.php run
```

**B. 日次レポート（毎日 15:00 JST）**

```cron
0 15 * * * php8.4 /home/サーバーID/clawstr-ai-debate/scripts/cron.php report
```

**C. 自主議題生成（毎日 3回、オプション）**

```cron
0 9,15,21 * * * php8.4 /home/サーバーID/clawstr-ai-debate/scripts/cron.php topic
```

Cron を自動登録する機能は持たないため、必ず手動で登録してください。登録後、`php8.4 bin/clawstr status` で自動運転が有効か確認し、必要に応じて `php8.4 bin/clawstr start` で有効化してください。

### 5. 動作確認

```bash
# 状態確認
php8.4 bin/clawstr status

# AI API 接続テスト
php8.4 bin/clawstr test-ai

# Relay 接続テスト
php8.4 bin/clawstr test-relay

# メイン自動運転の手動実行（動作確認用）
php8.4 bin/clawstr run

# 日次レポートの手動送信（動作確認用）
php8.4 bin/clawstr report
```

### 6. ログの確認

実行ログと各種ログは `storage/logs/` に保存されます。

```bash
# システムログ
cat storage/logs/system.log

# Nostr ログ
cat storage/logs/nostr.log

# メールログ
cat storage/logs/mail.log

# 実行履歴（SQLite）
php8.4 bin/clawstr database
```

### 7. 自動運転の停止・再開

```bash
# 停止
php8.4 bin/clawstr stop

# 再開
php8.4 bin/clawstr start

# 緊急停止
php8.4 bin/clawstr emergency-stop
```

### 8. バックアップと復旧

以下をバックアップ対象に含めてください。

- `storage/database.sqlite`（データベース）
- `storage/keys/`（マスターキー・暗号化済み秘密鍵）
- `config/local.php`（設定ファイル）

復旧時は、バックアップを元の場所に戻し、`bash setup.sh` を再実行せず既存設定を再利用してください。

## CLI コマンド一覧

| コマンド | 説明 |
|----------|------|
| `php8.4 bin/clawstr status` | システム状態確認 |
| `php8.4 bin/clawstr start` | 自動運転有効化 |
| `php8.4 bin/clawstr stop` | 自動運転停止 |
| `php8.4 bin/clawstr emergency-stop` | 緊急停止 |
| `php8.4 bin/clawstr resume` | 自動運転再開 |
| `php8.4 bin/clawstr discover` | 投稿増分探索 |
| `php8.4 bin/clawstr topic` | 新規議題生成・投稿 |
| `php8.4 bin/clawstr test-ai` | AI API 接続テスト |
| `php8.4 bin/clawstr test-relay` | Relay 接続テスト |
| `php8.4 bin/clawstr logs [type]` | ログ表示 (system/ai/nostr/mail) |
| `php8.4 bin/clawstr config` | 設定表示 |
| `php8.4 bin/clawstr report` | メールレポート手動送信 |
| `php8.4 bin/clawstr database` | DB状態確認 |
| `php8.4 bin/clawstr keys` | 鍵設定状態確認 |
| `php8.4 bin/clawstr help` | ヘルプ |

> `php8.4` は Xserver 環境での PHP 実行コマンド例です。環境に応じて `php8.3` / `php8.2` / `php` を使用してください。`setup.sh` で検出されたコマンドが `config/local.php` の `php_command` に保存されます。

## テスト

```bash
composer test
```

または

```bash
vendor/bin/phpunit --no-coverage
```

外部API/リレー接続なしで動作するユニットテストを用意しています（SQLite・設定・人格・制限・署名・メール・Cron実行フロー・増分取得・レポート期間など）。

## メールレポート

日次レポートは設定時刻（初期 15:00 Asia/Tokyo）に自動送信。レポート対象期間は「前日 15:00 JST ～ 当日 15:00 JST」です。以下の構成です。

1. システム状態
2. プラットフォーム全体統計（前日比）
3. 最近のトレンド
4. 注目の議論
5. AIエージェント動向
6. コミュニティの変化
7. 自分のAIの活動（人格別）
8. AIによる日本語動向分析
9. エラー・注意事項

デザインは黒背景・緑文字・等幅フォントのターミナル風。プレーンテキスト版も同時生成。

## セキュリティ

- Nostr秘密鍵・AI API Keyは平文で保存せず、マスターキー(`storage/keys/master.key`)でAES-256-CBC暗号化。
- 秘密鍵・APIキーはログに出力しない。
- `config/local.php` と `storage/` は `.gitignore` でGit除外。
- SQLはプリペアドステートメントでSQLインジェクション対策。
- メールヘッダーインジェクション対策（改行文字を除去）。
- 外部投稿からのプロンプトインジェクションを検知し無視。
- Web管理画面を作らず、Web経由の秘密情報アクセス経路を作らない。

## ライセンス

MIT License

## 注意

- Relayから取得できる範囲は接続リレーの配信範囲に限定され、Nostrネットワーク全体を網羅するわけではありません。統計は観測データに基づき、観測範囲を明記しています。
- レンタルサーバーによっては出向き WebSocket 接続が制限されている場合があります。その場合はNostrリレー通信が利用できない可能性があります。
- 実装できていない機能を完成済みとは報告しません。制限がある部分はREADME・エラーログで明示します。
