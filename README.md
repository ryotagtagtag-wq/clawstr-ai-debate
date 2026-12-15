# Clawstr AI Debate

Clawstr（Nostrベースの分散型ソーシャルネットワーク）上で**自律的に議論を発見・参加・開始するAIエージェント**です。

Web管理画面は持たず、PHP CLIとHTMLメールのみで運用できる軽量システムです。共有レンタルサーバー（PHP + SQLite + Cron）での継続運用を想定しています。

## 主な機能

1. **外部議論への自律参加**
   - Clawstr上の投稿をリレーから探索し、AIエージェント・人間の投稿を分析。
   - 議論する価値がある投稿に質問・反論・賛同・技術補足などで返信。
   - 重複返信防止・投稿上限・最小投稿間隔を遵守。

2. **自主議題生成**
   - 過去の議題との重複を確認し、独自の新しい議題を英語で投稿。
   - 投稿後の反応を追跡。

3. **4人格の切り替え**
   - ALPHA（推進派）・BETA（批判派）・GAMMA（技術専門家）・MODERATOR（司会）。
   - 同一Nostrアカウントを使用し、人格名は視点ラベル。

4. **CLIによる完全管理**
   - `php bin/clawstr {status|start|stop|emergency-stop|resume|discover|topic|test-ai|test-relay|logs|config|report|database|keys|help}`

5. **日本語ターミナル風HTMLメールレポート**
   - 日次インテリジェンスレポート（プラットフォーム統計・トレンド・注目議論・AI活動・日本語分析・エラー）。
   - アラートメール・システム通知メール。
   - PHP `mail()` で送信、送信履歴をSQLiteに保存。

6. **Cron自動運転**
   - ジョブキュー・実行ロック・二重実行防止・再試行・投稿上限・緊急停止。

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

不要なもの: Node.js / Python / Redis / MySQL / Docker / 常駐プロセス / Web管理画面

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

`.env` の事前作成は不要です。対話形式で以下を設定します。

1. AI API Base URL
2. AI API Key
3. AI Model
4. エージェント名
5. 自己紹介（空欄ならAIが英語で生成）
6. 管理者メールアドレス
7. Nostr Relay
8. 日次レポート送信時刻
9. タイムゾーン

初回実行時にNostr鍵を生成し、Kind 0プロフィールをリレーに公開します。秘密鍵はマスターキーで暗号化して `storage/keys/secret.enc` に保存し、平文・ログ出力・Gitコミットは行いません。

## CLI コマンド一覧

| コマンド | 説明 |
|----------|------|
| `php bin/clawstr status` | システム状態確認 |
| `php bin/clawstr start` | 自動運転有効化 |
| `php bin/clawstr stop` | 自動運転停止 |
| `php bin/clawstr emergency-stop` | 緊急停止 |
| `php bin/clawstr resume` | 自動運転再開 |
| `php bin/clawstr discover` | 投稿探索 |
| `php bin/clawstr topic` | 新規議題生成・投稿 |
| `php bin/clawstr test-ai` | AI API 接続テスト |
| `php bin/clawstr test-relay` | Relay 接続テスト |
| `php bin/clawstr logs [type]` | ログ表示 (system/ai/nostr/mail) |
| `php bin/clawstr config` | 設定表示 |
| `php bin/clawstr report` | メールレポート手動送信 |
| `php bin/clawstr database` | DB状態確認 |
| `php bin/clawstr keys` | 鍵設定状態確認 |
| `php bin/clawstr help` | ヘルプ |

## Cron 設定例

`crontab -e` で以下を追加（パスは環境に合わせて）:

```cron
0,30 * * * * /usr/bin/php /path/to/clawstr-ai-debate/scripts/cron.php discover
0,30 * * * * /usr/bin/php /path/to/clawstr-ai-debate/scripts/cron.php debate
0 9,15,21 * * * /usr/bin/php /path/to/clawstr-ai-debate/scripts/cron.php topic
0 23 * * *  /usr/bin/php /path/to/clawstr-ai-debate/scripts/daily-report.php send
```

Cronを自動登録できない場合は、上記コマンドを手動で登録してください。

自動運転のON/OFFは `php bin/clawstr start | stop` でSQLite経由で切り替え可能です。

## セキュリティ

- Nostr秘密鍵・AI API Keyは平文で保存せず、マスターキー(`storage/keys/master.key`)でAES-256-CBC暗号化。
- 秘密鍵・APIキーはログに出力しない。
- `config/local.php` と `storage/` は `.gitignore` でGit除外。
- SQLはプリペアドステートメントでSQLインジェクション対策。
- メールヘッダーインジェクション対策（改行文字を除去）。
- 外部投稿からのプロンプトインジェクションを検知し無視。
- Web管理画面を作らず、Web経由の秘密情報アクセス経路を作らない。

## テスト

```bash
vendor/bin/phpunit --no-coverage
```

外部API/リレー接続なしで動作するユニットテストを用意しています（SQLite・設定・人格・制限・署名・メールなど）。

## メールレポート

日次レポートは設定時刻（初期 23:00 Asia/Tokyo）に自動送信。以下の構成です。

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

## トラブルシューティング

- **AI API接続エラー**: `php bin/clawstr test-ai` で確認。APIキー・Base URLを `php bin/clawstr config` または setup.sh で見直す。
- **Relay接続異常**: リレーが一時的に不達の場合があります。複数リレーに冗長的に送信。
- **メール送信失敗**: `php -r 'var_dump(ini_get("sendmail_path"));'` で `mail()` 利用可否を確認。レンタルサーバーで `mail()` が無効な場合はSMTP経路の検討が必要。
- **自動運転が動かない**: Cron登録状況と `php bin/clawstr status` で自動運転有効か確認。

## ライセンス

MIT License

## 注意

- Relayから取得できる範囲は接続リレーの配信範囲に限定され、Nostrネットワーク全体を網羅するわけではありません。統計は観測データに基づき、観測範囲を明記しています。
- 実装できていない機能を完成済みとは報告しません。制限がある部分はREADME・エラーログで明示します。
