<?php
declare(strict_types=1);

// Capture what the API endpoints answer, or compare two folders of captures.
//   php harness.php capture <baseUrl> <outDir> <envFile>
//   php harness.php compare <dirA> <dirB>
require __DIR__ . '/lib.php';

$mode = $argv[1] ?? '';

function j(mixed $v): string
{
    return json_encode($v, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '?';
}

function call(string $method, string $url, ?array $form = null, ?array $json = null, array $headers = []): array
{
    $http = ['method' => $method, 'ignore_errors' => true, 'timeout' => 60];
    $h = $headers;
    if ($form !== null) {
        $h[] = 'Content-Type: application/x-www-form-urlencoded';
        $http['content'] = http_build_query($form);
    }
    if ($json !== null) {
        $h[] = 'Content-Type: application/json';
        $http['content'] = json_encode($json);
    }
    $h[] = 'Accept: application/json';
    $http['header'] = implode("\r\n", $h);
    $body = @file_get_contents($url, false, stream_context_create(['http' => $http]));
    $status = 0;
    foreach ($http_response_header ?? [] as $line) {
        if (preg_match('#^HTTP/\S+\s+(\d+)#', $line, $m)) {
            $status = (int) $m[1];
        }
    }
    return [$status, (string) $body];
}

if ($mode === 'compare') {
    [, , $a, $b] = $argv;
    $names = array_unique(array_merge(array_map('basename', glob("$a/*.json") ?: []), array_map('basename', glob("$b/*.json") ?: [])));
    sort($names);
    $diff = 0;
    // Git may check the baseline out with Windows line endings, so those are not a difference.
    $read = fn(string $file) => is_file($file) ? str_replace("\r\n", "\n", (string) file_get_contents($file)) : null;
    foreach ($names as $n) {
        $x = $read("$a/$n");
        $y = $read("$b/$n");
        if ($x !== $y) {
            $diff++;
            echo 'DIFF ' . $n . ($x === null ? ' (missing in A)' : ($y === null ? ' (missing in B)' : '')) . PHP_EOL;
        }
    }
    echo count($names) . " files compared, $diff differ\n";
    exit($diff === 0 ? 0 : 1);
}

if ($mode !== 'capture' || count($argv) < 5) {
    fwrite(STDERR, "usage: harness.php capture <baseUrl> <outDir> <envFile> | compare <dirA> <dirB>\n");
    exit(2);
}

[, , $base, $out, $envFile] = $argv;
$base = rtrim($base, '/') . '/';
@mkdir($out, 0777, true);

$dt = fn(array $x = []) => array_merge(['draw' => 1], $x);
$m1 = fn(array $x = []) => $dt(array_merge(['id' => 1, 'start' => 0, 'length' => 10], $x));
$ord = fn(string $col, string $dir) => ['order' => [['column' => 0, 'dir' => $dir]], 'columns' => [['data' => $col]]];

$post = [
    // models
    'models_all'            => ['api/v1/models', $dt()],
    'models_page1'          => ['api/v1/models', $dt(['start' => 0, 'length' => 2])],
    'models_page2'          => ['api/v1/models', $dt(['start' => 2, 'length' => 2])],
    'models_search_art'     => ['api/v1/models', $dt(['search' => ['value' => 'Art'], 'start' => 0, 'length' => 10])],
    'models_trash'          => ['api/v1/models', $dt(['trash' => 'true'])],
    'models_order_name_asc' => ['api/v1/models', $dt($ord('name', 'asc'))],
];

$summary = [];
$save = function (string $name, array $request, int $status, string $body) use ($out, &$summary): void {
    $decoded = json_decode($body, true);
    if (json_last_error() === JSON_ERROR_NONE) {
        if (is_array($decoded) && isset($decoded['access_token'])) {
            $decoded['access_token'] = '<masked>';
        }
        if (is_array($decoded) && isset($decoded['expires_at'])) {
            // The date moves with the clock, so the capture keeps only how far ahead it is.
            $decoded['expires_at'] = '<' . (int) round((strtotime($decoded['expires_at']) - time()) / 86400) . ' days ahead>';
        }
        $payload = $decoded;
        if ($status >= 500 && is_array($decoded) && isset($decoded['message'])) {
            // keep the error type and message, drop the machine specific trace
            $payload = ['type' => $decoded['type'] ?? null, 'message' => $decoded['message']];
        }
    } else {
        $payload = ['nonJson' => substr(trim((string) preg_replace('/\s+/', ' ', strip_tags($body))), 0, 160)];
    }
    file_put_contents("$out/$name.json", j(['request' => $request, 'status' => $status, 'body' => $payload]) . "\n");
    $rows = is_array($payload) && isset($payload['data']) && is_array($payload['data']) ? count($payload['data']) : null;
    $summary[] = [$name, $status, strlen($body), $rows, is_array($payload) ? ($payload['recordsTotal'] ?? '') : '', is_array($payload) ? ($payload['recordsFiltered'] ?? '') : ''];
};

// Sign in first. Every list endpoint needs a login or a token.
[$s, $body] = call('POST', $base . 'api/v1/auth/login', null, ['email' => 'capture_admin@example.test', 'password' => 'Capture-Admin-2026']);
$save('auth_login', ['method' => 'POST', 'path' => 'api/v1/auth/login'], $s, $body);
$token = json_decode($body, true)['access_token'] ?? '';
[$s, $body] = call('POST', $base . 'api/v1/auth/login', null, ['email' => 'capture_admin@example.test', 'password' => 'wrong']);
$save('auth_login_bad', ['method' => 'POST', 'path' => 'api/v1/auth/login'], $s, $body);

foreach ($post as $name => [$path, $form]) {
    [$status, $body] = call('POST', $base . $path, $form, null, ['Authorization: Bearer ' . $token]);
    $save($name, ['method' => 'POST', 'path' => $path, 'form' => $form, 'auth' => 'bearer'], $status, $body);
}

// What a caller without a login gets.
$anon = [
    'anon_models'              => ['api/v1/models', $dt()],
];
foreach ($anon as $name => [$path, $form]) {
    [$status, $body] = call('POST', $base . $path, $form);
    $save($name, ['method' => 'POST', 'path' => $path, 'form' => $form, 'auth' => 'none'], $status, $body);
}
[$s, $body] = call('POST', $base . 'api/v1/models', $dt(), null, ['Authorization: Bearer not-a-real-token']);
$save('badtoken_models', ['method' => 'POST', 'path' => 'api/v1/models', 'form' => $dt(), 'auth' => 'bad token'], $s, $body);

// A token works only for the staff groups. capture_user can log in, and its token is refused.
[$s, $body] = call('POST', $base . 'api/v1/auth/login', null, ['email' => 'capture_user@example.test', 'password' => 'Capture-User-2026']);
$save('user_login', ['method' => 'POST', 'path' => 'api/v1/auth/login', 'account' => 'capture_user'], $s, $body);
$userToken = json_decode($body, true)['access_token'] ?? '';
[$s, $body] = call('POST', $base . 'api/v1/models', $dt(), null, ['Authorization: Bearer ' . $userToken]);
$save('user_models', ['method' => 'POST', 'path' => 'api/v1/models', 'form' => $dt(), 'auth' => 'bearer of capture_user'], $s, $body);
[$s, $body] = call('GET', $base . 'api/v1/entries-resource', null, null, ['Authorization: Bearer ' . $userToken]);
$save('user_res_list', ['method' => 'GET', 'path' => 'api/v1/entries-resource', 'auth' => 'bearer of capture_user'], $s, $body);

$get = [
    'res_list'          => 'api/v1/entries-resource',
    'res_limit5_page2'  => 'api/v1/entries-resource?limit=5&page=2',
    'res_sort_id_asc'   => 'api/v1/entries-resource?sort=id&order=asc&limit=8',
    'res_sort_model'    => 'api/v1/entries-resource?sort=model_name&order=asc&limit=8',
    'res_q_article'     => 'api/v1/entries-resource?q=Article',
    'res_q_user'        => 'api/v1/entries-resource?q=capture_admin&limit=3',
    'res_model2'        => 'api/v1/entries-resource?model_id=2&limit=20',
    'res_limit_too_big' => 'api/v1/entries-resource?limit=500',
    'res_bad_sort'      => 'api/v1/entries-resource?sort=nope',
    'res_show_1'        => 'api/v1/entries-resource/1',
    'res_show_missing'  => 'api/v1/entries-resource/9999',
    'res_show_restricted' => 'api/v1/entries-resource/43',
];
foreach ($get as $name => $path) {
    [$s, $body] = call('GET', $base . $path, null, null, ['Authorization: Bearer ' . $token]);
    $save($name, ['method' => 'GET', 'path' => $path, 'auth' => 'bearer'], $s, $body);
}

// Four tokens put straight into the database for capture_dev. A token past its date is refused, and so
// is a token with no date under any name, which is what a login handed out before tokens had one.
// A token with another name and a date still ahead works.
$pdo   = connect(dbSettings($envFile), true);
$devId = (int) $pdo->query("SELECT id FROM users WHERE username = 'capture_dev'")->fetchColumn();
$stale = [
    'token_expired'  => ['api-login', '2020-01-01 00:00:00'],
    'token_undated'  => ['api-login', null],
    'token_personal_undated' => ['personal', null],
    'token_personal' => ['personal', '2099-01-01 00:00:00'],
];
$insert = $pdo->prepare("INSERT INTO auth_identities (user_id, type, name, secret, extra, expires, created_at, updated_at) VALUES (?, 'access_token', ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())");
foreach ($stale as $name => [$tokenName, $expires]) {
    $insert->execute([$devId, $tokenName, hash('sha256', "raw-$name"), serialize(['entries.read', 'models.read']), $expires]);
    [$s, $body] = call('POST', $base . 'api/v1/models', $dt(['length' => 1]), null, ["Authorization: Bearer raw-$name"]);
    $save($name, ['method' => 'POST', 'path' => 'api/v1/models', 'form' => $dt(['length' => 1]), 'auth' => "a '$tokenName' token of capture_dev, expires " . ($expires ?? 'never')], $s, $body);
}
$tokensOf = fn(): array => $pdo->query("SELECT name, COUNT(*) AS tokens FROM auth_identities WHERE type = 'access_token' AND user_id = $devId GROUP BY name ORDER BY name")->fetchAll(PDO::FETCH_KEY_PAIR);
$before   = $tokensOf();

// capture_dev is a developer, so the model that capture_admin cannot read is open to this token.
[$s, $body] = call('POST', $base . 'api/v1/auth/login', null, ['email' => 'capture_dev@example.test', 'password' => 'Capture-Dev-2026']);
$save('dev_login', ['method' => 'POST', 'path' => 'api/v1/auth/login', 'account' => 'capture_dev'], $s, $body);
$devToken = json_decode($body, true)['access_token'] ?? '';
// The login clears the two login tokens that can no longer sign in, and leaves the personal ones.
$save('dev_tokens_after_login', ['check' => 'access tokens of capture_dev by name, before and after the login'], 0, (string) json_encode(['before' => $before, 'after' => $tokensOf()]));
$dev = [
    'dev_models'     => ['api/v1/models', $dt()],
];
foreach ($dev as $name => [$path, $form]) {
    [$s, $body] = call('POST', $base . $path, $form, null, ['Authorization: Bearer ' . $devToken]);
    $save($name, ['method' => 'POST', 'path' => $path, 'form' => $form, 'auth' => 'bearer of capture_dev'], $s, $body);
}
foreach (['dev_res_list' => 'api/v1/entries-resource?limit=2', 'dev_res_show' => 'api/v1/entries-resource/43'] as $name => $path) {
    [$s, $body] = call('GET', $base . $path, null, null, ['Authorization: Bearer ' . $devToken]);
    $save($name, ['method' => 'GET', 'path' => $path, 'auth' => 'bearer of capture_dev'], $s, $body);
}

// Delivery keys, put straight into the database so their text is fixed. The read key lists two models, the preview key lists
// every model, and two more are expired and revoked. The paths ask for no file field, since the address of a file follows the
// base URL of the site, which differs from one machine to another.
$keys = [
    'read'    => ['hk_' . str_repeat('1', 48), '[1,2]', '["content.read"]', null, null],
    'preview' => ['hk_' . str_repeat('2', 48), null, '["content.preview"]', null, null],
    'expired' => ['hk_' . str_repeat('3', 48), null, '["content.read"]', '2020-01-01 00:00:00', null],
    'revoked' => ['hk_' . str_repeat('4', 48), null, '["content.read"]', null, '2026-01-01 00:00:00'],
];
$addKey = $pdo->prepare('INSERT INTO hyper_api_keys (name, key_hash, prefix, model_ids, scopes, expires_at, revoked_at, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())');
foreach ($keys as $name => [$key, $models, $scopes, $expires, $revoked]) {
    $addKey->execute(["capture $name key", hash('sha256', $key), substr($key, 0, 11), $models, $scopes, $expires, $revoked]);
}
$use = fn (string $name): array => ['Authorization: Bearer ' . $keys[$name][0]];
$content = [
    'content_list'            => ['api/v1/content/article?limit=3&fields=title,views', 'read'],
    'content_page2'           => ['api/v1/content/article?limit=3&page=2&fields=title', 'read'],
    'content_sort_id_desc'    => ['api/v1/content/article?sort=-id&limit=2&fields=title', 'read'],
    'content_by_model_id'     => ['api/v1/content/2?limit=2&fields=sku', 'read'],
    'content_show'            => ['api/v1/content/article/1?fields=title,views,published_at', 'read'],
    'content_show_other_model' => ['api/v1/content/article/38', 'read'],
    'content_model_not_read'  => ['api/v1/content/restricted', 'read'],
    'content_model_missing'   => ['api/v1/content/nothing', 'read'],
    'content_restricted_all'  => ['api/v1/content/restricted', 'preview'],
    'content_limit_too_big'   => ['api/v1/content/article?limit=500', 'read'],
    'content_bad_sort'        => ['api/v1/content/article?sort=nope', 'read'],
    'content_bad_fields'      => ['api/v1/content/article?fields=nope', 'read'],
    'content_bad_populate'    => ['api/v1/content/article?populate=title', 'read'],
    'content_draft_refused'   => ['api/v1/content/article?status=draft', 'read'],
    'content_draft_none'      => ['api/v1/content/article?status=draft', 'preview'],
    'content_slug_no_field'   => ['api/v1/content/article/slug/x', 'read'],
    'content_expired_key'     => ['api/v1/content/article', 'expired'],
    'content_revoked_key'     => ['api/v1/content/article', 'revoked'],
    'content_key_on_staff'    => ['api/v1/entries-resource', 'read'],
    'schema_list'             => ['api/v1/schema', 'read'],
    'schema_article'          => ['api/v1/schema/article', 'read'],
    'schema_not_read'         => ['api/v1/schema/restricted', 'read'],
    'schema_all'              => ['api/v1/schema', 'preview'],
];
foreach ($content as $name => [$path, $who]) {
    [$s, $body] = call('GET', $base . $path, null, null, $use($who));
    $save($name, ['method' => 'GET', 'path' => $path, 'auth' => "$who key"], $s, $body);
}
[$s, $body] = call('GET', $base . 'api/v1/content/article');
$save('content_no_key', ['method' => 'GET', 'path' => 'api/v1/content/article', 'auth' => 'none'], $s, $body);
[$s, $body] = call('GET', $base . 'api/v1/content/article', null, null, ['Authorization: Bearer hk_' . str_repeat('9', 48)]);
$save('content_unknown_key', ['method' => 'GET', 'path' => 'api/v1/content/article', 'auth' => 'a key nobody made'], $s, $body);
// A person with a token reads content through the roles, and a token that only reads models is refused.
[$s, $body] = call('GET', $base . 'api/v1/content/article?limit=2&fields=title', null, null, ['Authorization: Bearer ' . $token]);
$save('content_list_token', ['method' => 'GET', 'path' => 'api/v1/content/article?limit=2&fields=title', 'auth' => 'bearer of capture_admin'], $s, $body);

[$s, $body] = call('GET', $base . 'api/v1/entries-resource');
$save('res_no_token', ['method' => 'GET', 'path' => 'api/v1/entries-resource', 'auth' => 'none'], $s, $body);

foreach ($summary as [$name, $status, $bytes, $rows, $total, $filtered]) {
    echo str_pad($name, 26) . str_pad((string) $status, 5) . str_pad((string) $bytes, 8) . 'rows=' . str_pad((string) ($rows ?? '-'), 4) . "total=$total filtered=$filtered" . PHP_EOL;
}
echo count($summary) . " captures saved to $out\n";
