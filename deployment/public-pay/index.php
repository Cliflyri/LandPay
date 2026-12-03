<?php
// Public-only entry point. Install in /home/mohavedeals/public_html/pay/index.php.
ini_set('display_errors', '0');
if (PHP_VERSION_ID < 80400) {
    http_response_code(503);
    exit('Payments are temporarily unavailable.');
}
$host = strtolower(explode(':', $_SERVER['HTTP_HOST'] ?? '')[0]);
$path = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
if ($host !== 'mohavedeals.com' || !in_array($path, ['/pay','/pay/','/pay/form.js','/pay/quote','/pay/charge','/pay/status'], true)) {
    http_response_code(404);
    exit('Not found.');
}
// Routes include /pay explicitly. Do not let Symfony strip the physical
// /pay directory from requests rewritten to this entry point.
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['PHP_SELF'] = '/index.php';
define('LARAVEL_START', microtime(true));
$base = '/home/mohavedeals/repositories/LandPay';
try {
    require $base.'/vendor/autoload.php';
    $app = require $base.'/bootstrap/app.php';
    $app->make(\Illuminate\Contracts\Http\Kernel::class)->bootstrap();
    $app['config']->set('app.debug', false);
    $app->handleRequest(\Illuminate\Http\Request::capture());
} catch (\Throwable $exception) {
    error_log('Public payment entry point failed: '.$exception->getMessage());
    http_response_code(503);
    echo 'Payments are temporarily unavailable. Please contact MohaveDeals.';
}
