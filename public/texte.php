<?php
/**
 * Texts of the user interface as a JavaScript module (export default {...}),
 * from the same language files as the server (api/lang/<language>/*.php).
 * Imported by public/js/core/i18n.js.
 */
require_once __DIR__ . '/../api/helpers/functions.php';

header('Content-Type: text/javascript; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-cache');
echo 'export default ' . json_encode(texts(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) . ";\n";
