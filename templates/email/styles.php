<?php
// styles.php - 共通インラインCSS（ターミナル風）
return <<<'CSS'
<style>
  * { box-sizing: border-box; margin: 0; padding: 0; }
  body {
    background: #0a0a0a;
    color: #b2ffb2;
    font-family: "Courier New", Courier, monospace;
    font-size: 13px;
    line-height: 1.5;
    margin: 0;
    padding: 20px;
  }
  .container {
    max-width: 720px;
    margin: 0 auto;
    border: 1px solid #1a4a1a;
    background: #050505;
    padding: 24px;
  }
  header {
    border-bottom: 2px solid #2d8a2d;
    padding-bottom: 12px;
    margin-bottom: 20px;
  }
  h1 { font-size: 16px; color: #4df04d; letter-spacing: 2px; text-transform: uppercase; }
  .meta { color: #7a7a7a; font-size: 11px; margin-top: 6px; }
  .section { margin-bottom: 26px; }
  .section-title {
    color: #4df04d;
    font-size: 12px;
    letter-spacing: 1px;
    border-bottom: 1px solid #1a4a1a;
    padding-bottom: 4px;
    margin-bottom: 10px;
    text-transform: uppercase;
  }
  .prompt { color: #4df04d; font-weight: bold; white-space: pre-wrap; }
  .output { color: #d0d0d0; white-space: pre-wrap; margin-left: 2px; }
  .kv { display: flex; flex-wrap: wrap; gap: 16px 32px; }
  .kv div { font-size: 12px; }
  .kv b { color: #a0f0a0; }
  ul { list-style: none; padding-left: 2px; }
  li { margin-bottom: 6px; color: #c8c8c8; }
  li b { color: #b2ffb2; }
  .code { color: #8cf08c; }
  .warn { color: #f0a0a0; }
  .ok { color: #6ff06f; }
  .err { color: #f06f6f; }
  .muted { color: #7a7a7a; }
  .link { color: #6fb0f0; text-decoration: underline; }
  .hr { border-top: 1px solid #1a4a1a; margin: 14px 0; }
  footer {
    font-size: 10px;
    color: #5a5a5a;
    border-top: 1px solid #1a4a1a;
    padding-top: 10px;
  }
  table { width: 100%; border-collapse: collapse; font-size: 12px; }
  th, td { text-align: left; padding: 4px 6px; border-bottom: 1px solid #144414; }
  th { color: #4df04d; }
  tr:nth-child(even) td { background: #0b0b0b; }
  @media (max-width: 600px) {
    body { padding: 10px; }
    .container { padding: 14px; }
    .kv { flex-direction: column; gap: 6px; }
  }
</style>
CSS;
