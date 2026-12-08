<?php
/** CLI-only image-card regression tests; no database or session is opened. */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../modules/social_images.php';

function check_social_image(bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
    echo 'PASS: ' . $message . "\n";
}

$path = tempnam(sys_get_temp_dir(), 'social-image-');
if ($path === false) {
    throw new RuntimeException('Could not create image fixture');
}

try {
    foreach ([
        ['jpeg', 4160, 2340],
        ['png', 300, 900],
        ['png', 64, 64],
        ['jpeg', 1800, 300],
        ['tiff', 1600, 900],
    ] as [$format, $width, $height]) {
        $fixture = new Imagick();
        $fixture->newImage($width, $height, new ImagickPixel('red'));
        $fixture->setImageFormat($format);
        $fixture->writeImage($path);
        $fixture->clear();
        $original = hash_file('sha256', $path);
        $data = render_social_image($path);
        $size = getimagesizefromstring($data);
        check_social_image(
            $size !== false && $size[0] === 1200 && $size[1] === 630 && $size['mime'] === 'image/jpeg',
            "$format {$width}x{$height}: 1200x630 JPEG"
        );
        check_social_image(strlen($data) < 5 * 1024 * 1024, "$format: smaller than 5 MB");
        check_social_image(hash_file('sha256', $path) === $original, "$format: original unchanged");
        $preview = new Imagick();
        $preview->readImageBlob($data);
        $center = $preview->getImagePixelColor(600, 315)->getColor();
        check_social_image($center['r'] > 240 && $center['g'] < 10, "$format: photo remains visible");
        foreach ([[0, 0], [1199, 0], [0, 629], [1199, 629]] as [$x, $y]) {
            $edge = $preview->getImagePixelColor($x, $y)->getColor();
            check_social_image(
                $edge['r'] > 240 && $edge['g'] < 10 && $edge['b'] < 10,
                "$format {$width}x{$height}: photo fills corner $x,$y without padding"
            );
        }
        $preview->clear();
    }
    foreach ([[300, 900], [1800, 300]] as [$width, $height]) {
        $fixture = new Imagick();
        $fixture->newImage($width, $height, new ImagickPixel('blue'));
        $draw = new ImagickDraw();
        $draw->setFillColor('red');
        $draw->setStrokeColor('red');
        if ($height > $width) {
            $draw->rectangle(0, 300, $width - 1, 599);
        } else {
            $draw->rectangle(600, 0, 1199, $height - 1);
        }
        $fixture->drawImage($draw);
        $fixture->setImageFormat('png');
        $fixture->writeImage($path);
        $fixture->clear();
        $draw->clear();
        $preview = new Imagick();
        $preview->readImageBlob(render_social_image($path));
        foreach ([[0, 0], [600, 315], [1199, 629]] as [$x, $y]) {
            $pixel = $preview->getImagePixelColor($x, $y)->getColor();
            check_social_image(
                $pixel['r'] > 240 && $pixel['b'] < 10,
                "{$width}x{$height}: crop keeps the centre and removes outer bands at $x,$y"
            );
        }
        $preview->clear();
    }
    file_put_contents($path, 'not an image');
    $rejected = false;
    try {
        render_social_image($path);
    } catch (ImagickException $e) {
        $rejected = true;
    }
    check_social_image($rejected, 'Invalid image produces an explicit error');
} finally {
    unlink($path);
}

define('BASE_PATH', '');
define('SITE_URL', 'https://social.example');
define('SITE_NAME', 'Social test');
require_once __DIR__ . '/../modules/url_helpers.php';
require_once __DIR__ . '/../src/Router.php';
$router = new \App\Router();
require __DIR__ . '/../src/routes.php';

$_REQUEST['sid'] = 'private-session';
check_social_image(
    social_image_url(67) === 'https://social.example/social-images/social-v2/67.jpg',
    'Preview has a distinct absolute JPEG URL without session parameters'
);
foreach (['social-v1', 'social-v2'] as $version) {
    $_SERVER['REQUEST_URI'] = "/social-images/$version/67.jpg?preview=original&id=1";
    $match = $router->resolve(dirname(__DIR__));
    check_social_image(
        $match['action'] === 'require' && basename($match['file']) === 'photo_img.php'
            && $match['params'] === ['preview' => $version, 'id' => '67'],
        "$version: preview route uses the protected image handler and path parameters"
    );
}
foreach (['/social-images/social-v2/0.jpg', '/social-images/social-v2/no.jpg', '/social-images/social-v3/67.jpg'] as $uri) {
    $_SERVER['REQUEST_URI'] = $uri;
    check_social_image($router->resolve(dirname(__DIR__))['action'] !== 'require', "$uri: invalid preview route");
}
foreach ([0, -1] as $id) {
    $rejected = false;
    try {
        social_image_url($id);
    } catch (InvalidArgumentException $e) {
        $rejected = true;
    }
    check_social_image($rejected, 'Invalid image ID rejected explicitly: ' . $id);
}

$source = file_get_contents(__DIR__ . '/../includes/header.php');
$start = strpos($source, '<meta property="og:site_name"');
$end = strpos($source, "    <?php\n    // Cache-bust CSS", $start);
check_social_image($start !== false && $end !== false, 'Shared social metadata template located');
$template = substr($source, $start, $end - $start);

function render_social_metadata(string $template, array $variables): array {
    extract($variables, EXTR_SKIP);
    ob_start();
    eval('?>' . $template);
    $html = ob_get_clean();
    preg_match_all('/<meta (?:property|name)="([^"]+)" content="([^"]*)"/', $html, $matches, PREG_SET_ORDER);
    $tags = [];
    foreach ($matches as $match) {
        if (isset($tags[$match[1]])) {
            throw new RuntimeException('Duplicate social tag: ' . $match[1]);
        }
        $tags[$match[1]] = html_entity_decode($match[2], ENT_QUOTES, 'UTF-8');
    }
    return $tags;
}

$tags = render_social_metadata($template, [
    'META_IMAGE_ID' => 67,
    'META_IMAGE_ALT' => 'A "photo" & more',
]);
check_social_image(
    $tags['og:image'] === social_image_url(67) && $tags['twitter:image'] === $tags['og:image']
        && $tags['og:image:secure_url'] === $tags['og:image'],
    'Open Graph and X advertise the same HTTPS image'
);
check_social_image(
    $tags['og:image:width'] === '1200' && $tags['og:image:height'] === '630'
        && $tags['og:image:type'] === 'image/jpeg' && $tags['twitter:card'] === 'summary_large_image',
    'Photo metadata declares the actual dimensions, MIME type and large-image card'
);
check_social_image(
    $tags['og:image:alt'] === 'A "photo" & more' && $tags['twitter:image:alt'] === $tags['og:image:alt'],
    'Image alt text is safely escaped'
);
$tags = render_social_metadata($template, []);
check_social_image(
    str_starts_with($tags['og:image'], SITE_URL . '/assets/og-image.png?v=')
        && $tags['og:image:type'] === 'image/png'
        && $tags['og:image:width'] === '1200' && $tags['og:image:height'] === '630',
    'Pages without a photo retain the correctly described branded fallback'
);
$tags = render_social_metadata($template, ['META_IMAGE' => 'http://images.example/photo.jpg']);
check_social_image(
    !isset($tags['og:image:secure_url']) && !isset($tags['og:image:width'])
        && !isset($tags['og:image:height']) && !isset($tags['og:image:type']),
    'External originals do not advertise invented HTTPS, dimensions or MIME type'
);
