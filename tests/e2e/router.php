<?php
/**
 * Router for `php -S` (E2E only). php -S serves wp-admin/index.php at a
 * slashless /wp-admin, so relative admin links resolve against / and 404.
 * Add Apache's slash redirect for directories; serve everything else as-is.
 */
$cd_path = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if (substr($cd_path, -1) !== '/' && is_dir($_SERVER['DOCUMENT_ROOT'] . rawurldecode($cd_path))) {
    $cd_q = (string) ($_SERVER['QUERY_STRING'] ?? '');
    header('Location: ' . $cd_path . '/' . ($cd_q !== '' ? '?' . $cd_q : ''), true, 301);
    return true;
}
return false;
