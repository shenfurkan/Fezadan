<p align="center">
  <img src="public_html/cdn/logo-light.png" alt="Fezadan Logo" width="240"/>
</p>

<p align="center">
  <b>Kendi sunucusunda yaşayan, gizliliği önceleyen bir yayın ve arşiv platformu</b>
</p>

---

## Fezadan Nedir?

Fezadan; makaleleri, PDF notlarını ve fotoğrafları tek bir yerde tutan, bunları kendi altyapısında yayınlayan bir PHP uygulaması. Laravel ya da Symfony gibi genel amaçlı bir çerçeve kullanmıyor. Yönlendirme, veritabanı, oturum, şablon ve güvenlik katmanlarını ihtiyacı kadar içeriyor.

Sitenin iki ana yüzü var. Ana site makaleleri, yazarları, kategorileri ve portfolyoyu sunuyor. Notlar tarafı ise PDF arşivini okunabilir sayfalara dönüştürüyor; her notun kendi bağlantısı, RSS akışı ve indirme akışı var.

Bunlara ek olarak `wrapped/` altında küçük bir yıl sonu uygulaması bulunuyor. X arşivini tarayıcıda açıp en çok beğenilen gönderiler, en çok paylaşılanlar, karşılıklı takipleşmeler ve benzeri özetleri çıkarıyor. Arşiv hiçbir sunucuya yüklenmiyor; işlem tamamen ziyaretçinin cihazında kalıyor ve paylaşım kartları da aynı cihazda üretiliyor.

## Neler Var?

- Makale, kategori, yazar ve portfolyo yönetimi.
- PDF not arşivi; okuma sayfası, kapak görseli ve sınırlı indirme.
- Trait'lere ayrılmış yönetim paneli (`/yonetim`) ve `viewer`, `editor`, `superadmin` rolleri.
- Sunucu tarafında görsel doğrulama, yeniden kodlama ve WebP dönüşümü.
- Türkçe/İngilizce adresler, canonical/hreflang etiketleri ve sitemap üretimi.
- Nonce tabanlı CSP, CSRF koruması, oturum sıkılaştırması ve giriş hız sınırı.
- LiteCaptcha ile not indirme doğrulaması.
- Çerezsiz, gizlilik dostu trafik ölçümü.

## Bu Depo Ne İçeriyor?

Bu depo, Fezadan'ın herkese açık kod aynası. Uygulamanın kendisi, ön yüzü, yönetim paneli, cron görevleri ve Wrapped uygulaması burada.

Kişisel portfolyo dosyaları, üretim sunucusunun yapılandırması, yayın anahtarları, veritabanı dökümleri, otomatik test paketi ve modül kurulumları bu depoda yer almıyor. Ekosistemdeki diğer uygulamalar da ayrı depolarda tutuluyor; bu depo onlar olmadan da ana siteyi çalıştırabilecek şekilde düzenlendi.

AnonymityCheck (tarayıcı gizlilik testi) ayrı bir proje: [shenfurkan/FezadanAnonymityCheck](https://github.com/shenfurkan/FezadanAnonymityCheck). Bu depoda modül olarak tutulmuyor.

## Gereksinimler

- PHP 8.2 (PDO/MySQL, mbstring, fileinfo, curl, gd, openssl, dom)
- MariaDB 10.3+ veya MySQL 5.7+
- Composer
- Node.js 20 ve npm (yalnızca Tailwind derlemesi için)
- Apache veya Nginx; document root `public_html/` olmalı
- Medya dosyaları için S3 uyumlu nesne depolama

## Kurulum

1. Depoyu klonlayın ve bağımlılıkları yükleyin:

   ```bash
   git clone https://github.com/shenfurkan/Fezadan.git
   cd Fezadan
   composer install
   npm install
   ```

2. Çevre değişkenlerini hazırlayın:

   ```bash
   cp .env.example .env
   ```

   `.env` içinde veritabanı bilgilerini, `APP_SECURITY_SALT` değerini ve nesne depolama ayarlarını doldurun. `APP_SECURITY_SALT` boş bırakılırsa uygulama `app/Config/.security_salt` dosyasını üretir; bu dosyayı commit etmeyin.

3. Şemayı oluşturun:

   ```bash
   php scripts/migrate-db.php
   ```

   Betik yalnızca eksik tablo ve kolonları ekler; mevcut veriyi silmez.

4. CSS'i derleyin:

   ```bash
   npm run build
   ```

5. Apache document root'unu `public_html/` yapın, `storage/` dizinini yazılabilir bırakın ve siteyi açın.

`/` isteği dil çerezine veya `Accept-Language` başlığına göre `/tr` ya da `/en` adresine yönlenir. Yönetim paneli `/yonetim` altındadır.

## Komutlar

| Komut | Açıklama |
|---|---|
| `npm run dev` | Tailwind CSS'i izleme modunda derler. |
| `npm run build` | Tailwind CSS'i üretim için küçültür. |
| `php scripts/migrate-db.php` | Eksik tablo ve kolonları ekler. |
| `php cron/generate-sitemap.php --force` | Sitemap dosyalarını yeniden üretir. |
| `php cron/publish-scheduled.php` | Zamanlanmış içerikleri yayınlar. |
| `php cron/backup-db.php` | Veritabanı yedeğini nesne depolamaya yükler. |

## Dizin Yapısı

- `app/Config/` — yapılandırma ve `.env` okuyucu.
- `app/Controllers/` — HTTP denetleyicileri; yönetim paneli `Admin/` trait'lerine ayrılmıştır.
- `app/Core/` — router, PDO, oturum, CSRF, yükleme ve hata yönetimi.
- `app/Services/` — medya depolama, IndexNow, e-posta daveti ve içerik sorguları.
- `app/Views/` — ön yüz ve yönetim şablonları.
- `public_html/` — Apache document root; giriş noktası `index.php`.
- `cron/` — CLI görevleri.
- `wrapped/` — tarayıcıda çalışan X arşivi özeti ve paylaşım kartları.
- `documents/` — mimari, güvenlik ve bakım kılavuzları.
- `scripts/migrate-db.php` — şema güncelleme betiği.

## Güvenlik Notları

- Yönetim paneli `/admin`, `/panel` ve `/dashboard` adreslerinde bilerek 404 döner.
- Tüm mutatif yönetim istekleri `requirePost()` ve CSRF doğrulamasından geçer.
- Her istekte yönetici kaydı yeniden okunur; silinen hesap veya değişen şifre oturumu sonlandırır.
- Şifre ve passkey girişinde oturum kimliği yenilenir.
- Hassas dosyalar (`app/`, `vendor/`, `.env`) document root dışındadır.
- Bu depoda örnek veya gerçek yönetici hesabı bulunmaz.
- Güvenlik açığını herkese açık issue olarak açmayın; `info@fezadan.org` adresine yazın veya [security.txt](public_html/.well-known/security.txt) dosyasındaki kanalı kullanın.

## Lisans

Bu proje **GNU General Public License v3.0 (GPL-3.0)** altında yayınlanmıştır. Ayrı depolarda tutulan AnonymityCheck de GPL-3.0 lisansına sahiptir.
