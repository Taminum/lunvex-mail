<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/vendor/autoload.php';

use LunvexMail\Auth\OwnerAuthService;
use LunvexMail\Bootstrap;
use LunvexMail\Config\AppVersion;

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
$initialUiScale = '100';
$initialFontSize = 'default';
$initialDensity = 'comfortable';
if ($session !== null) {
    $settings = $auth->getSettings($session['ownerId']);
    $initialLocale = $settings['locale'];
    $initialTheme = $settings['theme'];
    $initialReaderWidth = $settings['readerWidth'];
    $initialUiScale = $settings['uiScale'] ?? '100';
    $initialFontSize = $settings['fontSize'];
    $initialDensity = $settings['density'];
}
$initialScaleFactor = (string) (((int) $initialUiScale) / 100);

$assetVersion = AppVersion::assetVersion(Bootstrap::projectRoot());
$cspNonce = base64_encode(random_bytes(16));
$importMap = [
    'imports' => [
        '/assets/js/app.js' => '/assets/js/app.js?v=' . $assetVersion,
        '/assets/js/admin.js' => '/assets/js/admin.js?v=' . $assetVersion,
        '/assets/js/admin-domains-users.js' => '/assets/js/admin-domains-users.js?v=' . $assetVersion,
        '/assets/js/api.js' => '/assets/js/api.js?v=' . $assetVersion,
        '/assets/js/i18n.js' => '/assets/js/i18n.js?v=' . $assetVersion,
        '/assets/js/notifications.js' => '/assets/js/notifications.js?v=' . $assetVersion,
        '/assets/js/state.js' => '/assets/js/state.js?v=' . $assetVersion,
        '/assets/js/ui.js' => '/assets/js/ui.js?v=' . $assetVersion,
        '/assets/i18n/en.js' => '/assets/i18n/en.js?v=' . $assetVersion,
        '/assets/i18n/ru.js' => '/assets/i18n/ru.js?v=' . $assetVersion,
    ],
];
$importMapJson = json_encode($importMap, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP);

$htmlThemeAttr = $initialTheme === 'light' ? 'light' : 'dark';

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, private');
header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header(
    "Content-Security-Policy: default-src 'self'; script-src 'self' 'nonce-" . $cspNonce . "'; style-src 'self' 'unsafe-inline'; "
    . "img-src 'self' data:; font-src 'self'; connect-src 'self'; frame-src 'self'; "
    . "child-src 'self'; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'none';"
);
?>
<!doctype html>
<html lang="<?= htmlspecialchars($initialLocale, ENT_QUOTES) ?>"
      data-theme="<?= htmlspecialchars($htmlThemeAttr, ENT_QUOTES) ?>"
      data-reader-width="<?= htmlspecialchars($initialReaderWidth, ENT_QUOTES) ?>"
      data-ui-scale="<?= htmlspecialchars($initialUiScale, ENT_QUOTES) ?>"
      data-font-size="<?= htmlspecialchars($initialFontSize, ENT_QUOTES) ?>"
      data-density="<?= htmlspecialchars($initialDensity, ENT_QUOTES) ?>"
      data-asset-version="<?= htmlspecialchars($assetVersion, ENT_QUOTES) ?>"
      style="--ui-scale: <?= htmlspecialchars($initialScaleFactor, ENT_QUOTES) ?>;">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="color-scheme" content="light dark">
    <meta name="text-scale" content="scale">
    <meta name="theme-color" content="#0C0D0E">
    <meta name="lunvex-login-csrf" content="<?= htmlspecialchars((string) $_SESSION['login_csrf'], ENT_QUOTES) ?>">
    <title>Lunvex Mail</title>
    <link rel="icon" type="image/svg+xml" href="/assets/icons/lunvex-mark.svg?v=<?= htmlspecialchars($assetVersion, ENT_QUOTES) ?>">
    <link rel="manifest" href="/manifest.webmanifest?v=<?= htmlspecialchars($assetVersion, ENT_QUOTES) ?>">
    <link rel="stylesheet" href="/assets/css/app.css?v=<?= htmlspecialchars($assetVersion, ENT_QUOTES) ?>">
    <script type="importmap" nonce="<?= htmlspecialchars($cspNonce, ENT_QUOTES) ?>"><?= $importMapJson ?></script>
</head>
<body>
<div id="app-root" class="app-root">
    <noscript>
        <div class="noscript-box">Lunvex Mail requires JavaScript enabled in your browser.</div>
    </noscript>
</div>
<script type="module" src="/assets/js/app.js?v=<?= htmlspecialchars($assetVersion, ENT_QUOTES) ?>"></script>
</body>
</html>
