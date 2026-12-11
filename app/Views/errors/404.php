<?php
$isEn = class_exists('App') && App::getLang() === 'EN';
$notesUrl = defined('NOTES_SITE_URL') ? rtrim(NOTES_SITE_URL, '/') : 'https://notlar.fezadan.org';
?>
<!doctype html>
<html lang="<?= $isEn ? 'en' : 'tr' ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $isEn ? 'Page not found' : 'Sayfa bulunamadı' ?> | Fezadan</title>
    <style>
        :root {
            color-scheme: light dark;
            --paper: #FEF9E1;
            --ink: #6D2323;
            --accent: #A31D1D;
        }
        @media (prefers-color-scheme: dark) {
            :root {
                --paper: #120A0A;
                --ink: #FEF9E1;
                --accent: #E1C89E;
            }
        }
        body {
            min-height: 100vh;
            margin: 0;
            display: grid;
            place-items: center;
            padding: 2rem 1.5rem;
            box-sizing: border-box;
            background: var(--paper);
            color: var(--ink);
            font-family: ui-sans-serif, system-ui, -apple-system, "Segoe UI", sans-serif;
            text-align: center;
        }
        .not-found {
            width: min(100%, 34rem);
            border: 2px solid var(--ink);
            padding: clamp(2rem, 8vw, 3.5rem) clamp(1.25rem, 6vw, 3rem);
            box-shadow: 8px 8px 0 var(--ink);
        }
        .not-found__code {
            margin: 0;
            font-size: clamp(4.5rem, 18vw, 8rem);
            line-height: 0.9;
            letter-spacing: -0.04em;
        }
        .not-found__title {
            margin: 1rem 0 0;
            font-size: clamp(1.15rem, 4vw, 1.6rem);
            line-height: 1.3;
        }
        .not-found__text {
            margin: 0.75rem auto 0;
            max-width: 28rem;
            font-size: 0.95rem;
            line-height: 1.6;
            opacity: 0.85;
        }
        .not-found__actions {
            display: flex;
            flex-wrap: wrap;
            justify-content: center;
            gap: 0.75rem;
            margin-top: 1.75rem;
        }
        .not-found__link {
            display: inline-block;
            padding: 0.8rem 1.2rem;
            border: 2px solid var(--ink);
            color: var(--ink);
            font-size: 0.72rem;
            font-weight: 700;
            letter-spacing: 0.12em;
            text-transform: uppercase;
            text-decoration: none;
        }
        .not-found__link:hover,
        .not-found__link:focus-visible {
            background: var(--ink);
            color: var(--paper);
        }
        .not-found__link--primary {
            background: var(--ink);
            color: var(--paper);
        }
        .not-found__link--primary:hover,
        .not-found__link--primary:focus-visible {
            background: var(--accent);
            border-color: var(--accent);
        }
    </style>
</head>
<body>
    <main class="not-found">
        <p class="not-found__code">404</p>
        <h1 class="not-found__title"><?= $isEn ? 'This page could not be found' : 'Aradığın sayfa bulunamadı' ?></h1>
        <p class="not-found__text">
            <?= $isEn
                ? 'The address may have changed, or the page was removed.'
                : 'Adres değişmiş veya sayfa kaldırılmış olabilir.' ?>
        </p>
        <div class="not-found__actions">
            <a class="not-found__link not-found__link--primary" href="<?= $isEn ? '/en' : '/tr' ?>"><?= $isEn ? 'Home' : 'Ana sayfa' ?></a>
            <a class="not-found__link" href="<?= $isEn ? '/en/articles' : '/tr/makaleler' ?>"><?= $isEn ? 'Articles' : 'Makaleler' ?></a>
            <a class="not-found__link" href="<?= htmlspecialchars($notesUrl, ENT_QUOTES, 'UTF-8') ?>"><?= $isEn ? 'Notes' : 'Notlar' ?></a>
        </div>
    </main>
</body>
</html>
