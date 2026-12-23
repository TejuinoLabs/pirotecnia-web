<?php

// Router exclusively for PHP's localhost test server, never a production entrypoint.
if (PHP_SAPI !== 'cli-server' || ! in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)
    || ! preg_match('/^(127\.0\.0\.1|localhost)(:\d+)?$/D', $_SERVER['HTTP_HOST'] ?? '')) {
    http_response_code(403);
    exit('Local test bridge only.');
}
if (! is_file(getenv('DB_DATABASE') ?: '')) {
    http_response_code(403);
    exit('Seed an isolated database first.');
}
require __DIR__.'/earnings_bridge_seed.php';
try {
    $app = earningsBridgeApplication();
} catch (Throwable) {
    http_response_code(403);
    exit('Isolated test configuration required.');
}
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$method = $_SERVER['REQUEST_METHOD'];
$actors = ['admin' => 'bridge-admin@example.test', 'employee-a' => 'bridge-employee-a@example.test', 'employee-b' => 'bridge-employee-b@example.test'];
$actor = $actors[$_SERVER['HTTP_X_TEST_ACTOR'] ?? ''] ?? null;
$user = $actor ? \App\Models\User::where('email', $actor)->first() : null;
if (! $user) {
    http_response_code(401);
    header('Content-Type: application/json');
    exit('{"message":"Test actor required"}');
}
if ($path === '/__fixture' && $method === 'GET') {
    header('Content-Type: application/json');
    echo json_encode([
        'event_id' => \App\Models\Event::where('client_name', 'Bridge earnings event')->value('id'),
        'other_event_id' => \App\Models\Event::where('client_name', 'Bridge separate proposed event')->value('id'),
        'employee_a_id' => \Illuminate\Support\Facades\DB::table('employees')->where('email', $actors['employee-a'])->value('id'),
        'employee_b_id' => \Illuminate\Support\Facades\DB::table('employees')->where('email', $actors['employee-b'])->value('id'),
        'admin_id' => \App\Models\User::where('email', $actors['admin'])->value('id'),
    ], JSON_THROW_ON_ERROR);
    exit;
}
$allowedRead = $method === 'GET' && ($path === '/api/technician/earnings' || preg_match('~^/api/technician/events/\d+/(?:earnings|payment-history)$~D', $path));
$allowedWrite = $method === 'POST' && $path === '/api/technician-payments/payments';
if (! $allowedRead && ! $allowedWrite) {
    http_response_code(404);
    exit('Test route unavailable.');
}
\Illuminate\Support\Facades\Auth::guard('api')->setUser($user);
$app->handleRequest(\Illuminate\Http\Request::capture());
