<?php
declare(strict_types=1);

$asset = static function (string $path): string {
    $full = __DIR__ . '/' . $path;
    return $path . '?v=' . (is_file($full) ? (string)filemtime($full) : '1');
};

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store, max-age=0');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header('Cross-Origin-Opener-Policy: same-origin');
header('Cross-Origin-Resource-Policy: same-origin');
header('Permissions-Policy: camera=(), microphone=(), geolocation=(), interest-cohort=(), browsing-topics=()');
header_remove('X-Powered-By');
header(
    "Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self'; "
    . "img-src 'self' data:; font-src 'self'; connect-src 'none'; worker-src 'self'; media-src 'none'; "
    . "object-src 'none'; frame-ancestors 'none'; base-uri 'none'; form-action 'none'; "
    . "require-trusted-types-for 'script'; trusted-types wrapped-worker"
);

$canonical = 'https://wrapped.fezadan.org/';
$description = 'Twitter arşivini seç, 2026 Wrapped\'ini gör. Tamamen lokal; dosya cihazından çıkmaz.';
$ogImage = $canonical . $asset('assets/img/wrapped-og.jpg');
?><!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Twitter Wrapped 2026</title>
    <meta name="description" content="<?= htmlspecialchars($description, ENT_QUOTES, 'UTF-8') ?>">
    <link rel="canonical" href="<?= $canonical ?>">
    <meta name="theme-color" content="#000000">
    <meta property="og:type" content="website">
    <meta property="og:title" content="Twitter Wrapped 2026">
    <meta property="og:description" content="<?= htmlspecialchars($description, ENT_QUOTES, 'UTF-8') ?>">
    <meta property="og:url" content="<?= $canonical ?>">
    <meta property="og:image" content="<?= htmlspecialchars($ogImage, ENT_QUOTES, 'UTF-8') ?>">
    <meta property="og:image:type" content="image/jpeg">
    <meta property="og:image:width" content="1200">
    <meta property="og:image:height" content="630">
    <meta property="og:image:alt" content="Twitter Wrapped 2026; mavi Twitter kuşu ve asit renkli degrade">
    <meta name="twitter:card" content="summary_large_image">
    <meta name="twitter:title" content="Twitter Wrapped 2026">
    <meta name="twitter:description" content="<?= htmlspecialchars($description, ENT_QUOTES, 'UTF-8') ?>">
    <meta name="twitter:image" content="<?= htmlspecialchars($ogImage, ENT_QUOTES, 'UTF-8') ?>">
    <meta name="twitter:image:alt" content="Twitter Wrapped 2026; mavi Twitter kuşu ve asit renkli degrade">
    <meta name="wrapped-worker" content="<?= $asset('assets/js/wrapped-worker.js') ?>">
    <link rel="icon" href="assets/img/x-logo.svg" type="image/svg+xml">
    <link rel="stylesheet" href="<?= $asset('assets/css/fonts.css') ?>">
    <link rel="stylesheet" href="<?= $asset('assets/css/wrapped.css') ?>">
    <script src="<?= $asset('assets/js/wrapped.js') ?>" defer></script>
</head>
<body>
    <div id="landing" class="landing">
        <div class="x-watermark" aria-hidden="true">
            <img class="x-logo" src="assets/img/x-logo.svg" alt="">
        </div>

        <main class="landing-main">
            <div class="landing-hero">
                <p class="eyebrow eyebrow--bird"><img class="x-logo" src="assets/img/x-logo.svg" alt="" width="12" height="12">TWITTER ARŞİVİNDEN</p>
                <h1 class="landing-title" aria-label="Twitter Wrapped 2026">2026WRAPPED</h1>
            </div>
            <p class="lead">Twitter arşivini seç. Yılın özetini gör. Dosya cihazından çıkmaz.</p>

            <label class="drop" id="drop" for="file-input">
                <input id="file-input" type="file" accept=".zip,application/zip" hidden>
                <span class="drop-mark" aria-hidden="true">↓</span>
                <span class="drop-title">Arşiv ZIP'ini seç</span>
                <span class="drop-hint">veya buraya sürükle</span>
            </label>

            <div class="landing-notes">
                <p class="landing-local"><strong>%100 LOKAL</strong>
                    Verilerin tarayıcında okunur; sunucuya yüklenmez, ağ erişimi kapalıdır.</p>
                <p><strong>Nasıl indirilir?</strong> Twitter → Settings and privacy → Your account →
                    <a href="https://x.com/settings/download_your_data" target="_blank" rel="noopener">Download an archive of your data</a>.
                    Hazır olması birkaç saat sürebilir.</p>
                <p><strong>Neden arşiv?</strong> Twitter 2023'te ücretsiz API'yi kapattı ve webden veri okumayı
                    kısıtladı. Wrapped'in çalışması için tek yol arşivini indirmen.</p>
                <p><strong>Ne okunur?</strong> Gönderiler, uzun gönderiler, beğeniler, hesap bilgisi ve takip listeleri.
                    DM'ler, medya, IP ve reklam kayıtları açılmaz.</p>
                <p><strong>Ne kadar sürer?</strong> Arşivin boyutuna göre 5–30 saniye. Masaüstünde dene.</p>
            </div>
        </main>

        <footer class="landing-foot">
            <span>TWITTER WRAPPED</span>
            <a class="landing-brand" href="https://fezadan.org" aria-label="fezadan.org">
                <img src="assets/img/fezadan-logo-160.webp" alt="" width="160" height="86">
                <span>fezadan.org</span>
            </a>
        </footer>
    </div>

    <div id="loading" class="screen" hidden>
        <div class="screen-card">
            <p class="eyebrow">ARŞİV OKUNUYOR</p>
            <div class="progress" id="progress" role="progressbar" aria-label="Arşiv okuma ilerlemesi" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0">
                <div id="progress-fill" class="progress-fill"></div>
            </div>
            <p id="loading-phase" class="screen-line">Arşiv açılıyor…</p>
            <p id="loading-detail" class="footnote"></p>
            <button id="cancel-archive" class="link-btn" type="button">Vazgeç</button>
        </div>
    </div>

    <div id="error" class="screen" role="alert" hidden>
        <div class="screen-card">
            <p class="eyebrow">BİR SORUN VAR</p>
            <h2 id="error-title" class="screen-title">Arşiv okunamadı.</h2>
            <p id="error-text" class="screen-line"></p>
            <button id="error-retry" class="btn" type="button">Başka bir dosya seç</button>
        </div>
    </div>

    <div id="story" class="story" hidden>
        <header class="story-top">
            <a class="story-brand" href="https://fezadan.org" aria-label="fezadan.org">
                <img class="brand-logo" src="assets/img/fezadan-logo-160.webp" alt="" width="160" height="86">
                <span class="brand brand--small">WRAPPED</span>
            </a>
            <div id="year-chips" class="year-chips" role="group" aria-label="Yıl seç"></div>
            <button id="story-close" class="icon-btn" type="button" aria-label="Kapat">×</button>
        </header>
        <div class="story-progress"><div id="story-progress-fill" class="story-progress-fill"></div></div>
        <div id="scene-track" class="scene-track" tabindex="0" aria-label="Wrapped sahneleri"></div>
        <nav class="story-nav" aria-label="Sahne gezinme">
            <button id="prev-scene" class="nav-btn" type="button" aria-label="Önceki sahne">←</button>
            <span id="scene-count" class="nav-count">1 / 1</span>
            <button id="next-scene" class="nav-btn" type="button" aria-label="Sonraki sahne">→</button>
        </nav>
        <p id="scene-live" class="sr-only" aria-live="polite"></p>
    </div>

    <noscript>
        <p class="noscript">Bu sayfa arşivi tarayıcında işlemek için JavaScript'e ihtiyaç duyar.</p>
    </noscript>
</body>
</html>
