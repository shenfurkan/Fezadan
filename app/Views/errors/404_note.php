<?php 
$page_title = "FEZADAN | Not bulunamadı";
$notesHome = defined('NOTES_SITE_URL') ? rtrim(NOTES_SITE_URL, '/') : 'https://notlar.fezadan.org';
$mainSite = defined('SITE_URL') ? rtrim(SITE_URL, '/') : 'https://fezadan.org';
require_once ROOT . '/app/Views/inc/notes_header.php'; 
?>

<style>
    body { overflow: hidden; height: 100vh; }
    .bg-text-404 {
        position: absolute; top: 40%; left: 50%; transform: translate(-50%, -50%);
        font-family: 'Syne', sans-serif; font-size: 20vw; font-weight: 800;
        color: var(--text-main); opacity: 0.05; pointer-events: none; z-index: 0; line-height: 1;
    }
    .not-found-actions { display: flex; flex-wrap: wrap; justify-content: center; gap: 1rem; }
</style>

<main class="flex-grow relative flex flex-col justify-center items-center text-center px-4">
    <div class="bg-text-404">404</div>
    <div class="relative z-10">
        <h1 class="font-syne text-4xl md:text-6xl font-bold text-[var(--text-main)] mb-4 uppercase tracking-wider">
            Not Bulunamadı
        </h1>
        <p class="text-[var(--text-main)] opacity-80 text-lg md:text-xl font-light mb-10 tracking-wide">
            Bu not silinmiş veya hiç yayınlanmamış olabilir.
        </p>
        <div class="not-found-actions">
            <a href="<?= htmlspecialchars($notesHome, ENT_QUOTES, 'UTF-8') ?>" class="inline-block border border-[var(--text-accent)] text-[var(--text-accent)] px-8 py-3 uppercase tracking-[0.2em] text-xs font-bold font-syne hover:bg-[var(--text-accent)] hover:text-[#FEF9E1] transition-all duration-300">
                Notlara Dön
            </a>
            <a href="<?= htmlspecialchars($mainSite, ENT_QUOTES, 'UTF-8') ?>" class="inline-block border border-[var(--text-main)] text-[var(--text-main)] px-8 py-3 uppercase tracking-[0.2em] text-xs font-bold font-syne hover:bg-[var(--text-main)] hover:text-[var(--bg-paper)] transition-all duration-300">
                Ana Site
            </a>
        </div>
    </div>
</main>

<?php 
?>