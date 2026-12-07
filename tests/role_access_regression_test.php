<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$frontend = file_get_contents($root . '/frontend/index.html');
$backend = file_get_contents($root . '/backend/api.php');
if ($frontend === false || $backend === false) {
    fwrite(STDERR, "Unable to read application sources.\n");
    exit(1);
}

function routeBlock(string $source, string $method, string $action): string
{
    $needle = "if (\$method === '{$method}' && \$action === '{$action}') {";
    $position = strpos($source, $needle);
    return $position === false ? '' : substr($source, $position, 900);
}

function routeRequires(string $source, string $method, string $action, string $roles): bool
{
    $block = routeBlock($source, $method, $action);
    return $block !== '' && str_contains($block, "requireStaff([{$roles}])");
}

$checks = [];
$checks['frontend version is 1.8.12'] = str_contains($frontend, '<meta name="app-version" content="1.8.12"');
$checks['backend version is 1.8.12'] = str_contains($backend, "const APP_VERSION = '1.8.12';");
$checks['cashier tab allow-list is only desk and orders'] = str_contains($frontend, "const cashierTabs = ['desk', 'orders'];");

$navStart = strpos($frontend, '<nav class="subtabs module-nav"');
$navEnd = $navStart === false ? false : strpos($frontend, '</nav>', $navStart);
$navHtml = ($navStart !== false && $navEnd !== false) ? substr($frontend, $navStart, $navEnd - $navStart) : '';
$cashierVisibleTabs = [];
if ($navHtml !== '') {
    preg_match_all('/<button\b([^>]*)>(.*?)<\/button>/s', $navHtml, $navButtons, PREG_SET_ORDER);
    foreach ($navButtons as $button) {
        if (!str_contains($button[1], "staff.role === 'admin'")) {
            $cashierVisibleTabs[] = trim(strip_tags($button[2]));
        }
    }
}
$checks['cashier navigation contains exactly Desk and Orders'] = $cashierVisibleTabs === ['Рецепция', 'Поръчки'];

$adminModules = ['catalog', 'stock', 'payments', 'management', 'team', 'audit', 'statistics'];
foreach ($adminModules as $module) {
    $checks["{$module} navigation is admin-only"] = preg_match('/v-if="staff\.role === \'admin\'"[^>]*switchInternalTab\(\'' . preg_quote($module, '/') . '\'\)/', $navHtml) === 1;
    $checks["{$module} view is admin-only"] = str_contains($frontend, "internalTab === '{$module}' && staff.role === 'admin'");
}

$checks['cashiers do not load payments and movements pages'] = str_contains($frontend, "} else if (this.staff?.role === 'cashier')")
    && str_contains($frontend, "await this.loadOrdersPage(1);")
    && str_contains($frontend, "this.payments = []; this.movements = []; this.report = null;");
$checks['expired sessions clear cached admin-only data'] = preg_match("~response\.status === 401 && action !== 'login'.*?this\.catalogProducts = \[\]; this\.staffUsers = \[\]; this\.auditRows = \[\];.*?this\.summary = this\.emptySummary\(\);~s", $frontend) === 1;
$checks['desk stock adjustment buttons are admin-only'] = preg_match('/<template v-if="staff\.role === \'admin\'">\s*<button[^>]*adjustStock\(v\.id,-1\)/s', $frontend) === 1;
$checks['cashier sees only free-to-sell stock'] = str_contains($frontend, 'Свободни за продажба:');
$checks['staff context sanitizes stock internals for cashier'] = str_contains($backend, 'unset($variant[\'on_hand_qty\'], $variant[\'reserved_qty\'], $variant[\'backordered_qty\']);');
$contextStart = strpos($backend, 'function getStaffContext(');
$contextAdminGuard = $contextStart === false ? false : strpos($backend, 'if ($isAdmin) {', $contextStart);
$contextSummary = $contextStart === false ? false : strpos($backend, '$context[\'summary\'] = [', $contextStart);
$checks['staff context returns financial summary to admin only'] = $contextAdminGuard !== false && $contextSummary !== false && $contextSummary > $contextAdminGuard;

$adminOnlyGet = ['staff_bootstrap', 'catalog_products', 'staff_payments', 'staff_movements', 'staff_users', 'audit_log', 'report_summary'];
foreach ($adminOnlyGet as $action) {
    $checks["GET {$action} is admin-only"] = routeRequires($backend, 'GET', $action, "'admin'");
}
$adminOnlyPost = [
    'toggle_preorder', 'update_storefront_availability', 'create_product', 'update_product', 'update_variant',
    'add_product_image', 'upload_product_image', 'set_product_primary_image',
    'delete_product_image', 'add_variant', 'set_product_stock_policy',
    'adjust_stock', 'reallocate_fifo', 'create_staff_user', 'update_staff_user', 'pos_health', 'resolve_payment', 'update_variant_barcode_visibility', 'cancel_all_pending_orders',
];
foreach ($adminOnlyPost as $action) {
    $checks["POST {$action} is admin-only"] = routeRequires($backend, 'POST', $action, "'admin'");
}

$bothRoles = "'admin', 'cashier'";
$checks['cashier can load Desk product context'] = routeRequires($backend, 'GET', 'staff_context', $bothRoles);
$checks['cashier can list orders'] = routeRequires($backend, 'GET', 'staff_orders', $bothRoles);
$checks['cashier can open order details'] = routeRequires($backend, 'GET', 'order_detail', $bothRoles);
$checks['cashier can create desk orders'] = str_contains(routeBlock($backend, 'POST', 'create_order'), "requireStaff([{$bothRoles}])");
$checks['cashier can still pay eligible orders'] = routeRequires($backend, 'POST', 'pay_order', $bothRoles);
$checks['cashier can still cancel pending orders'] = routeRequires($backend, 'POST', 'cancel_order', $bothRoles);

$failed = [];
foreach ($checks as $label => $passed) {
    echo ($passed ? '[PASS] ' : '[FAIL] ') . $label . PHP_EOL;
    if (!$passed) $failed[] = $label;
}
if ($failed !== []) {
    fwrite(STDERR, count($failed) . " role-access regression check(s) failed.\n");
    exit(1);
}
echo count($checks) . " role-access regression checks passed.\n";
