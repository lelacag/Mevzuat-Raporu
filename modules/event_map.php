<?php
function event_map_coordinates($latitude, $longitude): ?array {
    if ((!is_scalar($latitude) && $latitude !== null) || (!is_scalar($longitude) && $longitude !== null)) {
        throw new InvalidArgumentException('Geçerli enlem ve boylam girin.');
    }
    $latitude = trim((string)$latitude);
    $longitude = trim((string)$longitude);
    if ($latitude === '' && $longitude === '') return null;
    $latitude = filter_var($latitude, FILTER_VALIDATE_FLOAT);
    $longitude = filter_var($longitude, FILTER_VALIDATE_FLOAT);
    if ($latitude === false || $longitude === false || !is_finite($latitude) || !is_finite($longitude)
        || $latitude < -90 || $latitude > 90 || $longitude < -180 || $longitude > 180) {
        throw new InvalidArgumentException('Enlem -90 ile 90, boylam -180 ile 180 arasında olmalı; iki alanı da doldurun.');
    }
    return ['latitude' => $latitude, 'longitude' => $longitude];
}

function event_map_urls(array $event): ?array {
    try {
        $coordinates = event_map_coordinates($event['latitude'] ?? null, $event['longitude'] ?? null);
    } catch (InvalidArgumentException $error) {
        return null;
    }
    if ($coordinates === null) return null;
    $latitude = $coordinates['latitude'];
    $longitude = $coordinates['longitude'];
    $marker = number_format($latitude, 7, '.', '') . ',' . number_format($longitude, 7, '.', '');
    $bounds = [max(-180, $longitude - .01), max(-90, $latitude - .006), min(180, $longitude + .01), min(90, $latitude + .006)];
    $bbox = implode(',', array_map(static fn($value) => number_format($value, 7, '.', ''), $bounds));
    return [
        'embed' => 'https://www.openstreetmap.org/export/embed.html?' . http_build_query(['bbox' => $bbox, 'layer' => 'mapnik', 'marker' => $marker], '', '&', PHP_QUERY_RFC3986),
        'link' => 'https://www.openstreetmap.org/?' . http_build_query(['mlat' => number_format($latitude, 7, '.', ''), 'mlon' => number_format($longitude, 7, '.', '')], '', '&', PHP_QUERY_RFC3986) . '#map=16/' . $latitude . '/' . $longitude,
    ];
}