<?php
/**
 * Favicon: the one generated from the logo (uploads/logo/favicon.png),
 * otherwise the bundled one. It lives with the uploads so an update does not
 * overwrite it.
 */
$custom = __DIR__ . '/uploads/logo/favicon.png';
[$file, $type] = is_file($custom) ? [$custom, 'image/png'] : [__DIR__ . '/favicon.svg', 'image/svg+xml'];

header('Content-Type: ' . $type);
header('Cache-Control: public, max-age=3600');
header('X-Content-Type-Options: nosniff');
readfile($file);
