<?php
/**
 * Upgrade Assistant for Zen Cart
 *
 * @requires    PHP 8.3+
 * @author      Marcopolo
 * @copyright   2026
 * @license     GNU General Public License (GPL) - https://www.zen-cart.com/license/2_0.txt
 * @version     1.0.0
 * @updated     12-05-2026
 * @github      https://github.com/CcMarc/UpgradeAssistant
 */
declare(strict_types=1);

use UpgradeAssistant\App;

const UA_RUN = true;
const UA_DIR = __DIR__;
require __DIR__ . '/version.php';
require __DIR__ . '/lib/App.php';
App::boot();

header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; connect-src 'self'; font-src 'self'; frame-ancestors 'none'; base-uri 'none'; form-action 'self'");
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');

$why = App::data() === null ? '' : App::claim();
$text = App::text();
$e = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
$v = rawurlencode(UA_VERSION . '-' . substr(md5((string)@filemtime(__DIR__ . '/assets/app.js') . (string)@filemtime(__DIR__ . '/assets/app.css') . (string)@filemtime(__DIR__ . '/lang/en.php')), 0, 8));
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<meta name="color-scheme" content="light dark">
<title><?= $e($text['title'] . ' ' . $text['title_for']) ?></title>
<link rel="preload" href="assets/fonts/atkinson-hyperlegible-next-latin-wght-normal.woff2" as="font" type="font/woff2" crossorigin>
<link rel="stylesheet" href="assets/app.css?v=<?= $v ?>">
<link rel="icon" href="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 32 32'%3E%3Crect width='32' height='32' rx='8' fill='%230f6e6a'/%3E%3Cpath d='M9 21l5-5 4 3 6-8' stroke='%23ffd24a' stroke-width='3' fill='none' stroke-linecap='round' stroke-linejoin='round'/%3E%3C/svg%3E">
<script type="application/json" id="ua-text"><?= json_encode($text, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?></script>
<script type="application/json" id="ua-meta"><?= json_encode(['version' => UA_VERSION, 'repo' => UA_REPO, 'php' => PHP_VERSION, 'blocked' => $why], JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
<script src="assets/app.js?v=<?= $v ?>" defer></script>
</head>
<body>
<a class="skip" href="#main"><?= $e($text['a11y.skip']) ?></a>
<div class="frame">
  <header class="brand">
    <svg class="brand-mark" viewBox="0 0 32 32" aria-hidden="true"><rect width="32" height="32" rx="8"/><path d="M9 21l5-5 4 3 6-8"/></svg>
    <span class="brand-name"><?= $e($text['title']) ?></span>
    <span class="brand-for"><?= $e($text['title_for']) ?></span>
    <span class="brand-ver">v<?= $e(UA_VERSION) ?></span>
    <span class="store-chip" data-store-chip hidden></span>
  </header>
  <nav class="route" aria-label="<?= $e($text['a11y.progress']) ?>">
    <ol>
      <?php foreach (['store', 'check', 'map', 'package', 'handoff'] as $stage): ?>
      <li data-stage="<?= $stage ?>"><span class="route-dot" aria-hidden="true"></span><span class="route-label"><?= $e($text['route.' . $stage]) ?></span></li>
      <?php endforeach; ?>
    </ol>
    <div class="remove-box" data-remove-box><button type="button" class="link-btn" data-remove><?= $e($text['remove.link']) ?></button></div>
  </nav>
  <main id="main" tabindex="-1">
    <noscript><p><?= $e($text['nojs']) ?></p></noscript>
  </main>
</div>
<dialog id="compare" class="compare" aria-labelledby="compare-title">
  <div class="compare-head">
    <h2 id="compare-title"></h2>
    <button type="button" class="btn quiet" data-close><?= $e($text['compare.close']) ?></button>
  </div>
  <div class="compare-cols" aria-hidden="true"><span data-left></span><span><?= $e($text['compare.yours']) ?></span></div>
  <div class="compare-body"></div>
</dialog>
</body>
</html>
