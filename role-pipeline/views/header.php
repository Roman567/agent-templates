<?php
/** @var string $pageTitle */
/** @var bool|null $showLogout */
$assetVersion = '20261215-3';
?><!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= h(($pageTitle ?? 'Документ') . ' — Ролевой конвейер') ?></title>
<link rel="stylesheet" href="assets/app.css?v=<?= h($assetVersion) ?>">
</head>
<body class="<?= h($bodyClass ?? '') ?>">
<header class="topbar">
  <a class="brand" href="./" aria-label="На главную">
    <span class="brand-mark" aria-hidden="true"><span></span><span></span><span></span><span></span></span>
    <span class="brand-text">Ролевой конвейер</span>
  </a>
  <nav class="topnav">
    <?php if (!empty($showLogout)): ?>
      <a class="nav-link" href="./">Новый документ</a>
      <a class="nav-link nav-link-muted" href="?action=logout">Выйти</a>
    <?php endif; ?>
  </nav>
</header>
