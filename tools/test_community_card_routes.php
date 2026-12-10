<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__);
define('BASE_PATH', '/test');
require_once $root . '/modules/community_cards.php';
require_once $root . '/src/Router.php';

function generate_slug($text): string {
    $trans = strtolower(iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', trim((string)$text)));
    return trim(preg_replace('/[^a-z0-9]+/', '-', $trans), '-');
}

function route_check(bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
    echo "PASS: $message\n";
}

route_check(community_cards_url() === '/test/topluluk-kartlari', 'Card index URL is Turkish and clean');
route_check(community_cards_url('film-ankara') === '/test/topluluk-kartlari/film-ankara', 'Group card URL uses its slug');
route_check(community_card_slug('Çalışma: A/B') === 'calisma-a-b', 'Card titles are converted to readable URL slugs');
route_check(community_cards_url('film-ankara', 'Dune') === '/test/topluluk-kartlari/film-ankara/dune', 'Card detail URL uses its title slug');
route_check(community_card_image_url(42) === '/test/topluluk-kartlari/gorsel/42', 'Card image URL uses a Turkish route');

$router = new \App\Router();
require $root . '/src/routes.php';
$cases = [
    '/topluluk-kartlari' => ['community_cards.php', []],
    '/topluluk-kartlari/film-ankara' => ['community_cards.php', ['group_slug' => 'film-ankara']],
    '/topluluk-kartlari/film-ankara/dune' => ['community_cards.php', ['group_slug' => 'film-ankara', 'card_slug' => 'dune']],
    '/topluluk-kartlari/film-ankara/42' => ['community_cards.php', ['group_slug' => 'film-ankara', 'card_slug' => '42']],
    '/topluluk-kartlari/gorsel/42' => ['community_card_image.php', ['id' => '42']],
];
foreach ($cases as $uri => [$handler, $params]) {
    $_SERVER['REQUEST_URI'] = $uri;
    $match = $router->resolve($root);
    route_check(
        $match['action'] === 'require'
            && $match['file'] === $root . '/' . $handler
            && $match['params'] === $params,
        $uri . ' resolves to the expected handler and parameters'
    );
}
