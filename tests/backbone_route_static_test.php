<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$frontend = file_get_contents($root . '/frontend/index.html');
$backend = file_get_contents($root . '/backend/api.php');
$route = file_get_contents($root . '/deploy/apache-backbone-route.conf.example');
$apacheDeployment = file_get_contents($root . '/deploy/apache-production.conf.example');
$nginxDeployment = file_get_contents($root . '/deploy/nginx-production.conf.example');

$checks = [];
$checks['path is explicitly matched as /backbone'] = str_contains($frontend, 'const IS_BACKBONE_ENTRY = /^\\/backbone\\/?$/.test(window.location.pathname);');
$checks['internal mode is selected only for backbone path'] = str_contains($frontend, "mode: IS_BACKBONE_ENTRY ? 'desk' : 'storefront'");
$appStart = strpos($frontend, '<div id="app"');
$storeStart = strpos($frontend, '<!-- Клиентски storefront');
$topbar = ($appStart !== false && $storeStart !== false) ? substr($frontend, $appStart, $storeStart - $appStart) : '';
$checks['public top bar has no internal mode switch'] = $topbar !== '' && !str_contains($topbar, "switchMode('desk')") && !str_contains($topbar, 'Вътрешна част');
$checks['public entry cannot switch into desk mode'] = str_contains($frontend, "if (!this.isBackboneEntry || nextMode !== 'desk') return;");
$checks['public entry alone loads public catalogue and storefront polling'] =
    str_contains($frontend, "if (!this.isBackboneEntry) {\n      await this.loadPublicData();")
    && str_contains($frontend, "this.apiRequest('storefront_status')")
    && str_contains($frontend, "await this.loadAuthStatus();");
$checks['base href resolves assets from rewritten route'] = str_contains($frontend, '<base href="/frontend/" />');
$checks['Apache rewrite preserves /backbone browser URL'] = str_contains($route, 'RewriteRule ^/backbone/?$ /frontend/index.html [END]');
$checks['Apache production config rewrites /backbone'] = str_contains($apacheDeployment, 'RewriteRule ^/backbone/?$ /frontend/index.html [END]');
$checks['Apache exposes the API through PHP-FPM'] = str_contains($apacheDeployment, '<Files "api.php">') && str_contains($apacheDeployment, 'SetHandler "proxy:unix:');
$checks['Nginx serves /backbone internally'] = str_contains($nginxDeployment, 'location = /backbone') && str_contains($nginxDeployment, 'try_files /frontend/index.html =404;');
$checks['Nginx only routes the API through PHP-FPM'] = str_contains($nginxDeployment, 'location = /backend/api.php') && str_contains($nginxDeployment, 'location ~ \\.php$') && str_contains($nginxDeployment, 'fastcgi_pass unix:');
$checks['Nginx blocks private project paths'] = str_contains($nginxDeployment, '(database|tools|tests|docs|config|backend/config)');
$checks['staff context remains authenticated'] = str_contains($backend, 'if ($method === \'GET\' && $action === \'staff_context\')') && str_contains($backend, "requireStaff(['admin', 'cashier'])");
$checks['admin APIs remain role-protected'] = str_contains($backend, 'if ($method === \'GET\' && $action === \'staff_payments\')') && str_contains($backend, "requireStaff(['admin'])");

$failed = 0;
foreach ($checks as $label => $passed) {
    echo ($passed ? '[PASS] ' : '[FAIL] ') . $label . PHP_EOL;
    if (!$passed) $failed++;
}
echo count($checks) . ' checks; ' . $failed . ' failures.' . PHP_EOL;
exit($failed === 0 ? 0 : 1);
