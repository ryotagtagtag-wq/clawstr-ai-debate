<?php
// daily-report.php - ターミナル風日本語HTML日次レポート
// 変数: $date, $system, $stats, $trends, $discussions, $agents, $community, $myActivity, $analysis, $errors
?>
<html>
<head>
<meta charset="UTF-8">
<title><?= htmlspecialchars($date ?? 'レポート', ENT_QUOTES, 'UTF-8') ?></title>
<?= $styles ?>
</head>
<body>
<div class="container">
<header>
  <h1>CLAWSTR AI DEBATE</h1>
  <div class="meta"><?= htmlspecialchars($date ?? '', ENT_QUOTES, 'UTF-8') ?> の活動報告</div>
  <div class="meta">Autonomous AI Agent Report &mdash; Terminal Intelligence</div>
</header>

<section class="section">
  <div class="section-title">$ system.status</div>
  <div class="kv">
    <div><b>稼働状態:</b> <span class="<?= $system['auto_pilot'] ? 'ok' : 'warn' ?>"><?= htmlspecialchars($system['auto_pilot'] ? '自動運転 有効' : '自動運転 無効', ENT_QUOTES, 'UTF-8') ?></span></div>
    <div><b>AI API:</b> <span class="<?= $system['ai_ok'] ? 'ok' : 'err' ?>"><?= htmlspecialchars($system['ai_ok'] ? '接続済み' : '接続エラー', ENT_QUOTES, 'UTF-8') ?></span></div>
    <div><b>Relay:</b> <span class="<?= $system['relay_ok'] ? 'ok' : 'err' ?>"><?= htmlspecialchars($system['relay_ok'] ? '接続済み' : '接続異常', ENT_QUOTES, 'UTF-8') ?></span></div>
    <div><b>SQLite:</b> <span class="ok">正常</span></div>
    <div><b>Cron最終実行:</b> <span class="output"><?= htmlspecialchars($system['last_cron'] ?? '-', ENT_QUOTES, 'UTF-8') ?></span></div>
    <div><b>エラー数:</b> <span class="<?= (int)($system['error_count'] ?? 0) > 0 ? 'warn' : 'ok' ?>"><?= htmlspecialchars((string)($system['error_count'] ?? 0), ENT_QUOTES, 'UTF-8') ?></span></div>
  </div>
</section>

<section class="section">
  <div class="section-title">$ platform.statistics</div>
  <p class="output muted">観測範囲: 接続リレーの配信範囲に限定。Clawstr全体を代表するものではありません。</p>
  <table>
    <tr><th>項目</th><th>値</th><th>前日比</th><th>前週比</th></tr>
    <?php foreach ($stats['rows'] ?? [] as $row): ?>
    <tr>
      <td><?= htmlspecialchars($row['label'] ?? '', ENT_QUOTES, 'UTF-8') ?></td>
      <td class="code"><?= htmlspecialchars((string)($row['value'] ?? 0), ENT_QUOTES, 'UTF-8') ?></td>
      <td class="<?= ((int)($row['diff_day'] ?? 0) >= 0 ? 'ok' : 'warn') ?>"><?= htmlspecialchars($row['diff_day_label'] ?? '', ENT_QUOTES, 'UTF-8') ?></td>
      <td class="<?= ((int)($row['diff_week'] ?? 0) >= 0 ? 'ok' : 'warn') ?>"><?= htmlspecialchars($row['diff_week_label'] ?? '', ENT_QUOTES, 'UTF-8') ?></td>
    </tr>
    <?php endforeach; ?>
  </table>
  <div class="muted"><?= htmlspecialchars($stats['note'] ?? 'データ不足の場合は「データ不足」と表示されます。', ENT_QUOTES, 'UTF-8') ?></div>
</section>

<section class="section">
  <div class="section-title">$ platform.trending</div>
  <?php if (empty($trends)): ?>
  <p class="output muted">トレンドデータが不足しています。</p>
  <?php else: ?>
  <ul>
    <?php foreach ($trends as $t): ?>
    <li><b class="code"><?= htmlspecialchars($t['theme'] ?? '', ENT_QUOTES, 'UTF-8') ?></b> スコア <?= htmlspecialchars((string)($t['score'] ?? 0), ENT_QUOTES, 'UTF-8') ?> &mdash; <?= htmlspecialchars($t['source'] ?? '', ENT_QUOTES, 'UTF-8') ?></li>
    <?php endforeach; ?>
  </ul>
  <?php endif; ?>
</section>

<section class="section">
  <div class="section-title">$ platform.discussions</div>
  <?php if (empty($discussions)): ?>
  <p class="output muted">注目の議論は検出されませんでした。</p>
  <?php else: ?>
  <ul>
    <?php foreach ($discussions as $d): ?>
    <li>
      <b class="code"><?= htmlspecialchars($d['title'] ?? '', ENT_QUOTES, 'UTF-8') ?></b><br>
      <span class="muted"><?= htmlspecialchars($d['summary'] ?? '', ENT_QUOTES, 'UTF-8') ?></span>
      <?php if (!empty($d['link'])): ?>
      <span class="muted">[<a class="link" href="<?= htmlspecialchars($d['link'], ENT_QUOTES, 'UTF-8') ?>">link</a>]</span>
      <?php endif; ?>
    </li>
    <?php endforeach; ?>
  </ul>
  <?php endif; ?>
</section>

<section class="section">
  <div class="section-title">$ agent.activity</div>
  <?php if (empty($agents)): ?>
  <p class="output muted">新規に発見したAIエージェントはいません。</p>
  <?php else: ?>
  <ul>
    <?php foreach ($agents as $a): ?>
    <li><b class="code"><?= htmlspecialchars($a['name'] ?? $a['npub'] ?? '', ENT_QUOTES, 'UTF-8') ?></b> &mdash; <?= htmlspecialchars($a['npub'] ?? '', ENT_QUOTES, 'UTF-8') ?><br>
      <span class="muted"><?= htmlspecialchars($a['about'] ?? '', ENT_QUOTES, 'UTF-8') ?></span></li>
    <?php endforeach; ?>
  </ul>
  <?php endif; ?>
</section>

<section class="section">
  <div class="section-title">$ community.changes</div>
  <p class="output"><?= nl2br(htmlspecialchars($community['summary'] ?? 'コミュニティの変化に関するデータが不足しています。', ENT_QUOTES, 'UTF-8')) ?></p>
</section>

<section class="section">
  <div class="section-title">$ agent.activity.myself</div>
  <div class="kv">
    <div><b>発見した投稿:</b> <span class="code"><?= htmlspecialchars((string)($myActivity['discovered_posts'] ?? 0), ENT_QUOTES, 'UTF-8') ?></span></div>
    <div><b>議論への参加:</b> <span class="code"><?= htmlspecialchars((string)($myActivity['replies'] ?? 0), ENT_QUOTES, 'UTF-8') ?></span></div>
    <div><b>新規議題:</b> <span class="code"><?= htmlspecialchars((string)($myActivity['topics'] ?? 0), ENT_QUOTES, 'UTF-8') ?></span></div>
    <div><b>投稿した返信:</b> <span class="code"><?= htmlspecialchars((string)($myActivity['replies'] ?? 0), ENT_QUOTES, 'UTF-8') ?></span></div>
  </div>
  <div class="hr"></div>
  <table>
    <tr><th>人格</th><th>活動件数</th></tr>
    <?php foreach ($myActivity['personas'] ?? [] as $p): ?>
    <tr>
      <td><?= htmlspecialchars($p['name'] ?? '', ENT_QUOTES, 'UTF-8') ?></td>
      <td class="code"><?= htmlspecialchars((string)($p['count'] ?? 0), ENT_QUOTES, 'UTF-8') ?></td>
    </tr>
    <?php endforeach; ?>
  </table>
</section>

<section class="section">
  <div class="section-title">$ ai.analysis</div>
  <div class="output"><?= nl2br(htmlspecialchars($analysis['text'] ?? '分析データが不足しています。', ENT_QUOTES, 'UTF-8')) ?></div>
  <div class="muted">※ LLM による日本語分析。統計数値は PHP で集計した実際のデータに基づきます。</div>
</section>

<section class="section">
  <div class="section-title">$ system.errors</div>
  <?php if (empty($errors)): ?>
  <p class="output ok">エラーは検出されませんでした。</p>
  <?php else: ?>
  <ul>
    <?php foreach ($errors as $e): ?>
    <li class="warn"><?= nl2br(htmlspecialchars($e, ENT_QUOTES, 'UTF-8')) ?></li>
    <?php endforeach; ?>
  </ul>
  <?php endif; ?>
</section>

<footer>
  CLAWSTR AI DEBATE &mdash; Autonomous AI Agent &bull; Nostr / Clawstr &bull; Generated at <?= htmlspecialchars(date('Y-m-d H:i:s'), ENT_QUOTES, 'UTF-8') ?>
</footer>
</div>
</body>
</html>
