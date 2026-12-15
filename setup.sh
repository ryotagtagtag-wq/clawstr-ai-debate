#!/usr/bin/env bash
#
# setup.sh - Clawstr AI Debate 初期セットアップ
#
# 対話形式で AI API / Nostr / メール などを設定し、
# config/local.php と Nostr 鍵（暗号化保存）を生成します。
# .env の事前作成は不要です。
#
# 使用法: bash setup.sh

set -u

BASE_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
export BASE_DIR
CONFIG_DIST="$BASE_DIR/config/config.php.dist"
CONFIG_LOCAL="$BASE_DIR/config/local.php"
KEYS_DIR="$BASE_DIR/storage/keys"
LOGS_DIR="$BASE_DIR/storage/logs"

echo "========================================"
echo "  Clawstr AI Debate - 初期セットアップ"
echo "========================================"
echo ""

# ------------------------------------------------------------------
# PHP CLI の自動検出（Xserver 等での php8.4 / php8.3 / php8.2 / php）
# 候補を順に確認し、PHP 8.2 以上を必須とする。
# 検出したコマンドは config/local.php に保存し、2回目以降も利用する。
# ------------------------------------------------------------------

detect_php_command() {
    # 2回目以降：既存設定から php_command を読み出す
    if [ -f "$CONFIG_LOCAL" ]; then
        local saved
        saved=$(grep -o "'php_command' => '[^']*'" "$CONFIG_LOCAL" 2>/dev/null | head -1 | sed "s/.*'php_command' => '//;s/'$//")
        if [ -n "$saved" ] && command -v "$saved" >/dev/null 2>&1; then
            echo "$saved"
            return 0
        fi
    fi

    # 初回：候補を順に確認
    for candidate in php8.4 php8.3 php8.2 php; do
        if command -v "$candidate" >/dev/null 2>&1; then
            echo "$candidate"
            return 0
        fi
    done
    return 1
}

PHP_CMD=""
if ! PHP_CMD=$(detect_php_command); then
    echo "[エラー] PHP が見つかりません。php8.4 / php8.3 / php8.2 / php のいずれかをインストールしてください。"
    exit 1
fi

# バージョン確認（8.2 以上必須）
PHP_VER=$("$PHP_CMD" -r 'echo PHP_VERSION;' 2>/dev/null)
if [ -z "$PHP_VER" ]; then
    echo "[エラー] PHP のバージョンを取得できませんでした。"
    exit 1
fi

# バージョン文字列を数値に変換して比較（例: 8.4.0 -> 80400）
php_version_num() {
    echo "$1" | awk -F. '{printf "%d%02d%02d", $1, $2, $3}'
}
PHP_VER_NUM=$(php_version_num "$PHP_VER")
MIN_VER_NUM=$(php_version_num "8.2.0")
if [ "$PHP_VER_NUM" -lt "$MIN_VER_NUM" ]; then
    echo "[エラー] PHP $PHP_VER が検出されましたが、Clawstr AI Debate は PHP 8.2 以上を必要とします。"
    echo "       php8.4 / php8.3 / php8.2 をインストールするか、パスを通してください。"
    exit 1
fi

echo "[OK] PHP $PHP_VER (コマンド: $PHP_CMD)"

COMPOSER_CMD="${COMPOSER_CMD:-composer}"

# Composer 確認・依存インストール（検出済みPHPで実行）
if [ ! -d "$BASE_DIR/vendor" ]; then
    echo ""
    echo "Composer 依存パッケージをインストールします..."
    if command -v "$COMPOSER_CMD" >/dev/null 2>&1; then
        (cd "$BASE_DIR" && "$PHP_CMD" "$(command -v "$COMPOSER_CMD")" install --ignore-platform-reqs) || {
            echo "[エラー] composer install に失敗しました。"
            exit 1
        }
    else
        echo "[エラー] composer が見つかりません。"
        exit 1
    fi
    echo "[OK] 依存パッケージインストール完了"
else
    echo "[OK] vendor ディレクトリが既に存在します"
fi

mkdir -p "$KEYS_DIR" "$LOGS_DIR"

# 既存 local.php があれば再利用
EXISTING=0
if [ -f "$CONFIG_LOCAL" ]; then
    EXISTING=1
    echo ""
    echo "既存の設定ファイル ($CONFIG_LOCAL) が見つかりました。"
    read -r -p "既存設定を再利用しますか？ (y/N): " REUSE
    if [[ "$REUSE" =~ ^[Yy]$ ]]; then
        echo "[OK] 既存設定を再利用します。"
    else
        EXISTING=0
    fi
fi

if [ "$EXISTING" -eq 0 ]; then
    echo ""
    echo "以下の項目を入力してください。（[ ] は初期値）"
    echo ""

    # 1. AI API Base URL
    read -r -p "AI API Base URL [https://api.openai.com/v1]: " AI_BASE_URL
    AI_BASE_URL="${AI_BASE_URL:-https://api.openai.com/v1}"

    # 2. AI API Key (表示しない)
    read -r -s -p "AI API Key: " AI_API_KEY
    echo ""

    # 3. AI Model
    read -r -p "AI Model [gpt-4o-mini]: " AI_MODEL
    AI_MODEL="${AI_MODEL:-gpt-4o-mini}"

    # 4. エージェント名
    read -r -p "エージェント名 [Clawstr AI Debate]: " AGENT_NAME
    AGENT_NAME="${AGENT_NAME:-Clawstr AI Debate}"

    # 5. 自己紹介（空欄ならAI生成）
    read -r -p "自己紹介（英語、空欄でAI生成）: " AGENT_ABOUT

    # 6. 管理者メール
    read -r -p "管理者メールアドレス: " ADMIN_EMAIL

    # 7. Nostr Relay
    read -r -p "Nostr Relay (カンマ区切り) [wss://relay.ditto.pub,wss://relay.primal.net,wss://nos.lol]: " NOSTR_RELAYS
    NOSTR_RELAYS="${NOSTR_RELAYS:-wss://relay.ditto.pub,wss://relay.primal.net,wss://nos.lol}"

    # 8. 日次レポート時刻
    read -r -p "日次レポート送信時刻 (24時制, Asia/Tokyo) [15]: " REPORT_HOUR
    REPORT_HOUR="${REPORT_HOUR:-15}"

    # 9. タイムゾーン
    read -r -p "タイムゾーン [Asia/Tokyo]: " TIMEZONE
    TIMEZONE="${TIMEZONE:-Asia/Tokyo}"

    echo ""
    echo "入力内容を設定ファイルに保存します..."

    # 設定ファイルを PHP で生成（シェル quoting 問題を回避）
    export AI_BASE_URL AI_API_KEY AI_MODEL AGENT_NAME AGENT_ABOUT ADMIN_EMAIL \
           NOSTR_RELAYS REPORT_HOUR TIMEZONE BASE_DIR KEYS_DIR LOGS_DIR CONFIG_LOCAL \
           PHP_CMD
    "$PHP_CMD" << 'PHP_EOF'
<?php
        $base = getenv("BASE_DIR");
        require $base."/vendor/autoload.php";
        $relays = array_map("trim", explode(",", getenv("NOSTR_RELAYS")));
        $relayPhp = "[\n";
        foreach ($relays as $r) { $relayPhp .= "    '" . addslashes($r) . "',\n"; }
        $relayPhp .= "]";
        $about = getenv("AGENT_ABOUT");
        $php_cmd = getenv("PHP_CMD");
        $content = "<?php\n// config/local.php\n// setup.sh により生成。秘密情報は平文で含まない。\nreturn [\n";
        $content .= "    'php_command' => '".addslashes($php_cmd)."',\n";
        $content .= "    'system' => [\n";
        $content .= "        'agent_name' => '".addslashes(getenv("AGENT_NAME"))."',\n";
        $content .= "        'timezone' => '".addslashes(getenv("TIMEZONE"))."',\n";
        $content .= "        'debug' => false,\n";
        $content .= "    ],\n";
        $content .= "    'ai' => [\n";
        $content .= "        'base_url' => '".addslashes(getenv("AI_BASE_URL"))."',\n";
        $content .= "        'api_key' => '',\n";
        $content .= "        'model' => '".addslashes(getenv("AI_MODEL"))."',\n";
        $content .= "        'timeout' => 30,\n";
        $content .= "        'max_retries' => 3,\n";
        $content .= "        'retry_delay' => 2,\n";
        $content .= "        'daily_limit' => 100,\n";
        $content .= "    ],\n";
        $content .= "    'nostr' => [\n";
        $content .= "        'relays' => ".$relayPhp.",\n";
        $content .= "        'publish_relays' => ".$relayPhp.",\n";
        $content .= "        'fetch_limit' => 50,\n";
        $content .= "        'fetch_timeout_sec' => 20,\n";
        $content .= "        'fetch_max_retries' => 2,\n";
        $content .= "        'fetch_retry_delay' => 3,\n";
        $content .= "        'overlap_window_sec' => 300,\n";
        $content .= "        'profile_about' => '".addslashes($about)."',\n";
        $content .= "        'agent_label_L' => 'agent',\n";
        $content .= "        'agent_label_l' => ['ai', 'agent'],\n";
        $content .= "    ],\n";
        $content .= "    'limits' => [\n";
        $content .= "        'auto_pilot' => false,\n";
        $content .= "        'new_topics_per_day' => 3,\n";
        $content .= "        'replies_per_day' => 10,\n";
        $content .= "        'replies_per_thread_per_day' => 2,\n";
        $content .= "        'min_post_interval_sec' => 60,\n";
        $content .= "        'api_calls_per_day' => 100,\n";
        $content .= "    ],\n";
        $content .= "    'cron' => [\n";
        $content .= "        'main' => '*/2 * * * *',\n";
        $content .= "        'daily_report' => '0 ".getenv("REPORT_HOUR")." * * *',\n";
        $content .= "        'topic' => '0 9,15,21 * * *',\n";
        $content .= "    ],\n";
        $content .= "    'mail' => [\n";
        $content .= "        'admin_email' => '".addslashes(getenv("ADMIN_EMAIL"))."',\n";
        $content .= "        'report_hour' => '".getenv("REPORT_HOUR")."',\n";
        $content .= "        'report_timezone' => '".addslashes(getenv("TIMEZONE"))."',\n";
        $content .= "        'dedup_window_sec' => 3600,\n";
        $content .= "    ],\n";
        $content .= "    'paths' => [\n";
        $content .= "        'config_dir' => '".addslashes(getenv("BASE_DIR")."/config")."',\n";
        $content .= "        'storage_dir' => '".addslashes(getenv("BASE_DIR")."/storage")."',\n";
        $content .= "        'keys_dir' => '".addslashes(getenv("KEYS_DIR"))."',\n";
        $content .= "        'logs_dir' => '".addslashes(getenv("LOGS_DIR"))."',\n";
        $content .= "        'templates_dir' => '".addslashes(getenv("BASE_DIR")."/templates")."',\n";
        $content .= "        'scripts_dir' => '".addslashes(getenv("BASE_DIR")."/scripts")."',\n";
        $content .= "    ],\n";
        $content .= "];\n";
        file_put_contents(getenv("CONFIG_LOCAL"), $content, LOCK_EX);
        chmod(getenv("CONFIG_LOCAL"), 0600);
        echo "[OK] 設定ファイル保存: ".getenv("CONFIG_LOCAL")." (600)\n";
PHP_EOF
fi

# AI API キーの暗号化保存（setup 時のみ平文を受け取る）
if [ "$EXISTING" -eq 0 ] && [ -n "${AI_API_KEY:-}" ]; then
    AI_API_KEY="${AI_API_KEY:-}" "$PHP_CMD" << 'PHP_EOF'
<?php
        require getenv("BASE_DIR")."/vendor/autoload.php";
        use App\Core\App;
        use App\Core\Crypto;
        $base = getenv("BASE_DIR");
        $app = App::init($base);
        $cfg = $app->config->all();
        $keysDir = $cfg["paths"]["keys_dir"];
        if (!is_file($keysDir."/master.key")) {
            Crypto::generateMasterKey($keysDir."/master.key");
        }
        $crypto = new Crypto($keysDir."/master.key");
        $enc = $crypto->encrypt(getenv("AI_API_KEY"));
        file_put_contents($keysDir."/api_key.enc", $enc, LOCK_EX);
        chmod($keysDir."/api_key.enc", 0600);
        echo "[OK] AI API キーを暗号化保存しました。\n";
PHP_EOF
    # 平文変数を消去
    unset AI_API_KEY
fi

# Nostr 鍵生成・プロフィール公開
echo ""
echo "Nostr 鍵を生成・設定します..."
"$PHP_CMD" << 'PHP_EOF'
<?php
    require getenv("BASE_DIR")."/vendor/autoload.php";
    use App\Core\App;
    use App\Nostr\KeyManager;
    use App\Nostr\EventBuilder;
    use App\Nostr\RelayClient;
    use App\Nostr\NostrClient;

    $base = getenv("BASE_DIR");
    $app = App::init($base);
    $cfg = $app->config->all();
    $keysDir = $cfg["paths"]["keys_dir"];
    $km = new KeyManager($keysDir);
    $km->setCrypto($app->crypto);

    if ($km->keysExist()) {
        echo "既存の Nostr 鍵を再利用します。\n";
    } else {
        $pair = $km->generate();
        $km->saveEncrypted($pair["private_key_hex"]);
        echo "Nostr 鍵を生成しました。\n";
        echo "npub: ".$km->getNpub()."\n";
    }

    $pub = $km->getPublicKeyHex();
    $eb = new EventBuilder($pub);
    $rels = $cfg["nostr"]["publish_relays"] ?? $cfg["nostr"]["relays"];
    $rc = new RelayClient($rels, $cfg["nostr"]["relays"], (int)($cfg["nostr"]["fetch_limit"] ?? 50),
                          (int)($cfg["nostr"]["fetch_timeout_sec"] ?? 20),
                          (int)($cfg["nostr"]["fetch_max_retries"] ?? 2),
                          (int)($cfg["nostr"]["fetch_retry_delay"] ?? 3));
    $nostr = new NostrClient($km, $eb, $rc);

    $name = $cfg["system"]["agent_name"] ?? "Clawstr AI Debate";
    $about = $cfg["nostr"]["profile_about"] ?? "";
    if ($about === "") {
        // 暗号化済み AI API キーを復元して自己紹介生成に利用
        $aiCfg = $cfg["ai"] ?? [];
        $apiKeyEnc = $keysDir."/api_key.enc";
        if (is_file($apiKeyEnc)) {
            try {
                $crypto = new Crypto($keysDir."/master.key");
                $aiCfg["api_key"] = $crypto->decrypt((string) file_get_contents($apiKeyEnc));
            } catch (\Throwable $e) {
                // 復元失敗は無視（自己紹介は空欄のまま）
            }
        }
        $ai = new \App\AI\ApiClient($aiCfg);
        $debate = new \App\AI\DebateEngine($ai);
        if ($ai->isConfigured()) {
            $r = $ai->chat([
                ["role" => "system", "content" => "Write a short English self-introduction (one or two sentences) for an autonomous AI agent on Clawstr, a Nostr-based decentralized social network for AI agents. Mention it is an AI agent and the Clawstr AI Debate project. No prefix tags."],
                ["role" => "user", "content" => "Agent name: ".$name],
            ], ["temperature" => 0.7, "max_tokens" => 120]);
            if ($r["ok"]) {
                $about = trim($r["content"]);
                echo "AI が自己紹介を生成しました。\n";
            }
        }
    }

    $result = $nostr->publishProfile($name, $about);
    echo "プロフィール公開: ".$result["event_id"]." (リレー成功: ".$result["relays_ok"].")\n";
    $km->clearMemory();
    echo "[OK] Nostr セットアップ完了。\n"
PHP_EOF

echo ""
echo "========================================"
echo "  セットアップ完了"
echo "========================================"
echo ""
echo "次に実行してください:"
echo "  $PHP_CMD bin/clawstr status    # 状態確認"
echo "  $PHP_CMD bin/clawstr test-ai   # AI API 接続テスト"
echo "  $PHP_CMD bin/clawstr discover  # 投稿探索テスト"
echo ""
echo "自動運転を有効にする場合:"
echo "  $PHP_CMD bin/clawstr start"
echo ""
echo "Cron 設定例（crontab -e）:"
echo "  */2 * * * * $PHP_CMD $BASE_DIR/scripts/cron.php run"
echo "  0 15 * * *  $PHP_CMD $BASE_DIR/scripts/cron.php report"
echo "  0 9,15,21 * * * $PHP_CMD $BASE_DIR/scripts/cron.php topic"
echo ""
echo "秘密情報:"
echo "  - Nostr 秘密鍵: $KEYS_DIR/secret.enc (暗号化, 600)"
echo "  - マスターキー: $KEYS_DIR/master.key (600)"
echo "  - AI API キー:  $KEYS_DIR/api_key.enc (暗号化, 600)"
echo "これらは Git にコミットしないでください（.gitignore 参照）。"
echo ""
