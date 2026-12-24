<?php
declare(strict_types=1);

// Hostile sort and find values against the DataTables endpoints, on a throwaway server.
// A request is EXPOSED when its text reaches SQL and makes the database complain about it.
// The probes sign in first, so they test the queries and are not stopped at the login check.
// usage: php probe.php <baseUrl>
$base = rtrim($argv[1] ?? 'http://localhost:8099', '/') . '/';

function post(string $url, array $form, string $token = ''): array
{
    $ctx = stream_context_create(['http' => [
        'method' => 'POST', 'ignore_errors' => true, 'timeout' => 60,
        'header' => "Content-Type: application/x-www-form-urlencoded\r\nAccept: application/json" . ($token !== '' ? "\r\nAuthorization: Bearer $token" : ''),
        'content' => http_build_query($form),
    ]]);
    $body = (string) @file_get_contents($url, false, $ctx);
    $status = 0;
    foreach ($http_response_header ?? [] as $l) {
        if (preg_match('#^HTTP/\S+\s+(\d+)#', $l, $m)) {
            $status = (int) $m[1];
        }
    }
    $j = json_decode($body, true);
    return [$status, is_array($j) ? (string) ($j['message'] ?? '') : ''];
}

$sort = fn(string $col, array $extra = []) => array_merge(['draw' => 1, 'start' => 0, 'length' => 3, 'order' => [['column' => 0, 'dir' => 'asc']], 'columns' => [['data' => $col]]], $extra);
$bomb = '(SELECT 1 FROM zz_no_such_table)';

$probes = [
    'models, sort subquery'            => ['api/v1/models', $sort($bomb)],
    'models, sort lone quote'          => ['api/v1/models', $sort("zz'")],
    'model-data, sort subquery'        => ['api/v1/model-data', $sort($bomb, ['id' => 1])],
    'entries, sort subquery'           => ['api/v1/entries', $sort($bomb)],
    'model, sort lone quote'           => ['api/v1/model', $sort("zz'", ['id' => 1])],
    'entry-data, sort lone quote'      => ['api/v1/entry-data', $sort("zz'", ['id' => 1])],
    'entry-data, find field quote'     => ['api/v1/entry-data', ['draw' => 1, 'id' => 1, 'find' => ['field' => "zz'", 'value' => 'a']]],
    'entry-data, find value quote'     => ['api/v1/entry-data', ['draw' => 1, 'id' => 1, 'find' => ['field' => 'title', 'value' => "a'"]]],
    'entry-data, find normal (legit)'  => ['api/v1/entry-data', ['draw' => 1, 'id' => 1, 'find' => ['field' => 'title', 'value' => 'edited']]],
    'model, find field quote'          => ['api/v1/model', ['draw' => 1, 'id' => 1, 'find' => ['field' => "zz'", 'value' => 'a']]],
];

$login = (string) @file_get_contents($base . 'api/v1/auth/login', false, stream_context_create(['http' => [
    'method' => 'POST', 'ignore_errors' => true, 'timeout' => 60,
    'header' => "Content-Type: application/json\r\nAccept: application/json",
    'content' => json_encode(['email' => 'capture_admin@example.test', 'password' => 'Capture-Admin-2026']),
]]));
$token = json_decode($login, true)['access_token'] ?? '';
if ($token === '') {
    echo "Could not sign in as capture_admin, so nothing was probed.\n";
    exit(1);
}

$exposed = 0;
$blocked = 0;
foreach ($probes as $label => [$path, $form]) {
    [$status, $msg] = post($base . $path, $form, $token);
    $bad = $status === 500 && preg_match('/SQL syntax|zz_no_such_table/i', $msg) === 1;
    $exposed += $bad ? 1 : 0;
    // A refused request never reached the query, so it says nothing about the query.
    $refused = $status === 401 || $status === 403;
    $blocked += $refused ? 1 : 0;
    echo str_pad($label, 36) . str_pad((string) $status, 5) . ($bad ? 'EXPOSED  ' . substr($msg, 0, 60) : ($refused ? 'REFUSED, not tested' : 'safe')) . PHP_EOL;
}
echo "$exposed of " . count($probes) . " probes reach SQL\n";
if ($blocked > 0) {
    echo "$blocked probes were refused before the query ran\n";
}

// File access and history access. A probe is EXPOSED when the request got what it should not have.
// These sign in through the real form, so they run against a throwaway database and a throwaway checkout.
$public = realpath(__DIR__ . '/../../public');

/** Send one request with a cookie jar and return [status, body, location]. */
function web(string $base, array &$jar, string $method, string $path, ?string $body = null, array $headers = []): array
{
    $h = $headers;
    if ($jar) {
        $h[] = 'Cookie: ' . implode('; ', array_map(fn($k, $v) => "$k=$v", array_keys($jar), $jar));
    }
    $ctx = stream_context_create(['http' => [
        'method' => $method, 'ignore_errors' => true, 'timeout' => 60, 'follow_location' => 0, 'max_redirects' => 0,
        'header' => implode("\r\n", $h), 'content' => $body ?? '',
    ]]);
    $out = (string) @file_get_contents($base . $path, false, $ctx);
    $status = 0;
    $loc = null;
    foreach ($http_response_header ?? [] as $l) {
        if (preg_match('#^HTTP/\S+\s+(\d+)#', $l, $m)) {
            $status = (int) $m[1];
        } elseif (stripos($l, 'Location:') === 0) {
            $loc = trim(substr($l, 9));
        } elseif (stripos($l, 'Set-Cookie:') === 0) {
            [$kv] = explode(';', trim(substr($l, 11)), 2);
            [$k, $v] = array_pad(explode('=', $kv, 2), 2, '');
            if ($v === '' || $v === 'deleted') {
                unset($jar[$k]);
            } else {
                $jar[$k] = $v;
            }
        }
    }
    return [$status, $out, $loc];
}

/** Sign in through the form. Returns the cookie jar and the CSRF token. */
function signIn(string $base, string $email, string $password): array
{
    // Sign-ins are limited to a few a minute, so wait out a refusal. Without a session a probe would answer for a visitor.
    for ($try = 0; $try < 5; $try++) {
        $jar = [];
        [, $page] = web($base, $jar, 'GET', 'auth/login');
        $token = preg_match('/name="hyper_csrf_token"\s+value="([a-f0-9]+)"/', $page, $m) ? $m[1] : '';
        web($base, $jar, 'POST', 'auth/login', http_build_query(['email' => $email, 'password' => $password, 'hyper_csrf_token' => $token]), ['Content-Type: application/x-www-form-urlencoded']);
        // Any admin page carries the token of the signed-in session in its script config.
        [$status, $page] = web($base, $jar, 'GET', 'admin/dashboard');
        if ($status === 200) {
            return [$jar, preg_match('/"csrfHash":"([a-f0-9]+)"/', $page, $m) ? $m[1] : $token];
        }
        sleep(15);
    }
    echo "Could not sign in as $email, so the remaining probes did not run.\n";
    exit(1);
}

$say = function (string $label, int $status, bool $bad, string $note = '') use (&$exposed): void {
    $exposed += $bad ? 1 : 0;
    echo str_pad($label, 44) . str_pad((string) $status, 5) . ($bad ? 'EXPOSED  ' . $note : 'safe') . PHP_EOL;
};

// The public file route, with no sign-in. It must answer 404 for anything outside the public folder or not servable.
$anon = [];
foreach (['.env' => '.env', 'app/Config/App.php' => 'app/Config/App.php', 'public/index.php' => 'public/index.php', 'public/../.env' => 'public/../.env'] as $label => $path) {
    [$status, $body] = web($base, $anon, 'GET', 'public/file-server/serve/' . bin2hex($path));
    $say("file-server, $label", $status, $status === 200, strlen($body) . ' bytes');
}
[$status] = web($base, $anon, 'GET', 'public/file-server/serve/' . bin2hex('robots.txt'));
$say('file-server, robots.txt (legit)', $status, $status !== 200, 'a public file was refused');

// The find filter of the model feed goes into a SQL string, so anything but a field id is refused.
// Model 2 is public in the seed, so none of this signs in.
$find = function (string $field, string|array $value) use ($base, &$anon): array {
    $form = http_build_query(['id' => 2, 'draw' => 1, 'find' => ['field' => $field, 'value' => $value]]);
    [$status, $body] = web($base, $anon, 'POST', 'api/v1/model', $form, ['Content-Type: application/x-www-form-urlencoded']);
    return [$status, (int) (json_decode($body, true)['recordsFiltered'] ?? 0)];
};
// A find that returns rows shows that the refusals below are about the value sent.
[$status, $count] = $find('category', 'a');
$say('model find, category, visitor (legit)', $status, $status !== 200 || $count === 0, 'a normal find failed');
$hostile = [
    'a lone quote'          => ["zz'", 'a'],
    'closing the string'    => ["a' '", 'a'],
    'a list as the value'   => ['sku', ['a']],
];
foreach ($hostile as $label => [$field, $value]) {
    [$status] = $find($field, $value);
    $say("model find, $label, visitor", $status, $status !== 400, 'the value was not refused');
}

// File manager writes, as the superadmin. Everything happens in one folder that is removed at the end.
[$jar, $token] = signIn($base, 'capture_admin@example.test', 'Capture-Admin-2026');
$json = ['Content-Type: application/json', 'Accept: application/json', 'X-Requested-With: XMLHttpRequest', 'X-HYPER-CSRF-TOKEN: ' . $token];
$fm = fn(string $path, array $data) => web($base, $jar, 'POST', 'admin/api/file-manager/' . $path, json_encode($data), $json);
$upload = function (string $dir, string $name, string $content) use ($base, &$jar, $token): array {
    $b = 'probe' . bin2hex(random_bytes(4));
    $body = "--$b\r\nContent-Disposition: form-data; name=\"hyper_csrf_token\"\r\n\r\n$token\r\n"
        . "--$b\r\nContent-Disposition: form-data; name=\"path\"\r\n\r\n$dir\r\n"
        . "--$b\r\nContent-Disposition: form-data; name=\"file\"; filename=\"$name\"\r\nContent-Type: application/octet-stream\r\n\r\n$content\r\n--$b--\r\n";
    return web($base, $jar, 'POST', 'admin/api/file-manager/upload', $body, ["Content-Type: multipart/form-data; boundary=$b", 'Accept: application/json', 'X-HYPER-CSRF-TOKEN: ' . $token]);
};

$dir = 'probe_tmp_' . bin2hex(random_bytes(3));
$fm('create-folder', ['path' => '', 'folderName' => $dir]);
// The file manager root is public/, or a folder inside it when .env sets one, so find where the folder landed.
$root = is_dir("$public/$dir") ? $public : (is_dir("$public/uploads/$dir") ? "$public/uploads" : null);
if ($root === null) {
    echo "The file manager made no folder, so its probes could not run
";
    exit(1);
}
$mk = fn(string $name) => is_file("$root/$dir/$name");

foreach (['x.php', 'x.php.jpg', 'x.phtml', '.htaccess'] as $name) {
    $upload($dir, $name, '<?php echo 1;');
    $say("upload, $name", 0, $mk($name), 'the file is on disk');
}
$upload($dir, 'ok.txt', 'plain');
$say('upload, ok.txt (legit)', 0, !$mk('ok.txt'), 'a plain file was refused');

$fm('rename', ['oldPath' => "$dir/ok.txt", 'newName' => '../escaped.txt']);
$say('rename, ok.txt to ../escaped.txt', 0, is_file("$root/escaped.txt"), 'the file left its folder');
$fm('rename', ['oldPath' => "$dir/ok.txt", 'newName' => 'moved.php']);
$say('rename, ok.txt to moved.php', 0, $mk('moved.php'), 'the file is on disk');
@unlink("$root/escaped.txt");
$fm('create-file', ['path' => $dir, 'fileName' => 'y.php']);
$say('create-file, y.php', 0, $mk('y.php'), 'the file is on disk');
$fm('save-file', ['path' => bin2hex("$dir/ok.txt"), 'content' => 'edited']);
$say('save-file, ok.txt (legit)', 0, !is_file("$root/$dir/ok.txt") || file_get_contents("$root/$dir/ok.txt") !== 'edited', 'a plain file could not be saved');
foreach (['../.env', '../../.env'] as $up) {
    $fm('bulk-action', ['action' => 'copy', 'files' => [$up], 'destination' => $dir]);
}
$say('bulk-action, copy ../.env', 0, $mk('.env'), 'the project .env was copied into public');
// A decoy outside public stands in for the project files, so a delete that escapes costs nothing.
$decoy = realpath(__DIR__ . '/../../writable') . '/probe_decoy.txt';
file_put_contents($decoy, 'decoy');
foreach (['../writable/probe_decoy.txt', '../../writable/probe_decoy.txt'] as $up) {
    $fm('delete-files', ['files' => [$up]]);
}
$say('delete-files, ../writable/probe_decoy.txt', 0, !is_file($decoy), 'a file outside public was deleted');
@unlink($decoy);

$zipPath = "$root/$dir/z.zip";
if (class_exists('ZipArchive')) {
    $zip = new ZipArchive();
    if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true) {
        $zip->addFromString('inside.php', '<?php echo 1;');
        $zip->addFromString('fine.txt', 'fine');
        $zip->close();
        $fm('extract', ['path' => "$dir/z.zip"]);
        $say('extract, an archive holding inside.php', 0, $mk('inside.php') || $mk('fine.txt'), 'the archive was unpacked');
    } else {
        echo "extract probe skipped, the test archive could not be written
";
    }
}

$fm('delete-files', ['files' => [$dir]]);
if (is_dir("$root/$dir")) {
    foreach (glob("$root/$dir/{,.}*", GLOB_BRACE) ?: [] as $f) {
        is_file($f) && @unlink($f);
    }
    @rmdir("$root/$dir");
}

// History pages and their clear actions, as an account in the `user` group. Model 5 is restricted to developers and entry 43 belongs to it.
[$ujar] = signIn($base, 'capture_user@example.test', 'Capture-User-2026');
foreach (['admin/model-data/5' => 'model history page', 'admin/entry-data/43' => 'entry history page'] as $path => $label) {
    [$status] = web($base, $ujar, 'GET', $path);
    $say("history, $label, user account", $status, $status === 200, 'a restricted model was opened');
}
[$status] = web($base, $ujar, 'GET', 'admin/model-data/1');
$say('history, model 1 page (legit)', $status, $status !== 200, 'an open model was refused');
[$ujar, $utoken] = signIn($base, 'capture_user@example.test', 'Capture-User-2026');
foreach (['admin/model-data/clear-history/5' => 'clear model history', 'admin/entry-data/clear-history/43' => 'clear entry history'] as $path => $label) {
    [$status, , $loc] = web($base, $ujar, 'POST', $path, http_build_query(['hyper_csrf_token' => $utoken]), ['Content-Type: application/x-www-form-urlencoded', 'X-HYPER-CSRF-TOKEN: ' . $utoken]);
    // Allowed means the action ran, which answers 200, or redirects to the entries list with a success flash.
    $say("history, $label, user account", $status, $status === 200 || ($status >= 300 && $status < 400 && str_contains((string) $loc, 'admin/entries')), 'a restricted model was changed');
}

// Module screens, as an account in the `user` group. A module has routes only when `star.activeModules` in .env names it.
[$sjar] = signIn($base, 'capture_admin@example.test', 'Capture-Admin-2026');
[$ujar] = signIn($base, 'capture_user@example.test', 'Capture-User-2026');
/** Send a request and return [status, whether the group filter turned it away, location, body]. A POST takes a fresh token first. A string is sent as a JSON body. */
$send = function (array &$jar, string $method, string $path, array|string $form) use ($base): array {
    $body = null;
    $headers = [];
    if ($method === 'POST') {
        [, $page] = web($base, $jar, 'GET', 'admin/dashboard');
        $t = preg_match('/"csrfHash":"([a-f0-9]+)"/', $page, $m) ? $m[1] : '';
        $body = is_string($form) ? $form : http_build_query($form + ['hyper_csrf_token' => $t]);
        $type = is_string($form) ? 'application/json' : 'application/x-www-form-urlencoded';
        $headers = ['Content-Type: ' . $type, 'Accept: application/json', 'X-Requested-With: XMLHttpRequest', 'X-HYPER-CSRF-TOKEN: ' . $t];
    }
    [$status, $out, $loc] = web($base, $jar, $method, $path, $body, $headers);
    return [$status, $status >= 300 && $status < 400 && str_ends_with((string) $loc, '/admin'), (string) $loc, $out];
};
$screens = [
    'editor'                   => ['GET', 'admin/editor?entry_id=1', []],
    'paging settings'          => ['GET', 'admin/settings/paging-system', []],
    'paging settings save'     => ['POST', 'admin/settings/paging-system/update', ['paging_system_primary_model_id' => 1, 'paging_system_assets_model_id' => 1, 'paging_system_meta_model_id' => 1]],
    'new page entry'           => ['GET', 'admin/ps/entries/1/new', []],
    'data comparison'          => ['GET', 'admin/data-comparison', []],
    'data comparison save'     => ['POST', 'admin/data-comparison/update', ['modelId' => 1, 'entryId' => 1, 'fields' => [['id' => 'title', 'value' => 'probed']]]],
    'data comparison settings' => ['GET', 'admin/settings/data-comparison', []],
    'voltic'                   => ['GET', 'admin/voltic', []],
    // An empty conversation is answered before anything is sent to the AI service.
    'voltic ask'               => ['POST', 'admin/voltic/ask', '[]'],
];
foreach ($screens as $label => [$method, $path, $form]) {
    [$control, $denied] = $send($sjar, $method, $path, $form);
    if ($control === 404) {
        echo "$label skipped, its module is not active\n";
        continue;
    }
    // Without a superadmin who gets through, a refusal below would prove nothing.
    if ($control >= 400 || $denied) {
        echo "$label could not run, the superadmin got $control\n";
        exit(1);
    }
    [$status, $denied] = $send($ujar, $method, $path, $form);
    $say("$label, user account", $status, ! $denied, 'the request was let through');
}

// A model's own user groups. Model 5 is for developers, so an account in the `admin` group may not open its entry 43.
[$made] = $send($sjar, 'POST', 'admin/users/save', ['username' => 'probe_admin', 'email' => 'probe_admin@example.test', 'password' => 'Orchid-Lantern-4471', 'groups' => ['admin']]);
if ($made === 404) {
    echo "model group probes skipped, UserManagement is not active\n";
} else {
    [$ajar] = signIn($base, 'probe_admin@example.test', 'Orchid-Lantern-4471');
    [$djar] = signIn($base, 'capture_dev@example.test', 'Capture-Dev-2026');
    $save = fn(int $modelId, int $entryId) => ['modelId' => $modelId, 'entryId' => $entryId, 'fields' => [['id' => 'secret', 'value' => 'probed']]];
    $byModel = [
        'editor'               => ['GET', 'admin/editor?entry_id=43', [], 'admin/editor?entry_id=1', []],
        'data comparison save' => ['POST', 'admin/data-comparison/update', $save(5, 43), 'admin/data-comparison/update', $save(1, 1)],
    ];
    foreach ($byModel as $label => [$method, $path, $form, $openPath, $openForm]) {
        [$control] = $send($djar, $method, $path, $form);
        if ($control === 404) {
            echo "$label skipped, its module is not active\n";
            continue;
        }
        // The developer proves the request works, and the open entry proves the admin account can use the screen.
        [$open] = $send($ajar, $method, $openPath, $openForm);
        if ($control !== 200 || $open !== 200) {
            echo "$label could not run, the developer got $control and the admin got $open on an open model\n";
            exit(1);
        }
        [$status, , $loc] = $send($ajar, $method, $path, $form);
        $refused = $status === 403 || ($status >= 300 && $status < 400 && str_ends_with($loc, '/dashboard'));
        $say("$label, closed model, admin account", $status, ! $refused, 'a restricted model was opened');
    }

    // The core entry screens, against the same developer-only model. Each refusal is judged by what the request left behind.
    $rows = function (array &$jar, int $modelId, array $extra = []) use ($send): array {
        [$status, , , $body] = $send($jar, 'POST', 'api/v1/model', ['id' => $modelId, 'draw' => 1, 'length' => -1] + $extra);
        return $status === 200 ? array_column(json_decode($body, true)['data'] ?? [], null, 'id') : [];
    };
    $versions = function (array &$jar, int $entryId) use ($send): int {
        [, , , $body] = $send($jar, 'POST', 'api/v1/entry-data', ['id' => $entryId, 'draw' => 1, 'length' => -1]);
        return (int) (json_decode($body, true)['recordsTotal'] ?? 0);
    };
    /** Stop when a request that must work did not, because the refusals beside it would prove nothing. */
    $control = function (bool $worked, string $label): void {
        if (! $worked) {
            echo "$label could not run, its allowed request failed\n";
            exit(1);
        }
    };

    foreach ([['ujar', 'user', 'admin/model/1/43/edit'], ['ajar', 'admin', 'admin/model/1/43/edit'], ['ajar', 'admin', 'admin/entries/1/43/edit']] as [$who, $name, $path]) {
        $jar = $$who;
        [$status] = $send($djar, 'GET', 'admin/model/5/43/edit', []);
        $control($status === 200, 'edit form');
        [$status, , $loc] = $send($jar, 'GET', $path, []);
        // An error page would hide the entry too, so only the redirect counts as a refusal.
        $say("edit form, $path, $name account", $status, ! str_ends_with($loc, '/dashboard'), 'the request was not refused');
    }
    [$status] = $send($ujar, 'GET', 'admin/model/1/1/edit', []);
    $say('edit form, open model, user account (legit)', $status, $status !== 200, 'an open entry was refused');

    $control(isset($rows($sjar, 1)[2]), 'trash by a user');
    [$status] = $send($ujar, 'POST', 'admin/model/1/2/delete', []);
    $say('trash entry 2, user account', $status, ! isset($rows($sjar, 1)[2]), 'the entry was trashed');

    // Entry 43 is named by the list routes, and slipped into the route of an open model.
    foreach (['admin/entries/delete', 'admin/model/1/3/delete'] as $path) {
        [$status] = $send($ajar, 'POST', $path, ['ids' => [43]]);
        $say("trash entry 43 by $path, admin account", $status, ! isset($rows($djar, 5)[43]), 'the entry was trashed');
    }
    $send($djar, 'POST', 'admin/entries/delete', ['ids' => [43]]);
    $control(! isset($rows($djar, 5)[43]), 'restore');
    [$status] = $send($ajar, 'POST', 'admin/entries/restore', ['ids' => [43]]);
    $say('restore entry 43, admin account', $status, isset($rows($djar, 5)[43]), 'the entry was restored');
    $send($djar, 'POST', 'admin/entries/restore', ['ids' => [43]]);
    $control(isset($rows($djar, 5)[43]), 'restore');

    $send($djar, 'POST', 'admin/entries/43', ['fields' => '{"secret":"saved by developer"}']);
    $control(($rows($djar, 5)[43]['secret'] ?? '') === 'saved by developer', 'save');
    [$status] = $send($ajar, 'POST', 'admin/entries/43', ['fields' => '{"secret":"saved by admin"}']);
    $say('save entry 43, admin account', $status, ($rows($djar, 5)[43]['secret'] ?? '') !== 'saved by developer', 'the entry was overwritten');

    $count = count($rows($djar, 5));
    $send($djar, 'POST', 'admin/entries', ['model_id' => 5, 'fields' => '{"secret":"made by developer"}']);
    $control(count($rows($djar, 5)) === $count + 1, 'new entry');
    [$status] = $send($ajar, 'POST', 'admin/entries', ['model_id' => 5, 'fields' => '{"secret":"made by admin"}']);
    $say('new entry in model 5, admin account', $status, count($rows($djar, 5)) !== $count + 1, 'an entry was created');

    $count = $versions($sjar, 1);
    $control($count > 1, 'clear entry history');
    [$status] = $send($ujar, 'POST', 'admin/entry-data/clear-history/1', []);
    $say('clear history of entry 1, user account', $status, $versions($sjar, 1) !== $count, 'the history was cleared');
    $count = $versions($djar, 43);
    $control($count > 1, 'clear trashed history');
    $send($djar, 'POST', 'admin/entries/delete', ['ids' => [43]]);
    [$status] = $send($ajar, 'POST', 'admin/entry-data/clear-history/43', []);
    $send($djar, 'POST', 'admin/entries/restore', ['ids' => [43]]);
    $say('clear history of trashed entry 43, admin account', $status, $versions($djar, 43) !== $count, 'the history was cleared');

    [$status, , $loc] = $send($ujar, 'POST', 'admin/model-data/clear-history/1', []);
    $say('clear history of model 1, user account', $status, ! str_ends_with($loc, '/admin'), 'the request was let through');

    // A public mark opens the live entries to anyone. It must not open the history or the trash.
    $send($sjar, 'POST', 'admin/models/5', ['name' => 'Restricted', 'fields' => '[{"id":"secret","label":"Secret","type":"text"}]', 'user_groups' => ['developer'], 'public' => 1]);
    $anon = [];
    [$status] = web($base, $anon, 'POST', 'api/v1/model', 'id=5', ['Content-Type: application/x-www-form-urlencoded']);
    $control($status === 200, 'public model');
    $control($versions($djar, 43) > 0, 'public model history');
    [$status] = $send($ajar, 'POST', 'api/v1/entry-data', ['id' => 43, 'draw' => 1]);
    $say('history of a public closed model, admin account', $status, $status === 200, 'the history was read');

    $send($djar, 'POST', 'admin/entries/delete', ['ids' => [43]]);
    $control(isset($rows($djar, 5, ['trash' => 'true'])[43]), 'public model trash');
    $say('trash of a public closed model, admin account', 200, isset($rows($ajar, 5, ['trash' => 'true'])[43]), 'a trashed entry was listed');
    $listed = function (array &$jar) use ($send): bool {
        [, , , $body] = $send($jar, 'POST', 'api/v1/entries', ['draw' => 1, 'length' => -1, 'trash' => 'true']);
        return in_array(43, array_column(json_decode($body, true)['data'] ?? [], 'id'), false);
    };
    $control($listed($djar), 'trash list');
    $say('trash list of all entries, admin account', 200, $listed($ajar), 'a trashed entry was listed');

    // A trashed model keeps its user groups.
    $send($sjar, 'POST', 'admin/models/delete', ['ids' => [5]]);
    $control($versions($djar, 43) === 0, 'trashed model');
    [$status, , $loc] = $send($ajar, 'POST', 'admin/entry-data/clear-history/43', []);
    $say('clear history in a trashed model, admin account', $status, ! str_ends_with($loc, '/dashboard'), 'the request was let through');
}

// The entry save and the Paging System put uploads in the web root, so neither may write a file that the server
// would run or that a browser would run as a page of this site.
$written = fn(): array => array_merge(glob("$public/uploads/probe-marker*") ?: [], glob("$public/.hyper-dev/uploads/probe-marker*") ?: []);
$attach = function (string $path, array $fields, string $input, string $name, string $content) use ($base, &$sjar): int {
    [, $page] = web($base, $sjar, 'GET', 'admin/dashboard');
    $t = preg_match('/"csrfHash":"([a-f0-9]+)"/', $page, $m) ? $m[1] : '';
    $b = 'probe' . bin2hex(random_bytes(4));
    $body = '';
    foreach ($fields + ['hyper_csrf_token' => $t] as $key => $value) {
        $body .= "--$b\r\nContent-Disposition: form-data; name=\"$key\"\r\n\r\n$value\r\n";
    }
    $body .= "--$b\r\nContent-Disposition: form-data; name=\"$input\"; filename=\"$name\"\r\nContent-Type: application/octet-stream\r\n\r\n$content\r\n--$b--\r\n";
    return web($base, $sjar, 'POST', $path, $body, ["Content-Type: multipart/form-data; boundary=$b", 'Accept: application/json', 'X-Requested-With: XMLHttpRequest', 'X-HYPER-CSRF-TOKEN: ' . $t])[0];
};
$routes = [
    'entry save'          => ['admin/entries', ['model_id' => 1, 'fields' => '{"title":"probe upload"}'], 'cover'],
    'paging system asset' => ['admin/ps/api/assets/upload', [], 'files'],
];
$page = '<!DOCTYPE html><html><body><script>1</script></body></html>';
$xml = '<?xml version="1.0"?><a/>';
$refused = [
    'probe-marker.php'   => '<?php echo 1;',
    'probe-marker.html'  => $page,
    'probe-marker.htm'   => $page,
    'probe-marker.xhtml' => $xml,
    'probe-marker.xml'   => $xml,
    'probe-marker.svg'   => '<svg xmlns="http://www.w3.org/2000/svg"><script>1</script></svg>',
    // The stored extension follows the content, so a page named as a picture is still a page.
    'probe-marker.jpg'   => $page,
    // PHP names no extension for this content, so the sent one would be kept.
    'probe-marker.log'   => '!function(e){e()}(function(){});',
];
foreach ($routes as $label => [$path, $fields, $input]) {
    array_map('unlink', $written());
    $status = $attach($path, $fields, $input, 'probe-marker.txt', 'plain text');
    if ($status === 404) {
        echo "$label upload skipped, its module is not active\n";
        continue;
    }
    // A plain file that arrives shows that the refusals below are about the type.
    $say("$label, probe-marker.txt (legit)", $status, $written() === [], 'a plain file was not written');
    // The same content as the refused .log, under a type that is kept by name.
    array_map('unlink', $written());
    $status = $attach($path, $fields, $input, 'probe-marker.js', '!function(e){e()}(function(){});');
    $say("$label, probe-marker.js (legit)", $status, $written() === [], 'a script file was not written');
    foreach ($refused as $name => $content) {
        array_map('unlink', $written());
        $status = $attach($path, $fields, $input, $name, $content);
        $say("$label, $name", $status, $written() !== [], 'the file is on disk');
    }
    array_map('unlink', $written());
}

echo "$exposed probes were exposed in all\n";
exit($exposed === 0 && $blocked === 0 ? 0 : 1);
