<?php
// JUNAID MODZ SHOP - server (pages + reseller API)
// Pages:  /  -> user.html     /admin -> admin.html
// API:    /api/reseller_v1.php (aur purana /dm-api)  |  /api/v1/{catalog,balance,generate}  |  /api/health
ini_set('display_errors', '0');
error_reporting(E_ALL);
ob_start();

$path = rtrim((string)(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/'), '/');
if ($path === '') $path = '/';

// ---------- Pages ----------
function page($file) {
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-cache');
    $f = __DIR__ . '/' . $file;
    if (!is_file($f)) { http_response_code(404); echo "$file server par upload nahi hua"; exit; }
    ob_end_clean();
    readfile($f);
    exit;
}
if (in_array($path, ['/', '/index.php', '/index.html', '/user.html'], true)) page('user.html');
if (in_array($path, ['/admin', '/admin.html', '/JUNAID.html'], true)) page('admin.html');
if (!str_starts_with($path, '/api/') && $path !== '/dm-api') {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    ob_end_clean();
    echo 'Page nahi mila';
    exit;
}

// ---------- JSON helpers (kabhi khali jawab nahi aayega) ----------
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Authorization, Content-Type, X-Api-Key');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Content-Type: application/json; charset=utf-8');
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') { http_response_code(204); exit; }

function out($data, $code = 200) {
    while (ob_get_level() > 0) ob_end_clean();
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}
function fail($msg, $code = 400) { out(['success' => false, 'message' => $msg], $code); }

set_error_handler(function () { return true; }); // warning/notice se output kharab na ho
set_exception_handler(function ($e) {
    error_log('API exception: ' . $e->getMessage() . ' @' . $e->getFile() . ':' . $e->getLine());
    out(['success' => false, 'message' => 'Server me dikkat aayi, dobara try karo (' . substr($e->getMessage(), 0, 120) . ')'], 500);
});
register_shutdown_function(function () {
    $e = error_get_last();
    if ($e && in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        while (ob_get_level() > 0) ob_end_clean();
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'message' => 'Server crash hua: ' . substr($e['message'], 0, 150)]);
    }
});

function http($url, $method = 'GET', $body = null, $headers = []) {
    $etag = '';
    $c = curl_init($url);
    curl_setopt_array($c, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_TIMEOUT => 25,
        CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_FOLLOWLOCATION => true, CURLOPT_POSTREDIR => 7,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_HEADERFUNCTION => function ($c, $h) use (&$etag) { if (stripos($h, 'etag:') === 0) $etag = trim(substr($h, 5)); return strlen($h); },
    ]);
    if ($body !== null) curl_setopt($c, CURLOPT_POSTFIELDS, $body);
    $res = curl_exec($c);
    $err = curl_error($c);
    $code = (int)curl_getinfo($c, CURLINFO_HTTP_CODE);
    curl_close($c);
    $raw = is_string($res) ? $res : '';
    return ['code' => $code, 'json' => json_decode($raw, true), 'etag' => $etag, 'raw' => $raw, 'err' => $err];
}
function url($p) { return rtrim(getenv('DB_URL') ?: 'https://junaid-bot-aaeb1-default-rtdb.firebaseio.com', '/') . '/' . str_replace('%2F', '/', rawurlencode($p)) . '.json?auth=' . getenv('FB_SECRET'); }
function db($p, $method = 'GET', $data = null) {
    $r = http(url($p), $method, $data === null ? null : json_encode($data));
    if ($r['code'] !== 200) fail('Database error ' . $r['code'] . ($r['code'] === 401 || $r['code'] === 0 ? ' (Render me FB_SECRET / DB_URL check karo)' : ''), 500);
    return $r['json'];
}
function addBalance($uid, $amount) {
    for ($i = 0; $i < 5; $i++) {
        $r = http(url("users/$uid/balance"), 'GET', null, ['X-Firebase-ETag: true']);
        if ($r['code'] !== 200) break;
        $next = round((float)$r['json'] + $amount, 2);
        if ($next < 0) return false;
        if (http(url("users/$uid/balance"), 'PUT', json_encode($next), ['if-match: ' . $r['etag']])['code'] === 200) return true;
    }
    fail('Balance update nahi hua, dobara try karo', 503);
}
function findBalance($j) {
    if (!is_array($j)) return null;
    foreach ($j as $k => $v) {
        if (is_scalar($v) && preg_match('/^(balance|bal|wallet|wallet_balance|available_balance|current_balance|credits?|funds|amount)$/i', (string)$k) && is_numeric($v)) return (float)$v;
    }
    foreach ($j as $v) { if (is_array($v)) { $b = findBalance($v); if ($b !== null) return $b; } }
    return null;
}

// ---------- Supplier (master key sirf tab jab admin ne ON kiya ho) ----------
$sup = []; $supUrl = ''; $supOn = false;
function loadSupplier($s) {
    global $sup, $supUrl, $supOn;
    $sup = is_array($s) ? $s : [];
    $supUrl = trim((string)($sup['url'] ?? ''));
    if ($supUrl !== '' && !preg_match('#^https?://#i', $supUrl)) $supUrl = "https://$supUrl";
    $supOn = !empty($sup['enabled']) && $supUrl !== '' && !str_ends_with(rtrim($supUrl, '/'), '/dm-api');
}
function supplier($fields) {
    global $supUrl, $sup;
    $h = ['Accept: application/json'];
    if (!empty($sup['useMasterKey'])) {
        $mk = trim((string)($sup['masterKey'] ?? ''));
        if ($mk === '') fail('Master key ON hai par key khali hai (Admin > Auto Key Supplier me key daalo ya OFF karo)', 400);
        $h[] = 'x-master-key: ' . $mk;
    }
    return http($supUrl, 'POST', http_build_query(['api_key' => $sup['apiKey'] ?? ''] + $fields), $h);
}
// Supplier ke alag-alag format se key aur message nikalna
function pickKeys($j, $inside = false) {
    $found = [];
    if (!is_array($j)) return $found;
    foreach ($j as $k => $v) {
        $isKey = preg_match('/^(keys?|licen[sc]e(_?keys?)?|key_?codes?|generated_?keys?|serial(_?key)?)$/i', (string)$k);
        if (is_string($v) && ($isKey || ($inside && is_int($k))) && strlen(trim($v)) >= 4) $found[] = trim($v);
        elseif (is_array($v)) $found = array_merge($found, pickKeys($v, $isKey || ($inside && is_int($k))));
    }
    return $found;
}
function pickMessage($j) {
    if (!is_array($j)) return '';
    foreach (['message', 'msg', 'error', 'reason', 'error_message', 'detail'] as $f) if (!empty($j[$f]) && is_string($j[$f])) return $j[$f];
    foreach ($j as $v) if (is_array($v) && ($m = pickMessage($v)) !== '') return $m;
    return '';
}
function supplierProblem($r) {
    if ($r['code'] === 0) return 'Supplier server connect nahi hua' . ($r['err'] ? ': ' . substr($r['err'], 0, 120) : '');
    if (in_array($r['code'], [401, 403], true)) return 'Supplier ne API key / master key reject ki (HTTP ' . $r['code'] . ')';
    if ($r['code'] === 404) return 'Supplier URL galat hai (HTTP 404)';
    if (!is_array($r['json'])) return 'Supplier ka jawab API jaisa nahi hai (HTTP ' . $r['code'] . '). URL check karo';
    return '';
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$rawBody = file_get_contents('php://input');
$bodyJson = json_decode((string)$rawBody, true);
if (!is_array($bodyJson)) $bodyJson = [];

// ---------- /api/health : koi bhi check kar sakta hai ----------
if ($path === '/api/health') {
    $r = http(url('supplier_settings/enabled'));
    out(['success' => true, 'server' => 'ok', 'firebase' => $r['code'] === 200 ? 'ok' : 'error ' . $r['code'],
        'fb_secret_set' => (bool)getenv('FB_SECRET'), 'admin_email_set' => (bool)getenv('ADMIN_EMAIL'), 'time' => gmdate('c')]);
}

// ---------- /api/admin/test : admin ka connection check ----------
if ($path === '/api/admin/test') {
    $token = (string)($bodyJson['idToken'] ?? '');
    $who = http('https://identitytoolkit.googleapis.com/v1/accounts:lookup?key=AIzaSyCr_PXya9KqdggzjE_hgWkb_ZDls-oYIHk', 'POST', json_encode(['idToken' => $token]), ['Content-Type: application/json']);
    $mail = strtolower((string)($who['json']['users'][0]['email'] ?? ''));
    if (!getenv('ADMIN_EMAIL') || $mail !== strtolower(getenv('ADMIN_EMAIL'))) fail('Sirf admin (Render me ADMIN_EMAIL check karo)', 403);
    $saved = db('supplier_settings') ?: [];
    foreach (['url', 'apiKey', 'masterKey'] as $f) if (isset($bodyJson[$f]) && trim((string)$bodyJson[$f]) !== '') $saved[$f] = trim((string)$bodyJson[$f]);
    if (isset($bodyJson['useMasterKey'])) $saved['useMasterKey'] = (bool)$bodyJson['useMasterKey'];
    $saved['enabled'] = true;
    loadSupplier($saved);
    if ($supUrl === '') fail('Supplier URL khali hai');
    if (str_ends_with(rtrim($supUrl, '/'), '/dm-api')) fail('Supplier URL galat hai (apni hi website ka /dm-api mat daalo)');
    if (trim((string)($sup['apiKey'] ?? '')) === '') fail('Supplier API key khali hai');
    $r = supplier(['action' => 'balance']);
    $bad = supplierProblem($r);
    $mk = !empty($sup['useMasterKey']) ? 'ON' : 'OFF';
    if ($bad !== '') out(['success' => false, 'message' => $bad, 'http' => $r['code'], 'master_key' => $mk, 'response' => substr(strip_tags($r['raw']), 0, 200)]);
    $bal = findBalance($r['json']);
    out(['success' => true, 'message' => 'Connected! Supplier se jawab mila (HTTP ' . $r['code'] . ')' . ($bal !== null ? ", balance: $bal" : ''), 'balance' => $bal, 'http' => $r['code'], 'master_key' => $mk, 'response' => substr(strip_tags(json_encode($r['json'])), 0, 200)]);
}

// ---------- User API ----------
loadSupplier(db('supplier_settings'));

$legacy = in_array($path, ['/dm-api', '/api/reseller_v1.php', '/api/reseller_v1', '/api/reseller'], true);
$in = array_merge($_GET, $bodyJson, $_POST);
$hdrs = function_exists('getallheaders') ? array_change_key_case(getallheaders(), CASE_LOWER) : [];
$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? ($hdrs['authorization'] ?? '');
$key = trim((string)($in['api_key'] ?? $in['apikey'] ?? ''));
if ($key === '') $key = trim(preg_replace('/^Bearer\s+/i', '', (string)$auth));
if ($key === '') $key = trim((string)($_SERVER['HTTP_X_API_KEY'] ?? ($hdrs['x-api-key'] ?? '')));
if (strlen($key) < 16) fail('API key nahi di', 401);

$uid = null; $user = [];
$users = db('users');
foreach (is_array($users) ? $users : [] as $id => $u) {
    if (is_array($u) && hash_equals((string)($u['apiKey'] ?? ''), $key)) { $uid = $id; $user = $u; break; }
}
if (!$uid) fail('Galat API key', 401);
if (!empty($user['banned']) || in_array($user['status'] ?? '', ['Banned', 'OFF'], true)) fail('Account band hai', 403);
$reseller = ($user['role'] ?? '') === 'Reseller';
$website = $path === '/dm-api'; // website ka Buy button: har user kharid sakta hai
if (!$website && !empty($user['apiDisabled'])) fail('Aapki API admin ne band ki hai', 403);
if (!$website && !$reseller) fail('API sirf reseller ke liye hai', 403);

$action = $legacy ? strtolower((string)($in['action'] ?? '')) : basename($path);
if ($action === 'generate') $action = 'buy';
if ($action === 'products') $action = 'catalog';
if ($action === 'balance') out(['success' => true, 'balance' => (float)($user['balance'] ?? 0)]);

$products = db('store_products'); $products = is_array($products) ? $products : [];
$mgmt = db('store_management'); $mgmt = is_array($mgmt) ? $mgmt : [];
$catalog = []; $plans = [];
foreach ($mgmt as $slug => $list) {
    if (!is_array($list)) continue;
    $pid0 = trim((string)($products[$slug]['supplierPid'] ?? ''));
    $name = $products[$slug]['name'] ?? $slug;
    $item = ['slug' => $slug, 'name' => $name, 'plans' => []];
    foreach ($list as $planId => $p) {
        if (!is_array($p)) continue; // purani kharab entry skip
        $pid = trim((string)($p['supplierPid'] ?? ''));
        if ($pid === '') $pid = $pid0;
        $price = (float)($reseller && isset($p['resellerPrice']) ? $p['resellerPrice'] : ($p['priceRate'] ?? 0));
        $row = ['plan_id' => (string)$planId, 'product_id' => $pid, 'duration' => (string)($p['daysPlan'] ?? ''), 'price' => $price];
        $item['plans'][] = $row;
        $plans[] = $row + ['name' => $name, 'slug' => $slug];
    }
    $catalog[] = $item;
}
if ($action === 'catalog') out(['success' => true, 'products' => $catalog]);
if ($action !== 'buy') fail('Action nahi mila. Use: buy, balance, catalog', 404);
if ($method !== 'POST') fail('POST use karo', 405);

$qty = filter_var($in['quantity'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100]]);
$plan = null;
$wantPlan = (string)($in['plan_id'] ?? '');
$wantPid = trim((string)($in['product_id'] ?? ''));
$wantDur = strtolower(trim((string)($in['duration'] ?? '')));
foreach ($plans as $p) {
    if ($wantPlan !== '' ? $p['plan_id'] === $wantPlan : ($p['product_id'] === $wantPid && strtolower(trim($p['duration'])) === $wantDur)) { $plan = $p; break; }
}
if (!$plan) fail('product_id / duration / plan_id galat hai (catalog se dekho)');
if ($plan['price'] <= 0 || !$qty) fail('Quantity 1 se 100 ke beech daalo');

// Same idempotency_key dobara aaye to dobara paise nahi katenge
$order = null;
$idem = (string)($in['idempotency_key'] ?? '');
if ($idem !== '') {
    if (!preg_match('/^[A-Za-z0-9_-]{4,64}$/', $idem)) fail('idempotency_key 4-64 letters/numbers ka hona chahiye');
    $order = "api_orders/$uid/$idem";
    $claim = http(url($order), 'PUT', json_encode(['success' => false, 'message' => 'Order process ho raha hai']), ['if-match: null_etag']);
    if ($claim['code'] === 412) out(db($order), 200);
    if ($claim['code'] !== 200) fail('Database error', 500);
}
function finish($data, $code = 200) { global $order; if ($order) db($order, 'PUT', $data); out($data, $code); }

if (!addBalance($uid, -round($plan['price'] * $qty, 2))) finish(['success' => false, 'message' => 'Balance kam hai'], 402);
$keys = []; $why = 'Stock khatam hai';
if ($plan['product_id'] !== '' && $supOn) {
    $r = supplier(['action' => 'buy', 'product_id' => $plan['product_id'], 'duration' => $plan['duration'], 'quantity' => $qty]);
    $j = is_array($r['json']) ? $r['json'] : [];
    $failed = in_array($j['success'] ?? null, [false, 0, '0', 'false'], true) || in_array($j['status'] ?? null, [false, 'error', 'failed', 'fail'], true);
    $keys = $failed ? [] : array_slice(array_values(array_unique(array_filter(pickKeys($j), fn($k) => $k !== ($sup['apiKey'] ?? '')))), 0, $qty);
    if (!$keys) db('error_logs', 'POST', ['page' => 'api', 'where' => "supplier jawab HTTP {$r['code']}", 'msg' => substr(strip_tags($r['raw']), 0, 400), 'user' => $uid, 'at' => time() * 1000]);
    $said = pickMessage($j);
    $why = $said !== '' ? "Supplier: " . substr(strip_tags($said), 0, 150) : (supplierProblem($r) ?: "Supplier se key nahi mili (HTTP {$r['code']})");
} else {
    $dir = "key_stock/{$plan['slug']}/{$plan['plan_id']}";
    $stock = db($dir);
    foreach (is_array($stock) ? $stock : [] as $id => $x) {
        if (count($keys) >= $qty) break;
        $r = http(url("$dir/$id"), 'GET', null, ['X-Firebase-ETag: true']);
        if ($r['json'] !== null && http(url("$dir/$id"), 'DELETE', null, ['if-match: ' . $r['etag']])['code'] === 200) $keys[] = is_array($r['json']) ? ($r['json']['key'] ?? '') : $r['json'];
    }
}
if (count($keys) < $qty) addBalance($uid, round($plan['price'] * ($qty - count($keys)), 2));
if (!$keys) {
    db('error_logs', 'POST', ['page' => 'api', 'where' => 'supplier', 'msg' => substr($why, 0, 300), 'user' => $uid, 'at' => time() * 1000]);
    finish(['success' => false, 'message' => "$why | paise wapas"], 502);
}
foreach ($keys as $k) db("users/$uid/generatedKeys", 'POST', ['product' => $plan['name'], 'duration' => $plan['duration'], 'qty' => 1, 'keyCode' => (string)$k, 'timestamp' => gmdate('c'), 'source' => 'stock', 'supplier' => true, 'price' => $plan['price']]);
$total = round($plan['price'] * count($keys), 2);
db("users/$uid/transactions", 'POST', ['type' => 'Generation', 'amount' => $total, 'description' => 'Generated ' . count($keys) . " Key for {$plan['name']}", 'date' => date('d/m/Y, H:i:s')]);
$bal = db("users/$uid/balance");
finish(['success' => true, 'keys' => array_values($keys), 'quantity' => count($keys), 'total_price' => $total, 'balance' => (float)$bal]);
