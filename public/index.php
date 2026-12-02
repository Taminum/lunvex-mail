<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/vendor/autoload.php';

use LunvexMail\Auth\OwnerAuthService;
use LunvexMail\Bootstrap;

$config = Bootstrap::loadConfig();
$pdo = Bootstrap::createAppPdo($config);
$auth = new OwnerAuthService($pdo, $config);
$session = $auth->getAuthenticatedSession();

if (!isset($_SESSION['login_csrf'])) {
    $_SESSION['login_csrf'] = bin2hex(random_bytes(32));
}

$initialLocale = OwnerAuthService::DEFAULT_LOCALE;
$initialTheme = OwnerAuthService::DEFAULT_THEME;
$initialReaderWidth = 'compact';
if ($session !== null) {
    $settings = $auth->getSettings($session['ownerId']);
    $initialLocale = $settings['locale'];
    $initialTheme = $settings['theme'];
    $initialReaderWidth = $settings['readerWidth'];
}

$htmlThemeAttr = $initialTheme === 'light' ? 'light' : 'dark';

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, private');
header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header(
    "Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; "
    . "img-src 'self' data:; font-src 'self'; connect-src 'self'; frame-src 'self'; "
    . "child-src 'self'; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'none';"
);
?>
<!doctype html>
<html lang="<?= htmlspecialchars($initialLocale, ENT_QUOTES) ?>" data-theme="<?= htmlspecialchars($htmlThemeAttr, ENT_QUOTES) ?>" data-reader-width="<?= htmlspecialchars($initialReaderWidth, ENT_QUOTES) ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#0b0c0e">
    <meta name="lunvex-login-csrf" content="<?= htmlspecialchars((string) $_SESSION['login_csrf'], ENT_QUOTES) ?>">
    <title>Lunvex Mail</title>
    <link rel="icon" type="image/svg+xml" href="/assets/icons/lunvex-mark.svg">
    <link rel="manifest" href="/manifest.webmanifest">
    <link rel="stylesheet" href="/assets/css/app.css">
</head>
<body>
<div id="app-root" class="app-root">
    <noscript>
        <div class="noscript-box">Lunvex Mail requires JavaScript enabled in your browser.</div>
    </noscript>
</div>
<script type="module" src="/assets/js/app.js"></script>
</body>
</html>
