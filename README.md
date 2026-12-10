# Mevzuat Raporu

**Reklam, takip mekanizmaları ve veri madenciliği barındırmayan saf bir sosyal deneyimi. HTTPS protokolü ile verilerinizi güvence altına alırken, kullanıcıları izlemeyen yapısıyla gizliliğe önem veren yapısı vardır.**

Paylaşım, gruplar, etkinlikler, takip sistemi ve bildirimlerle güncellenen bir platformdur.

[![PHP](https://img.shields.io/badge/PHP-7.4%2B-777BB4?logo=php&logoColor=white)](https://www.php.net/)
[![MySQL](https://img.shields.io/badge/MySQL%20%2F%20MariaDB-uyumlu-4479A1?logo=mysql&logoColor=white)](https://www.mysql.com/)
[![Lisans](https://img.shields.io/badge/Lisans-MIT-green.svg)](LICENSE)
[![Canlı](https://img.shields.io/badge/Canlı-mevzuatraporu.com-0B6E4F)](https://www.mevzuatraporu.com)

---

## Neden Mevzuat Raporu?

- **Hızlı ve sade** — Sayfalar sunucuda üretilir, ilk yükleme hafiftir.
- **Topluluk odaklı** — Gönderi, yanıt, beğeni, favori ve takip akışları hazır.
- **Gruplar & etkinlikler** — İlgi grubu ve etkinlik yönetimi tek platformda.
- **Yönetim paneli** — Kullanıcı onayı, raporlar, premium, rozetler ve denetim araçları.
- **KVKK bilinci** — Gizlilik, çerez ve veri talebi akışları için temel sayfalar mevcut.
- **Genişletilebilir** — `modules/` altında tercihi özellikler; çekirdek kod sade kalır.

---

## Öne çıkan özellikler

| Alan | Neler var? |
|------|------------|
| **Sosyal** | Gönderiler, yanıtlar, beğeniler, favoriler, takipçi / takip edilen |
| **Gruplar** | Grup oluşturma, üyelik, grup gönderileri ve yorumlar |
| **Etkinlikler** | Etkinlik sayfaları, katılım, güncelleme ve yorumlar |
| **İçerik** | Anketler, fotoğraflar, arama, RSS / Atom |
| **Hesap** | Kayıt, e-posta doğrulama, şifre sıfırlama, profil düzenleme |
| **Premium** | Abonelik / ödeme iskeleti (Stripe & IAP uçları) | (Devreye Alım Aşaması)
| **Yönetim** | Admin paneli, rapor çözümleme, IP engeli, rozet ve rol yönetimi |
| **Güvenlik** | Captcha, oturum koruması, gizli anahtarlar ortam değişkenleriyle |

---

## Teknoloji yığını

- **Dil:** PHP 7.4+
- **Veritabanı:** MySQL / MariaDB
- **Sunucu:** Apache (üretim) veya Nginx + PHP-FPM
- **Önyüz:** Sunucu taraflı HTML + hafif CSS / JS
- **Yapı:** `includes/`, `api/`, `modules/`, `src/`, `templates/`, `assets/`

---

## Depo yapısı

```text
.
├── admin/           # Yönetim paneli
├── api/             # HTTP API uçları
├── assets/          # CSS, ikon ve görseller
├── includes/        # Yapılandırma, oturum, yardımcılar
├── modules/         # Opsiyonel / siteye özel eklentiler
├── src/             # Yönlendirme ve servis katmanı
├── templates/       # HTML parçaları
├── webhook/         # Stripe / mağaza bildirim uçları
├── .env.example     # Ortam değişkeni şablonu
├── index.php        # Giriş noktası
└── README.md
```

> Not: Üretimde web kökünü bu depo köküne (veya kopyaladığınız uygulama dizinine) yönlendirin.

---

## Docker ile yerel geliştirme

Docker Engine ve Compose eklentisi gerekir. Bu kurulum yalnızca yerel geliştirme
içindir; canlı sunucuya, canlı ortama veya üretim veritabanına bağlamayın.

1. Yerel yapılandırmayı oluşturun:

   ```bash
   cp .env.docker.example .env.docker
   ```

   `.env.docker` içinde `DB_PASS` ve üç anahtar için ayrı rastgele değerler
   oluşturun. `DB_PASS` ve `URL_SESSION_SECRET` için `openssl rand -hex 32`;
   `APP_ENC_KEY` ve `APP_SIGN_KEY` için ayrı ayrı `openssl rand -base64 32`
   kullanabilirsiniz. `DB_HOST=db` ve `SITE_URL=http://localhost:8080` kalmalıdır.
   Bu dosya gizlidir ve Git'e eklenmemelidir.
2. Başlatın:

   ```bash
   docker compose --env-file .env.docker up --build -d
   ```

   [http://localhost:8080](http://localhost:8080) adresini açın.
   `curl http://localhost:8080/health.php` başarılı veritabanı bağlantısında
   `GOOD` döndürmelidir.
3. Günlükler için `docker compose --env-file .env.docker logs`; durdurmak için
   `docker compose --env-file .env.docker down` kullanın. Kod değişiklikleri
   imaja kopyalanır; yeniden uygulamak için ikinci adımdaki komutu çalıştırın.

MariaDB, `database_schema.sql` dosyasını **yalnızca yeni bir veri biriminin ilk
başlatılmasında** içe aktarır. Başlatma başarısızsa günlükleri inceleyin; mevcut
bir veritabanı birimine şema veya değiştirilmiş veritabanı kimlik bilgileri
otomatik olarak yeniden uygulanmaz. Veritabanı,
yüklemeler ve `tmp/` ayrı kalıcı Docker birimlerinde tutulur; `down` bunları
silmez. Birimleri silmek verileri kalıcı olarak siler. Başlangıç şeması kayıt,
rol veya yönetici hesabı içermez; tüm özellikler boş veritabanında doğrulanmış
değildir.

E-posta varsayılan olarak kapalıdır. Bu imaj PHPMailer/Stripe SDK, Java/Zemberek,
ClamAV veya espeak-ng içermez; bunlara bağlı e-posta, ödeme, dil araçları,
virüs taraması gerektiren yüklemeler ve sesli CAPTCHA gibi özellikler ayrıca
kurulum gerektirir. İmaj üretim dağıtımı, HTTPS, arka plan işleri veya yedekleme
için yapılandırılmamıştır.

---

## Hızlı başlangıç

### Community cards and Defters

Apply `migrations/0018_community_cards.sql` and `migrations/0020_community_card_stream_links.sql`, then run `php tools/migrate_defters.php --apply`, `php tools/migrate_card_moderation.php --apply`, and `php tools/migrate_defter_rewards.php --apply` before setting `COMMUNITY_CARDS_ENABLED=1`.

Admins manage collections and completion gifts at `/admin/defters.php`, and review cards at `/admin/community_cards.php`. Rejected cards are hidden; authors can correct and resubmit them. Completion gifts are assigned once per user and collection, with unfilled rewards waiting for available codes.

Run `php tools/test_defters.php`, `php tools/test_defter_rewards.php`, and `php tools/test_card_moderation.php` for the database-backed feature checks.

### 1) Depoyu alın

```bash
git clone https://github.com/lelacag/Mevzuat-Raporu.git
cd Mevzuat-Raporu
```

### 2) Ortam dosyasını hazırlayın

```bash
cp .env.example .env
```

`.env` içinde en azından şunları doldurun:

- `DB_HOST`, `DB_NAME`, `DB_USER`, `DB_PASS`
- `SITE_URL` (ör. `http://localhost` veya canlı alan adınız)
- Gizli anahtarlar: `URL_SESSION_SECRET`, `APP_ENC_KEY`, `APP_SIGN_KEY`

### 3) Veritabanı

1. MariaDB'de yeni ve boş bir veritabanı oluşturun ve şemayı içe aktarın:

   ```bash
   mysql -u root -p -e "CREATE DATABASE mevzuat_dev CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
   mysql -u root -p mevzuat_dev < database_schema.sql
   ```

   Bağlantı için `.env` içindeki `DB_NAME`, `DB_USER` ve `DB_PASS` değerlerini
   kendi geliştirme veritabanınıza göre ayarlayın.
2. [`database_schema.sql`](database_schema.sql), 9 Aralık 2026 tarihli MariaDB
   10.5 canlı şemasının yalnızca tablo yapısı anlık görüntüsüdür. Veri, yönetici
   hesabı, roller veya diğer başlangıç kayıtları içermez; uygulamanın tüm
   özelliklerinin boş veritabanında çalıştığı henüz doğrulanmamıştır. Mevcut bir
   veritabanına veya üretime içe aktarmayın.
3. Anlık görüntü mevcut şema değişikliklerini zaten içerir; geçiş geçmişi
   tutulmadığından [`migrations/`](migrations/) dosyalarını otomatik olarak
   tekrar çalıştırmayın. Daha sonraki geçişleri uygulamadan önce şemayla
   karşılaştırın. Davet modülünün `invite_settings` tablosu anlık görüntüde
   yoktur; modülün [kurulum talimatlarına](modules/invites/README.md) bakın.
4. PHP-FPM / Apache-Nginx vhost’unun proje kökünü gösterdiğinden emin olun.

### 4) Bağımlılıklar

`vendor/` bu depoda bilerek yok sayılır. Ortamınıza göre Composer veya mevcut PHP kütüphanelerinizi kurun (ör. PHPMailer, Stripe SDK).

### 5) Çalıştırın

Belge kökü = depo kökü olacak şekilde sanal host tanımlayın, ardından tarayıcıdan `SITE_URL` adresine gidin.

---

## Yapılandırma ipuçları

| Anahtar | Açıklama |
|---------|----------|
| `APP_ENV` | `development` / üretim ortamı ayrımı |
| `USE_CLEAN_URLS` | Temiz URL kullanımı (`1` önerilir) |
| `COMMUNITY_CARDS_ENABLED` | Topluluk kartlarını etkinleştirir (`1`); varsayılan olarak kapalıdır |
| `MAIL_ENABLED` | SMTP ile e-posta gönderimi |
| `IAP_TEST_MODE` | Mağaza / abonelik test modu |

**Gizli bilgileri asla commit etmeyin.** `.env`, `.htaccess` ve gerçek anahtarlar `.gitignore` ile dışarıda bırakılır.

### Topluluk kartları

Kartlar isteğe bağlıdır. Etkinleştirmeden önce topluluk kartı tablolarının bulunduğunu ve ClamAV (`clamdscan` veya `clamscan`) ile GD'nin çalıştığını doğrulayın. `database_schema.sql` bu tabloları içerir; daha eski veritabanları için `migrations/0018_community_cards.sql` geçişini kontrol edin. Ardından ortamda `COMMUNITY_CARDS_ENABLED=1` ayarlayın. Önce ayrı bir test ortamında deneyin; geçiş ve ortam ayarı otomatik uygulanmaz.

Topluluk yöneticisi ayarlardan Film/Dizi, Mekân, Otomobil, Ürün, Kitap veya Sporcu kartlarını etkinleştirip türünü seçer. Sporcu kartlarında spor dalı ve isteğe bağlı takım bilgisi bulunur. Fotoğraflar JPEG veya PNG ve en fazla 2 MB olabilir; kalıcı olarak kaydedilmeden önce ve yeniden kodlama sonrasında ClamAV ile taranır. Tarama başarısız olursa fotoğraf kaydedilmez. Fotoğraflar veritabanında saklanır ve topluluk erişim kurallarıyla sunulur. Özelliği kapatmak mevcut kart verilerini silmez.

Yeni puanlar 0–5 arasında tam sayıdır; 0 da ortalamaya katılır. Daha önce verilmiş yarım puanlar korunur ve ortalamada kullanılır. Ortalama bir ondalık basamakla gösterilir; çekiç simgeleri en yakın tam sayıya yuvarlanır.

#### Film ve dizi izleme bağlantıları

`migrations/0020_community_card_stream_links.sql` geçişini uygulayın; yeni
veritabanı şeması tabloyu zaten içerir. Site yöneticileri film/dizi kartında
Türkiye için platformu listeden seçerek ve HTTP(S) izleme bağlantısını elle
girerek ekleyebilir veya silebilir. Listede bulunmayan platformlar için
“Diğer” seçilir. Bağlantılar otomatik güncellenmez; yöneticiler doğruluğunu kontrol
etmelidir. Özel topluluk kartlarının bağlantıları aynı erişim kurallarına uyar.

Kart başlıklarından aranabilir mevzuat etiketleri türetilir: `Sneakers` → `#sneakers`, `The Shawshank Redemption` → `#the_shawshank_redemption`, `Çılgın Türkler` → `#cilgin_turkler`. Boşluklar ve noktalama alt çizgiye çevrilir; etiket en fazla 100 karakterdir. Aynı etiketli kartlar birlikte bulunur; kart kimlikleri ve toplulukları ayrı kalır. Kart başlığı değiştirilirse etiketi de değişir.

Paylaşılan veya puanlanan kartlar metin ve etiket aramalarında, bağlı gönderileriyle birlikte görünür. Kartlı gönderiler ve kullanıcı başına güncel puan kaydı mevzuat etkinliği sayılır; tekrar puanlama ek kayıt oluşturmaz ve otomatik gönderi paylaşılmaz. Mevcut veriler de okunur; ek geçiş veya veri doldurma gerekmez. Genel revaç sıralaması son 30 günlük herkese açık etkinliği kullanır. Özel topluluk kartları yalnızca üyelerine ve yöneticilere aramada açılır; genel mevzuat listelerine sızmaz.

---

## Geliştirme önerileri

- Yeni özellikleri mümkünse `modules/` altına koyun; kaldırmak kolay olsun.
- Commit öncesi sözdizimi kontrolü: `find . -name '*.php' -not -path './vendor/*' -print0 | xargs -0 -n1 php -l`
- Admin ve API değişikliklerinde CSRF / yetki kontrollerini koruyun.
- Canlıya almadan önce staging’de duman testi yapın.

---

## Sürüm notları (özet)

### [v1.06](https://github.com/lelacag/Mevzuat-Raporu/tree/v1.06) — 8 Aralık 2026

- Gönderi yeniden paylaşımı, emoji tepkileri ve etkinlik beğenileri.
- Etkinlik konumu ve tekrarı, profil temaları ve logo süslemeleri.
- Beş Harf ve Taş Kağıt Makas oyunları, davetler ve ilgili veritabanı geçişleri.
- Erişilebilirlik, arayüz ve Türkçe NLP iyileştirmeleri; yeni regresyon testleri.
- Sunucuya özgü geçici dosyalar, kullanıcı verileri ve günlükler yayınlanan anlık görüntüye dahil edilmedi.

### [v1.05](https://github.com/lelacag/Mevzuat-Raporu/tree/v1.05) — 1 Aralık 2026

- Ekim–Aralık dönemindeki uygulama değişikliklerinin anlık görüntüsü.
- Makaleler, gömülü içerik, bahsetmeler ve grup gönderisi e-postaları.
- Tahlil sonuçları, taslaklar, görsel paylaşımı ve davet e-postalarında güncellemeler.
- Profil akışı ve ayarları, erişilebilirlik, görseller ve önbellekleme iyileştirmeleri.
- Çevrimiçi kullanıcı göstergesi, grup e-postaları ve bahsetmeler için veritabanı geçişleri.

### [v1.04](https://github.com/lelacag/Mevzuat-Raporu/tree/v1.04) — 2 Eylül 2026

- Sunucu uygulama anlık görüntüsü depo geçmişine eklendi ve dosyalar depo köküne taşındı.
- Türkçe README ve `.gitignore` yolları güncellendi.
- Önceki mimari, CSRF, güvenlik, performans ve operasyon iyileştirmeleri korundu.

### [v1.01](https://github.com/lelacag/Mevzuat-Raporu/tree/v1.01) — 30 Mart 2026

- Kalıcı sistem kullanıcısı ve otomatik karşılama / bildirim tetikleyicileri.
- Kullanıcı onay akışında sistem mesajları.

Sürümler yukarıda yayın tarihine göre sıralanmıştır. `v1.05` ve `v1.06`, ortak bir `main` noktasından oluşturulmuş ayrı anlık görüntülerdir; `v1.05` commit'i `v1.06` geçmişinin doğrudan parçası değildir. Her etiket, o sürüme kadar olan sürüm notlarını içerir.

---

## Katkı

1. Fork / branch açın (`feature/...` veya `fix/...`)
2. Değişikliklerinizi net commit mesajlarıyla ekleyin
3. PR açın ve neyi neden değiştirdiğinizi kısaca yazın

Hata bildirimi ve fikirler için GitHub Issues kullanabilirsiniz.

---

## Lisans

Bu proje [MIT License](LICENSE) ile sunulur.  
Telif: © 2026 Çağlar Araz

---

## İletişim

- **Canlı site:** [www.mevzuatraporu.com](https://www.mevzuatraporu.com)
- **Depo:** [github.com/lelacag/Mevzuat-Raporu](https://github.com/lelacag/Mevzuat-Raporu)
- **Destek e-posta:** admin@mevzuatraporu.com

---

<p align="center">
  <b>Mevzuatı takip et, topluluğa katıl, gündemi birlikte raporla.</b><br/>
  <sub>Mevzuat Raporu ile daha şeffaf bir dijital kamu alanı.</sub>
</p>
