<?php

class SeoController extends Controller {

    /**
     * Search engines and AI answer engines may read the site; training crawlers are declined.
     * Content-Signal is not part of the Robots Exclusion Protocol and Bing's parser reports it
     * as an error, so the same preference is expressed with plain user-agent groups.
     * Answer-engine user agents (ChatGPT-User, PerplexityBot) are intentionally not listed.
     */
    private const AI_TRAINING_BLOCK = "User-agent: GPTBot\nUser-agent: Google-Extended\nUser-agent: ClaudeBot\nUser-agent: CCBot\nUser-agent: Bytespider\nDisallow: /\n\n";

    private function getPDO() {
        return Db::pdo();
    }

    public function robots() {
        $host = $_SERVER['HTTP_HOST'] ?? 'fezadan.org';
        $isNotes = (strpos($host, 'notlar.') === 0);
        
        $base = defined('SITE_URL') ? rtrim(SITE_URL, '/') : 'https://fezadan.org';
        $notesBase = defined('NOTES_SITE_URL') ? rtrim(NOTES_SITE_URL, '/') : 'https://notlar.fezadan.org';
        
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: public, max-age=3600');
        
        if ($isNotes) {
            echo "# notlar.fezadan.org - robots.txt\n\n";
            echo self::AI_TRAINING_BLOCK;
            echo "User-agent: *\n";
            echo "Allow: /\n";
            echo "Disallow: /admin/\n";
            echo "Disallow: /app/\n\n";
        } else {
            echo "# fezadan.org - robots.txt\n\n";
            echo self::AI_TRAINING_BLOCK;
            echo "User-agent: *\n";
            echo "Allow: /\n";
            echo "Disallow: /yonetim/\n";
            echo "Disallow: /yonetim\n";
            echo "Disallow: /git-deploy.php\n";
            echo "Disallow: /app/\n";
            echo "Disallow: /scripts/\n";
            echo "Disallow: /logs/\n";
            echo "Disallow: /backups/\n";
            echo "Disallow: /admin/\n\n";
        }
        echo 'Sitemap: ' . ($isNotes ? $notesBase . '/sitemap_notes.xml' : $base . '/sitemap.xml') . "\n";
        exit;
    }

    public function sitemapIndex() {
        $this->serveXml($this->generateSitemapIndexXml(), time());
    }

    public function sitemapMain() {
        $xml = $this->getCacheOrGenerate('sitemap_main.xml', fn() => $this->generateSitemapMainXml());
        $this->serveXml($xml, $this->getMaxDbModificationTime());
    }

    public function sitemapNotes() {
        $xml = $this->getCacheOrGenerate('sitemap_notes.xml', fn() => $this->generateSitemapNotesXml());
        $this->serveXml($xml, $this->getMaxDbModificationTime());
    }

    public function regenerateAllCache() {
        $xmlIndex = $this->generateSitemapIndexXml();
        $xmlMain = $this->generateSitemapMainXml();
        $xmlNotes = $this->generateSitemapNotesXml();

        $this->writeAtomic(sys_get_temp_dir() . '/fezadan_sitemap.xml', $xmlIndex);
        $this->writeAtomic(sys_get_temp_dir() . '/fezadan_sitemap_main.xml', $xmlMain);
        $this->writeAtomic(sys_get_temp_dir() . '/fezadan_sitemap_notes.xml', $xmlNotes);

        $this->writeAtomic(ROOT . '/public_html/sitemap.xml', $xmlIndex);
        $this->writeAtomic(ROOT . '/public_html/sitemap_main.xml', $xmlMain);
        $this->writeAtomic(ROOT . '/public_html/sitemap_notes.xml', $xmlNotes);
    }

    private function generateSitemapIndexXml(): string {
        $base = defined('SITE_URL') ? rtrim(SITE_URL, '/') : 'https://fezadan.org';

        // One host per sitemap: subdomains advertise their own sitemaps in their own robots.txt.
        $xmlIndex  = '<?xml version="1.0" encoding="UTF-8"?>' . PHP_EOL;
        $xmlIndex .= '<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . PHP_EOL;
        $xmlIndex .= "  <sitemap><loc>{$base}/sitemap_main.xml</loc></sitemap>" . PHP_EOL;
        $xmlIndex .= '</sitemapindex>';

        return $xmlIndex;
    }

    private function generateSitemapMainXml(): string {
        $pdo = $this->getPDO();
        $base = defined('SITE_URL') ? rtrim(SITE_URL, '/') : 'https://fezadan.org';
        $articles   = $pdo->query("
            SELECT a.id, a.slug, a.lang, a.created_at, COALESCE(a.updated_at, a.created_at) AS lastmod,
                   au.slug AS author_slug, a.translation_of
            FROM articles a
            LEFT JOIN authors au ON a.author_id = au.id
            WHERE " . ArticleQueries::PUBLISHED . "
            ORDER BY a.created_at DESC
        ")->fetchAll(\PDO::FETCH_ASSOC);

        $articleMap = [];
        $translations = [];
        foreach ($articles as $a) {
            $articleMap[$a['id']] = $a;
            if (!empty($a['translation_of'])) {
                $translations[$a['translation_of']][] = $a;
            }
        }

        $categories = $pdo->query("
            SELECT DISTINCT ac.category_id, a.lang
            FROM article_categories ac
            JOIN articles a ON ac.article_id = a.id
            WHERE " . ArticleQueries::PUBLISHED . "
        ")->fetchAll(\PDO::FETCH_ASSOC);
        
        $authors = $pdo->query("
            SELECT DISTINCT au.slug, a.lang
            FROM authors au
            JOIN articles a ON " . ArticleQueries::byAuthor('au.id') . "
            WHERE " . ArticleQueries::PUBLISHED . "
        ")->fetchAll(\PDO::FETCH_ASSOC);

        // Real modification dates: never report a page as changed just because the sitemap was generated.
        $articleTimes = array_map(
            static fn(array $article): int => (int)strtotime($article['lastmod'] ?? $article['created_at']),
            $articles
        );
        $latest = $articleTimes ? max($articleTimes) : 0;
        $configMtime = (int)@filemtime(ROOT . '/app/Config/config.php');
        $contentDate = date('Y-m-d', $latest ?: $configMtime);
        $viewDate = static function (string $view) use ($configMtime): string {
            $mtime = (int)@filemtime(ROOT . '/app/Views/front/' . $view . '.php');
            return date('Y-m-d', $mtime ?: $configMtime);
        };

        $xmlMain  = '<?xml version="1.0" encoding="UTF-8"?>' . PHP_EOL;
        $xmlMain .= '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:xhtml="http://www.w3.org/1999/xhtml">' . PHP_EOL;

        $langs = ['tr', 'en'];
        foreach ($langs as $lang) {
            $xmlMain .= "  <url><loc>" . htmlspecialchars(langUrl('', $lang), ENT_XML1) . "</loc><lastmod>" . $viewDate('home') . "</lastmod><changefreq>daily</changefreq><priority>1.0</priority></url>" . PHP_EOL;
            $xmlMain .= "  <url><loc>" . htmlspecialchars(langUrl($lang === 'en' ? 'articles' : 'makaleler', $lang), ENT_XML1) . "</loc><lastmod>" . $viewDate('articles') . "</lastmod><changefreq>daily</changefreq><priority>0.9</priority></url>" . PHP_EOL;
            $xmlMain .= "  <url><loc>" . htmlspecialchars(pageUrl('about', $lang), ENT_XML1) . "</loc><lastmod>" . $viewDate('about') . "</lastmod><changefreq>monthly</changefreq><priority>0.5</priority></url>" . PHP_EOL;
            $xmlMain .= "  <url><loc>" . htmlspecialchars(pageUrl('manifesto', $lang), ENT_XML1) . "</loc><lastmod>" . $viewDate('manifesto') . "</lastmod><changefreq>monthly</changefreq><priority>0.5</priority></url>" . PHP_EOL;
            $xmlMain .= "  <url><loc>" . htmlspecialchars(pageUrl('donate', $lang), ENT_XML1) . "</loc><lastmod>" . $viewDate('donate') . "</lastmod><changefreq>monthly</changefreq><priority>0.5</priority></url>" . PHP_EOL;
            $xmlMain .= "  <url><loc>" . htmlspecialchars(pageUrl('privacy', $lang), ENT_XML1) . "</loc><lastmod>" . $viewDate('privacy') . "</lastmod><changefreq>monthly</changefreq><priority>0.5</priority></url>" . PHP_EOL;
            $xmlMain .= "  <url><loc>" . htmlspecialchars(pageUrl('verification', $lang), ENT_XML1) . "</loc><lastmod>" . $viewDate('verification') . "</lastmod><changefreq>monthly</changefreq><priority>0.5</priority></url>" . PHP_EOL;
        }

        foreach ($articles as $article) {
            $lastMod = date('Y-m-d', strtotime($article['lastmod'] ?? $article['created_at']));
            $langCode = strtolower($article['lang'] ?? 'tr');
            $loc = htmlspecialchars(articleUrl($article['slug'], $langCode), ENT_XML1);

            $alternates = [];
            $alternates[$langCode] = $loc;
            if (!empty($article['translation_of']) && isset($articleMap[$article['translation_of']])) {
                $t = $articleMap[$article['translation_of']];
                $tLang = strtolower($t['lang'] ?? 'tr');
                $alternates[$tLang] = htmlspecialchars(articleUrl($t['slug'], $tLang), ENT_XML1);
            }
            foreach ($translations[$article['id']] ?? [] as $other) {
                $tLang = strtolower($other['lang'] ?? 'tr');
                if (!isset($alternates[$tLang])) {
                    $alternates[$tLang] = htmlspecialchars(articleUrl($other['slug'], $tLang), ENT_XML1);
                }
            }

            $xmlMain .= "  <url>" . PHP_EOL;
            $xmlMain .= "    <loc>{$loc}</loc>" . PHP_EOL;
            $xmlMain .= "    <lastmod>{$lastMod}</lastmod>" . PHP_EOL;
            $xmlMain .= "    <changefreq>weekly</changefreq>" . PHP_EOL;
            $xmlMain .= "    <priority>0.8</priority>" . PHP_EOL;
            foreach ($alternates as $hLang => $hUrl) {
                $xmlMain .= "    <xhtml:link rel=\"alternate\" hreflang=\"{$hLang}\" href=\"{$hUrl}\"/>" . PHP_EOL;
            }
            $xmlMain .= "  </url>" . PHP_EOL;
        }

        foreach ($categories as $cat) {
            $langCode = strtolower($cat['lang'] ?? 'tr');
            $path = ($langCode === 'en' ? 'articles' : 'makaleler') . '?cat=' . (int)$cat['category_id'];
            $loc = htmlspecialchars(langUrl($path, $langCode), ENT_XML1);
            $xmlMain .= "  <url><loc>{$loc}</loc><lastmod>{$contentDate}</lastmod><changefreq>weekly</changefreq><priority>0.6</priority></url>" . PHP_EOL;
        }

        foreach ($authors as $au) {
            if (empty($au['slug'])) continue;
            $langCode = strtolower($au['lang'] ?? 'tr');
            $loc = htmlspecialchars(authorUrl($au['slug'], $langCode), ENT_XML1);
            $xmlMain .= "  <url><loc>{$loc}</loc><lastmod>{$contentDate}</lastmod><changefreq>weekly</changefreq><priority>0.6</priority></url>" . PHP_EOL;
        }

        $xmlMain .= '</urlset>';

        return $xmlMain;
    }

    private function generateSitemapNotesXml(): string {
        $pdo = $this->getPDO();
        $notesBase = defined('NOTES_SITE_URL') ? rtrim(NOTES_SITE_URL, '/') : 'https://notlar.fezadan.org';
        $todayIso  = date('Y-m-d');
        $notes = $pdo->query("SELECT slug, created_at, COALESCE(updated_at, created_at) AS lastmod FROM notes ORDER BY created_at DESC")->fetchAll(\PDO::FETCH_ASSOC);

        $xmlNotes  = '<?xml version="1.0" encoding="UTF-8"?>' . PHP_EOL;
        $xmlNotes .= '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . PHP_EOL;
        $xmlNotes .= "  <url><loc>{$notesBase}/</loc><lastmod>{$todayIso}</lastmod><changefreq>daily</changefreq><priority>1.0</priority></url>" . PHP_EOL;

        foreach ($notes as $note) {
            $lastMod = date('Y-m-d', strtotime($note['lastmod'] ?? $note['created_at']));
            $loc     = htmlspecialchars($notesBase . '/not/' . $note['slug'], ENT_XML1);
            $xmlNotes .= "  <url><loc>{$loc}</loc><lastmod>{$lastMod}</lastmod><changefreq>monthly</changefreq><priority>0.8</priority></url>" . PHP_EOL;
        }
        $xmlNotes .= '</urlset>';

        return $xmlNotes;
    }

    private function getCacheOrGenerate(string $cacheName, callable $generator) {
        $cacheFile = sys_get_temp_dir() . '/fezadan_' . $cacheName;
        $maxDbTime = $this->getMaxDbModificationTime();
        $dirtyFile = sys_get_temp_dir() . '/fezadan-sitemap.dirty';
        clearstatcache(true, $cacheFile);
        clearstatcache(true, $dirtyFile);
        $dirtyTime = is_file($dirtyFile) ? (int)filemtime($dirtyFile) : 0;
        
        if (file_exists($cacheFile)) {
            $cacheTime = filemtime($cacheFile);
            // Deletions and same-second writes need the dirty marker, not only MAX(updated_at).
            // A short lifetime also recovers from changes made outside the admin/cron flow.
            if ($cacheTime >= $maxDbTime && $cacheTime >= filemtime(ROOT . '/app/Config/config.php') && $cacheTime >= filemtime(__FILE__) && $cacheTime > $dirtyTime && time() - $cacheTime < 600) {
                $cached = file_get_contents($cacheFile);
                if ($cached !== false) return $cached;
            }
        }
        
        $xml = $generator();
        $this->writeAtomic($cacheFile, $xml);
        return $xml;
    }

    private function getMaxDbModificationTime(): int {
        try {
            $pdo = $this->getPDO();
            $stmt = $pdo->query("
                SELECT MAX(lastmod) FROM (
                    SELECT MAX(COALESCE(a.updated_at, a.created_at)) AS lastmod FROM articles a WHERE " . ArticleQueries::PUBLISHED . "
                    UNION
                    SELECT MAX(COALESCE(updated_at, created_at)) AS lastmod FROM notes
                ) AS t
            ");
            $timeStr = $stmt->fetchColumn();
            return $timeStr ? strtotime($timeStr) : 0;
        } catch (\Throwable $e) {
            error_log('Error getting max DB modification time: ' . $e->getMessage());
            return time();
        }
    }

    private function serveXml(string $xml, int $lastModifiedTs) {
        $lastModifiedHttp = gmdate('D, d M Y H:i:s', $lastModifiedTs) . ' GMT';
        $etag = 'W/"' . hash('sha256', $xml) . '"';
        header('Content-Type: application/xml; charset=utf-8');
        header('Cache-Control: public, max-age=600');
        header('Last-Modified: ' . $lastModifiedHttp);
        header('ETag: ' . $etag);
        // Sitemap membership can change without increasing the latest article timestamp.
        // Only a content validator may return 304; an old If-Modified-Since is not sufficient.
        foreach (explode(',', $_SERVER['HTTP_IF_NONE_MATCH'] ?? '') as $candidate) {
            $candidate = trim($candidate);
            // Apache mod_deflate may append its representation suffix to the weak ETag.
            $candidate = preg_replace('/-gzip"$/', '"', $candidate);
            if ($candidate === '*' || preg_replace('/^W\//', '', $candidate) === substr($etag, 2)) {
                http_response_code(304);
                exit;
            }
        }
        echo $xml;
        exit;
    }

    private function writeAtomic(string $target, string $content): void {
        $dir  = dirname($target);
        $tmp  = tempnam($dir, 'sm_');
        if ($tmp === false) {
            throw new \RuntimeException('Sitemap temporary file could not be created.');
        }
        try {
            if (file_put_contents($tmp, $content) !== strlen($content)) {
                throw new \RuntimeException('Sitemap file could not be written completely.');
            }
            @chmod($tmp, 0644);
            // Never unlink the last good sitemap before the replacement is ready.
            if (!rename($tmp, $target)) {
                throw new \RuntimeException('Sitemap file could not be replaced.');
            }
        } finally {
            if (is_file($tmp)) {
                @unlink($tmp);
            }
        }
    }
}
