<?php
/**
 * Application route definitions.
 *
 * This file maps ALL clean URLs to their PHP handlers,
 * replacing the Apache .htaccess rewrite rules with PHP routing.
 *
 * @var \App\Router $router
 */
// Guard in case this file is loaded without an existing router (legacy access path)
if (!isset($router) || !($router instanceof \App\Router)) {
    $router = new \App\Router();
}
// ══════════════════════════════════════════════════════════════
// 301 REDIRECTS — legacy .php URLs → clean Turkish URLs
// ══════════════════════════════════════════════════════════════
$router->redirect('/login.php', '/giris');
$router->redirect('/register.php', '/kayit');
$router->redirect('/logout.php', '/cikis');
$router->redirect('/privacy.php', '/gizlilik');
$router->redirect('/kvkk.php', '/kvkk/');
$router->redirect('/cookie-policy.php', '/cerezler');
$router->redirect('/kurallar', '/kurallar-sartlar');
$router->redirect('/profil/password_change.php', '/profil/sifre-degistir');
$router->redirect('/sifirla', '/sifremi-unuttum');
$router->redirect('/forgot_password.php', '/sifremi-unuttum');
$router->redirect('/poll.php', '/anket/olustur');

// ══════════════════════════════════════════════════════════════
// STATIC ROUTES — exact path → PHP file
// ══════════════════════════════════════════════════════════════
$router->map('/', 'index.php');
$router->redirect('/anasayfa', '/akis');
$router->redirect('/anasayfa/', '/akis');
$router->map('/anasayfa', 'index.php');
$router->map('/akis', 'index.php');
$router->map('/akis/kuyruk', 'index.php');
$router->map('/landing', 'landing.php');
$router->map('/landing.php', 'landing.php');
$router->map('/accessibility.php', 'accessibility.php');
$router->map('/captcha_audio.php', 'captcha_audio.php');
$router->map('/giris', 'login.php');
$router->map('/kayit', 'register.php');
$router->map('/cikis', 'logout.php');
$router->map('/topluluklar', 'groups.php');
$router->map('/topluluk-kartlari', 'community_cards.php');
$router->pattern('#^/topluluk-kartlari/gorsel/([0-9]+)/?$#', 'community_card_image.php', [1 => 'id']);
$router->pattern('#^/topluluk-kartlari/([a-z0-9_-]+)/([a-z0-9_-]+)/?$#i', 'community_cards.php', [1 => 'group_slug', 2 => 'card_slug']);
$router->pattern('#^/topluluk-kartlari/([a-z0-9_-]+)/?$#i', 'community_cards.php', [1 => 'group_slug']);
$router->map('/etkinlikler', 'events.php');
$router->map('/ara', 'search.php');
$router->pattern('#^/ara/kullanici/([^/]+)/(gonderiler|anketler|gunlukler)(?:/sayfa/([1-9][0-9]*))?$#', 'search.php', [1 => 'username', 2 => 'user_content_slug', 3 => 'page']);
$router->map('/kurallar-sartlar', 'rules.php');
$router->redirect('/kurallar-sartlar/', '/kurallar-sartlar');
$router->map('/gizlilik', 'privacy.php');
$router->redirect('/gizlilik/', '/gizlilik');
$router->map('/kvkk', 'kvkk.php');
$router->map('/kvkk/', 'kvkk/index.php');
$router->map('/cerezler', 'cookie-policy.php');
$router->redirect('/cerezler/', '/cerezler');
$router->map('/javascript-kullanmiyoruz', 'nojs.php');
$router->redirect('/nojs.php', '/javascript-kullanmiyoruz');
$router->map('/guvenlik-merkezi', 'security.php');
$router->redirect('/security.php', '/guvenlik-merkezi');
$router->map('/premium', 'premium.php');
$router->map('/davet-et', 'invite.php');
$router->map('/favoriler', 'favorites.php');
$router->map('/tas-kagit-makas', 'rock_paper_scissors_test.php');
$router->map('/turkce-nlp-demo', 'turkce-nlp-demo/index.php');
$router->map('/turkce-nlp-demo/', 'turkce-nlp-demo/index.php');
$router->map('/admin/bulk_optin_mail.php', 'admin/announcements.php');
$router->map('/admin/bulk-optin-mail', 'admin/announcements.php');
$router->map('/bulk-optout', 'index.php');
$router->pattern('#^/bulk-optout/([A-Fa-f0-9]{64})$#', 'index.php', [1 => 'token']);
$router->map('/sifremi-unuttum', 'forgot_password.php');
$router->map('/profil/duzenle', 'profile_edit.php');
$router->pattern('#^/profil/duzenle/tab/(profil|bildirimler|premium|hesap)$#', 'profile_edit.php', [1 => 'settings_tab_slug']);
$router->map('/dogum-gunu', 'set_birthday.php');
$router->redirect('/dogumgunu', '/dogum-gunu'); // legacy spelling, redirect to canonical
$router->map('/profil/sifre-degistir', 'password_change.php');
$router->map('/sifre', 'password_change.php');
$router->map('/anket/olustur', 'poll.php');
$router->map('/tahlil/olustur', 'test_advanced_poll.php');
$router->map('/gunluk/olustur', 'article_edit.php');
$router->map('/onerilenler', 'suggestions.php');
$router->redirect('/suggestions.php', '/onerilenler');

// RSS / Atom / Robots / Sitemap
$router->map('/rss.xml', 'rss.php');
$router->map('/atom.xml', 'atom.php');
$router->map('/robots.txt', 'robots.php');
$router->map('/sitemap.xml', 'sitemap.php');
$router->map('/health', 'health.php');

// ══════════════════════════════════════════════════════════════
// PATTERN ROUTES — regex path → PHP file + $_GET params
// ══════════════════════════════════════════════════════════════

// Registration with invite token: /kayit/{token}
$router->pattern('#^/kayit/([^/]+)$#', 'register.php', [1 => 'invite']);

// Password reset: /sifremi-unuttum/{64-char-hex-token}
$router->pattern('#^/sifremi-unuttum/([A-Fa-f0-9]{64})$#', 'forgot_password.php', [1 => 'token']);

// Notifications with sub-path: /bildirimler, /bildirimler/mention, etc.
$router->pattern('#^/bildirimler(?:/.*)?$#', 'notification.php', []);

// Reply compatibility: old legacy /reply.php and clean /reply/{post}/{parent}
$router->map('/reply.php', 'reply.php');
$router->pattern('#^/reply/([0-9]+)/([0-9]+)/?$#', 'reply.php', [1 => 'post_id', 2 => 'parent_id']);
$router->pattern('#^/reply/([0-9]+)/?$#', 'reply.php', [1 => 'post_id']);

// Announcements: /duyuru/{slug}
$router->pattern('#^/duyuru/([a-zA-Z0-9_-]+)/?$#', 'announcement.php', [1 => 'slug']);

// Posts: /post/{id}, /post/{id}/edit, /post/{id}/karsilastirma[/...]
$router->pattern('#^/post/([0-9]+)/karsilastirma/(history|gecmis|latest|son-duzenleme|[0-9]+)$#', 'post.php', [1 => 'id', 2 => 'compare']);
$router->pattern('#^/post/([0-9]+)/karsilastirma(?:/(?:latest|son-duzenleme))?$#', 'post.php', [1 => 'id', 2 => 'compare']);
$router->pattern('#^/([^/]+)/p/([0-9]+)/karsilastirma/(history|gecmis|latest|son-duzenleme|[0-9]+)$#', 'post.php', [1 => 'username', 2 => 'id', 3 => 'compare']);
$router->pattern('#^/([^/]+)/p/([0-9]+)/karsilastirma(?:/(?:latest|son-duzenleme))?$#', 'post.php', [1 => 'username', 2 => 'id', 3 => 'compare']);
$router->pattern('#^/post/([0-9]+)/alinti/?$#', 'quote_post.php', [1 => 'id']);
$router->pattern('#^/post/([0-9]+)/edit$#', 'edit_post.php', [1 => 'id']);
$router->pattern('#^/duzenle/([0-9]+)/?$#', 'edit_post.php', [1 => 'id']);
$router->pattern('#^/post/([0-9]+)$#', 'post.php', [1 => 'id']);
$router->pattern('#^/p/([0-9]+)/?$#', 'post.php', [1 => 'id']);

// Reply: /reply/{post_id}/{parent_id}
$router->pattern('#^/reply/([0-9]+)/([0-9]+)/?$#', 'reply.php', [1 => 'post_id', 2 => 'parent_id']);

// Groups: /g/{slug} and /t/{slug} (legacy alias)
$router->pattern('#^/(?:g|t)/([^/]+)/uyeler/?$#', 'group_members.php', [1 => 'slug']);
$router->pattern('#^/(?:g|t)/([^/]+)/duzenle/?$#', 'group_edit.php', [1 => 'slug']);
$router->pattern('#^/(?:g|t)/([^/]+)/invite/([^/]+)/?$#', 'group_invite.php', [1 => 'slug', 2 => 'token']);
$router->pattern('#^/(?:g|t)/([^/]+)/invite/?$#', 'group_invite.php', [1 => 'slug']);
$router->pattern('#^/(?:g|t)/([^/]+)/post/([0-9]+)/karsilastirma(?:/.*)?$#', 'group_post.php', [1 => 'slug', 2 => 'id']);
$router->pattern('#^/(?:g|t)/([^/]+)/post/([0-9]+)/edit/?$#', 'group_post_edit.php', [1 => 'slug', 2 => 'id']);
$router->pattern('#^/(?:g|t)/([^/]+)/post/([0-9]+)/sil/?$#', 'group_post_delete_confirm.php', [1 => 'slug', 2 => 'id']);
$router->pattern('#^/(?:g|t)/([^/]+)/post/([0-9]+)/?$#', 'group_post.php', [1 => 'slug', 2 => 'id']);
$router->pattern('#^/(?:g|t)/([^/]+)/rss\.xml$#', 'group_rss.php', [1 => 'slug']);
$router->pattern('#^/(?:g|t)/([^/]+)/?$#', 'group.php', [1 => 'slug']);
// User-specific post compare URLs: /{username}/p/{id}/karsilastirma/... 
$router->pattern('#^/([^/]+)/p/([0-9]+)/karsilastirma/(history|gecmis|latest|son-duzenleme|[0-9]+)$#', 'post.php', [1 => 'username', 2 => 'id', 3 => 'compare']);
$router->pattern('#^/([^/]+)/p/([0-9]+)/karsilastirma(?:/(?:latest|son-duzenleme))?$#', 'post.php', [1 => 'username', 2 => 'id', 3 => 'compare']);

// User-specific post URL: /{username}/p/{id}.
$router->pattern('#^/([^/]+)/p/([0-9]+)/?$#', 'post.php', [1 => 'username', 2 => 'id']);
// Events: /etkinlik/{slug}/{id} (view); /katilimcilar/{slug}/{id} (attendees)
$router->pattern('#^/etkinlik/([a-zA-Z0-9_-]+)/([0-9]+)/?$#', 'event_view.php', [1 => 'slug', 2 => 'id']);
$router->pattern('#^/event_view\.php$#', 'event_view.php', []);
$router->pattern('#^/katilimcilar/([a-zA-Z0-9_-]+)/([0-9]+)/?$#', 'event_attendees.php', [1 => 'slug', 2 => 'id']);
$router->pattern('#^/event_attendees\.php$#', 'event_attendees.php', []);

// Polls: /anket/olustur (create), /anket/duzenle/{id} (edit), /anket/{slug}/{id} (view)
$router->pattern('#^/anket/duzenle/([0-9]+)/?$#', 'poll.php', [1 => 'edit']);
$router->pattern('#^/anket/([a-zA-Z0-9_-]+)/([0-9]+)/?$#', 'poll_view.php', [1 => 'slug', 2 => 'id']);

// Tests/Tahlil: /tahlil/duzenle/{id}, /tahlil/{slug}/{id}, /tahlil/{slug}/{id}/sonuc
$router->pattern('#^/tahlil/duzenle/([0-9]+)/?$#', 'test_advanced_poll.php', [1 => 'edit']);
$router->pattern('#^/tahlil/([a-zA-Z0-9_-]+)/([0-9]+)/sonuc/?$#', 'test_result_view.php', [1 => 'slug', 2 => 'id']);
$router->pattern('#^/tahlil/([a-zA-Z0-9_-]+)/([0-9]+)/?$#', 'test_view.php', [1 => 'slug', 2 => 'id']);

// Günlük: /gunluk/olustur, /gunluk/duzenle/{id}, /gunluk/{slug}/{id}
$router->pattern('#^/gunluk/duzenle/([0-9]+)/?$#', 'article_edit.php', [1 => 'edit']);
$router->pattern('#^/gunluk/([a-zA-Z0-9_-]+)/([0-9]+)/?$#', 'article_view.php', [1 => 'slug', 2 => 'id']);

// Per-user RSS: /user/{username}/rss.xml or /{username}/rss.xml
$router->pattern('#^/user/([^/]+)/rss\.xml$#', 'user_rss.php', [1 => 'username']);
$router->pattern('#^/([^/]+)/rss\.xml$#', 'user_rss.php', [1 => 'username']);

// Photos: /foto/{id} (view), /fotograf-yukle (upload form), /fotograf/{username} (gallery)
// Must be registered BEFORE the generic /{username}/{id} pattern to avoid conflict.
$router->pattern('#^/social-images/(social-v[12])/([1-9][0-9]*)\.jpg$#', 'photo_img.php', [1 => 'preview', 2 => 'id']);
$router->pattern('#^/foto/([0-9]+)/?$#', 'photo_view.php', [1 => 'id']);
$router->map('/fotograf-yukle', 'photo_upload.php');
$router->pattern('#^/fotograf/([^/]+)/?$#', 'photos.php', [1 => 'username']);

// Username-scoped routes: /{user}/{post_id}, /{user}/kuyruktaki, /{user}/kuyrukta
$router->pattern('#^/([^/]+)/([0-9]+)/?$#', 'post.php', [1 => 'username', 2 => 'id']);
$router->pattern('#^/([^/]+)/kuyruktaki$#', 'followers.php', [1 => 'username']);
$router->pattern('#^/([^/]+)/kuyrukta$#', 'following.php', [1 => 'username']);

// ══════════════════════════════════════════════════════════════
// FALLBACK — profile slug or catch-all
// ══════════════════════════════════════════════════════════════
// NOTE: The fallback callback runs inside a closure scope, which means
// variables set by required files (e.g. $LANG from lang.php) are NOT
// visible to functions that use "global $var". To avoid this scope issue,
// profile resolution logic sets $_GET params and requires profile.php
// after ensuring the global scope bindings work correctly.
$router->fallback(function (string $path, string $basePath) {
    // Reserved directory prefixes — should never match as profile
    $reserved = ['admin', 'api', 'assets', 'includes', 'lang', 'migrations',
                 'docs', 'templates', 'tests', 'QA', 'src', 'modules', 'vendor',
                 'webhook', 'binder', 'tools', 'logs', 'sitemap_cache', 'tmp', 'social-images'];
    $firstSegment = explode('/', ltrim($path, '/'))[0] ?? '';
    if (in_array(strtolower($firstSegment), $reserved, true)) {
        http_response_code(404);
        echo '404 Not Found';
        return;
    }

    // Clean slug profile: /username-slug
    if (preg_match('#^/([a-z0-9]+(?:-[a-z0-9]+)*)$#i', $path, $m)) {
        $_GET['slug'] = $m[1];
        require $basePath . '/profile.php';
        return;
    }

    // Non-ASCII / encoded username (legacy support)
    if (preg_match('#^/([^/]+)$#', $path, $m)) {
        $_GET['username'] = $m[1];
        require $basePath . '/profile.php';
        return;
    }

    // True 404
    http_response_code(404);
    echo '404 Not Found';
});