<?php
declare(strict_types=1);
/** @var string $title */

$uiSettings = settings_get_all();
$brandingFaviconRaw = trim((string) ($uiSettings['branding_favicon_url'] ?? ''));
$brandingFaviconUrl = '';
if ($brandingFaviconRaw !== '') {
    if (preg_match('/^(https?:)?\/\//i', $brandingFaviconRaw) === 1 || str_starts_with($brandingFaviconRaw, 'data:')) {
        $brandingFaviconUrl = $brandingFaviconRaw;
    } else {
        $brandingFaviconUrl = app_url(ltrim($brandingFaviconRaw, '/'));
    }
}
$sidebarCollapsedCookie = (string) ($_COOKIE['monitors_sidebar_collapsed'] ?? '');
$bodyClasses = ['monitors-body'];
if (defined('MONITORS_PUBLIC_VIEW') && MONITORS_PUBLIC_VIEW === true) {
    $bodyClasses[] = 'public-status-page';
}
if ($sidebarCollapsedCookie === '1') {
    $bodyClasses[] = 'sidebar-collapsed';
}
$requestPath = parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
$themeCookie = (string) ($_COOKIE['monitors_theme'] ?? '');
$initialTheme = in_array($themeCookie, ['dark', 'light'], true) ? $themeCookie : 'light';
$needsCharts = !empty($needsCharts) || (is_string($requestPath)
    && preg_match('#^/(?:servers|ping|ip-reputation)/[0-9]+/?$#', $requestPath) === 1);
?>
<!doctype html>
<html lang="en" data-bs-theme="<?= e($initialTheme) ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light dark">
    <title><?= e($title ?? APP_NAME) ?></title>
    <?php if ($brandingFaviconUrl !== ''): ?>
        <link rel="icon" href="<?= e($brandingFaviconUrl) ?>">
        <link rel="shortcut icon" href="<?= e($brandingFaviconUrl) ?>">
    <?php endif; ?>
    <link href="<?= e(asset_url('assets/css/fonts.css')) ?>" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-QWTKZyjpPEjISv5WaRU9OFeRpok6YctnYmDr5pNlyT2bRjXh0JMhjY6hW+ALEwIH" crossorigin="anonymous">
    <link href="https://cdn.jsdelivr.net/npm/@tabler/icons-webfont@3.34.1/dist/tabler-icons.min.css" rel="stylesheet" integrity="sha384-0qlw5FfXiK9KETSJ39fi9FNuVP+qL9XLrBRZzKDD9J0YGvIoZ/r9I/EmZDcoYwEq" crossorigin="anonymous">
    <link href="<?= e(asset_url('assets/css/tokens.css')) ?>" rel="stylesheet">
    <link href="<?= e(asset_url('assets/css/components.css')) ?>" rel="stylesheet">
    <link href="<?= e(asset_url('assets/css/app.css')) ?>" rel="stylesheet">
    <script<?= csp_nonce_attr() ?>>
      (function () {
        try {
          var stored = localStorage.getItem('monitors_theme');
          var cookieMatch = document.cookie.match(/(?:^|; )monitors_theme=(dark|light)/);
          var cookieTheme = cookieMatch ? cookieMatch[1] : null;
          var systemDark = window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches;
          var theme = stored === 'dark' || stored === 'light'
            ? stored
            : (cookieTheme || (systemDark ? 'dark' : 'light'));
          document.documentElement.setAttribute('data-bs-theme', theme);
        } catch (e) {}
      })();
    </script>
    <?php if ($needsCharts): ?>
    <script src="https://cdn.jsdelivr.net/npm/echarts@5.5.1/dist/echarts.min.js" integrity="sha384-Mx5lkUEQPM1pOJCwFtUICyX45KNojXbkWdYhkKUKsbv391mavbfoAmONbzkgYPzR" crossorigin="anonymous"></script>
    <?php endif; ?>
    <script src="<?= e(asset_url('assets/js/common.js')) ?>"></script>
</head>
<body class="<?= e(implode(' ', $bodyClasses)) ?>">
<a href="#main-content" class="visually-hidden-focusable">Skip to main content</a>
