<?php
// system-notice.php - システム通知メール
// 変数: $title, $time, $message
?>
<html>
<head>
<meta charset="UTF-8">
<title><?= htmlspecialchars($title ?? 'NOTICE', ENT_QUOTES, 'UTF-8') ?></title>
<?= $styles ?>
</head>
<body>
<div class="container">
<header>
  <h1>CLAWSTR AI DEBATE</h1>
  <div class="meta ok"><?= htmlspecialchars($title ?? 'システム通知', ENT_QUOTES, 'UTF-8') ?></div>
  <div class="meta"><?= htmlspecialchars($time ?? '', ENT_QUOTES, 'UTF-8') ?></div>
</header>
<section class="section">
  <div class="section-title ok">$ system.notice</div>
  <div class="output"><?= nl2br(htmlspecialchars($message ?? '', ENT_QUOTES, 'UTF-8')) ?></div>
</section>
<footer>
  CLAWSTR AI DEBATE &mdash; Autonomous AI Agent &bull; <?= htmlspecialchars(date('Y-m-d H:i:s'), ENT_QUOTES, 'UTF-8') ?>
</footer>
</div>
</body>
</html>
