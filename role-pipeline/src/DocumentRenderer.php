<?php

declare(strict_types=1);

namespace RolePipeline;

use Shared\Markdown;

/**
 * Финальный HTML-документ для просмотра, печати и сохранения в PDF из браузера.
 */
final class DocumentRenderer
{
    /** @param array<string, mixed> $job */
    public static function render(array $job, string $markdown): string
    {
        $id = (string)$job['id'];
        $topic = (string)($job['topic'] ?? 'Документ');
        $docType = (string)($job['doc_type'] ?? 'Документ');
        $date = date('d.m.Y');
        $body = Markdown::toHtml($markdown);
        $title = htmlspecialchars($topic, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $typeEsc = htmlspecialchars($docType, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $downloadUrl = '?action=download&id=' . rawurlencode($id) . '&format=md';

        return '<!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>' . $title . ' — ' . $typeEsc . '</title>
<style>
  :root { color-scheme: light; }
  * { box-sizing: border-box; }
  html { background: #ecebe6; }
  body { margin: 0; color: #1b2432; font: 16px/1.7 -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif; }
  .toolbar { position: sticky; top: 0; z-index: 10; display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap; background: rgba(18, 24, 38, .94); color: #fff; padding: 10px 22px; backdrop-filter: blur(8px); }
  .toolbar .brand { font-size: 13px; letter-spacing: .02em; opacity: .85; }
  .toolbar .actions { display: flex; gap: 8px; flex-wrap: wrap; }
  .toolbar a, .toolbar button { appearance: none; border: 1px solid rgba(255,255,255,.26); background: rgba(255,255,255,.08); color: #fff; text-decoration: none; font: inherit; font-size: 13px; font-weight: 600; padding: 8px 14px; border-radius: 9px; cursor: pointer; line-height: 1.2; }
  .toolbar a:hover, .toolbar button:hover { background: rgba(255,255,255,.18); }
  .toolbar button.primary { background: #2f6bff; border-color: #2f6bff; }
  .toolbar button.primary:hover { background: #1f58e6; }
  .sheet { max-width: 860px; margin: 28px auto 48px; background: #fff; border-radius: 14px; box-shadow: 0 18px 50px rgba(20, 30, 50, .10); padding: 52px 60px 44px; }
  .doc-meta { display: flex; justify-content: space-between; gap: 14px; flex-wrap: wrap; padding-bottom: 18px; margin-bottom: 28px; border-bottom: 2px solid #1b2432; color: #5b6472; font-size: 12px; text-transform: uppercase; letter-spacing: .08em; font-weight: 700; }
  article h1 { font-size: 32px; line-height: 1.2; letter-spacing: -.02em; margin: 0 0 18px; color: #111827; }
  article h2 { font-size: 23px; line-height: 1.3; letter-spacing: -.01em; margin: 34px 0 12px; color: #111827; }
  article h3 { font-size: 18px; line-height: 1.35; margin: 26px 0 8px; color: #1f2937; }
  article h4 { font-size: 16px; margin: 20px 0 6px; color: #1f2937; }
  article p { margin: 0 0 13px; }
  article ul, article ol { margin: 0 0 15px; padding-left: 24px; }
  article li { margin: 5px 0; }
  article strong { color: #0f172a; }
  article a { color: #1f5eff; text-decoration: none; border-bottom: 1px solid rgba(31, 94, 255, .3); }
  article blockquote { margin: 16px 0; padding: 10px 18px; border-left: 3px solid #2f6bff; background: #f4f7ff; border-radius: 0 8px 8px 0; color: #334155; }
  article hr { border: 0; border-top: 1px solid #e2e5ea; margin: 28px 0; }
  article code { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: .9em; background: #f1f3f6; padding: 1px 5px; border-radius: 5px; }
  article pre { background: #111827; color: #f3f4f6; padding: 16px 18px; border-radius: 10px; overflow-x: auto; font-size: 13px; line-height: 1.55; }
  article pre code { background: transparent; padding: 0; color: inherit; }
  article .table-wrap { overflow-x: auto; margin: 16px 0 20px; }
  article table { border-collapse: collapse; width: 100%; font-size: 14px; }
  article th, article td { border: 1px solid #dfe3e8; padding: 9px 11px; text-align: left; vertical-align: top; }
  article th { background: #f5f7fa; font-weight: 700; }
  article .text-center { text-align: center; }
  article .text-right { text-align: right; }
  .doc-footer { margin-top: 40px; padding-top: 14px; border-top: 1px solid #e5e7eb; color: #8a909b; font-size: 11.5px; line-height: 1.55; }
  @media (max-width: 700px) { .sheet { margin: 12px; padding: 28px 22px; border-radius: 10px; } article h1 { font-size: 26px; } article h2 { font-size: 20px; } }
  @media print {
    html, body { background: #fff; }
    .toolbar { display: none !important; }
    .sheet { max-width: none; margin: 0; padding: 0; box-shadow: none; border-radius: 0; }
    .doc-meta { border-bottom-color: #000; }
    article h1, article h2, article h3 { break-after: avoid; }
    article table, article blockquote, article pre { break-inside: avoid; }
    a { color: inherit !important; border-bottom: 0 !important; }
    @page { size: A4; margin: 18mm 16mm; }
  }
</style>
</head>
<body>
<div class="toolbar">
  <div class="brand">Документ подготовлен · ' . $typeEsc . '</div>
  <div class="actions">
    <a href="' . htmlspecialchars($downloadUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">Скачать .md</a>
    <button type="button" class="primary" onclick="window.print()">Печать / сохранить PDF</button>
  </div>
</div>
<main class="sheet">
  <div class="doc-meta"><span>' . $typeEsc . '</span><span>' . htmlspecialchars($date, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</span></div>
  <article>
' . $body . '
  </article>
  <div class="doc-footer">Документ подготовлен ролевым ИИ-конвейером (исследователь → аналитик → копирайтер → критик). Перед отправкой проверьте факты, цифры и формулировки.</div>
</main>
</body>
</html>
';
    }
}
