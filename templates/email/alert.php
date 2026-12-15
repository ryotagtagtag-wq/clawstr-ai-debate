<?php
// alert.php - アラートメール
// 変数: $title, $time, $items (配列: [type, message])
?>
<html>
<head>
<meta charset="UTF-8">
<title><?= htmlspecialchars($title ?? 'ALERT', ENT_QUOTES, 'UTF-8') ?></title>
<?= $styles ?>
</head>
<body>
<div class="container">
<header>
  <h1>CLAWSTR AI DEBATE</h1>
  <div class="meta warn"><?= htmlspecialchars($title ?? 'アラート', ENT_QUOTES, 'UTF-8') ?></div>
  <div class="meta"><?= htmlspecialchars($time ?? '', ENT_QUOTES, 'UTF-8') ?></div>
</header>
<section class="section">
  <div class="section-title warn">$ system.alert</div>
  <?php if (empty($items)): ?>
  <p class="output ok">異常は検出されませんでした。</p>
  <?php else: ?>
  <ul>
    <?php foreach ($items as $item): ?>
    <li class="warn"><b><?= htmlspecialchars($item['type'] ?? 'error', ENT_QUOTES, 'UTF-8') ?>:</b> <?= nl2br(htmlspecialchars($item['message'] ?? '', ENT_QUOTES, 'UTF-8')) ?></li>
    <?php endforeach; ?>
  </ul>
  <?php endif; ?>
</section>
<footer>
  CLAWSTR AI DEBATE &mdash; Autonomous AI Agent &bull; <?= htmlspecialchars(date('Y-m-d H:i:s'), ENT_QUOTES, 'UTF-8') ?>
</footer>
</div>
</body>
</html>
