<?php
// CLI-only: this suite is destructive (it creates/deletes test.sqlite and
// fixture files), so refuse to run under any web SAPI — even if the web
// server is misconfigured to execute tests.php directly and neither the
// cli-server guard in index.php nor .htaccess gets a chance to block it.
if (php_sapi_name() !== 'cli') {
    http_response_code(404);
    exit('Not Found');
}

/**
 * Writer Test Suite
 * Run: php tests.php
 * Spins up its own test server on port 8091 using test.sqlite
 * (never touches writer.sqlite).
 *
 * Unit groups run in-process: WRITER_TESTING is defined before
 * index.php is required, so its bootstrap returns before
 * initDatabase()/session/dispatch.
 */

error_reporting(E_ALL & ~E_DEPRECATED);
define('WRITER_TESTING', true);

$TEST_PORT = 8091;
$TEST_DB = __DIR__ . '/test.sqlite';
$TEST_SETUP_TOKEN_FILE = __DIR__ . '/setup-token.txt';
$BASE = "http://localhost:$TEST_PORT";
$passed = 0;
$failed = 0;
$skipped = 0;

// Clean previous test DB
@unlink($TEST_DB);
@unlink($TEST_DB . '-wal');
@unlink($TEST_DB . '-shm');
// Preserve any pre-existing setup token; the test server must generate a
// fresh one beside the test DB (same directory) on first boot.
$setupTokenBackup = is_file($TEST_SETUP_TOKEN_FILE) ? file_get_contents($TEST_SETUP_TOKEN_FILE) : null;
@unlink($TEST_SETUP_TOKEN_FILE);
putenv("WRITER_DB_PATH=$TEST_DB");
$_ENV['WRITER_DB_PATH'] = $TEST_DB;

require __DIR__ . '/index.php';

// Start a dedicated test server (HTTP groups: full bootstrap)
$serverCmd = sprintf(
    'WRITER_DB_PATH=%s php -S localhost:%d -t %s %s/index.php',
    escapeshellarg($TEST_DB),
    $TEST_PORT,
    escapeshellarg(__DIR__),
    escapeshellarg(__DIR__)
);
$serverProc = proc_open($serverCmd, [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
if (!$serverProc) {
    echo "Failed to start test server.\n";
    exit(1);
}
register_shutdown_function(function () use ($serverProc, $TEST_DB, $TEST_SETUP_TOKEN_FILE, $setupTokenBackup) {
    proc_terminate($serverProc);
    proc_close($serverProc);
    @unlink($TEST_SETUP_TOKEN_FILE);
    if ($setupTokenBackup !== null) {
        file_put_contents($TEST_SETUP_TOKEN_FILE, $setupTokenBackup);
        @chmod($TEST_SETUP_TOKEN_FILE, 0600);
    }
    @unlink($TEST_DB);
    @unlink($TEST_DB . '-wal');
    @unlink($TEST_DB . '-shm');
});
$ready = false;
for ($i = 0; $i < 50; $i++) {
    $sock = @fsockopen('localhost', $TEST_PORT, $errno, $errstr, 0.1);
    if ($sock) {
        fclose($sock);
        $ready = true;
        break;
    }
    usleep(100_000);
}
if (!$ready) {
    echo "Test server failed to start on port $TEST_PORT.\n";
    exit(1);
}

// ─── HARNESS ───────────────────────────────────────────────

function colorGreen(string $s): string
{
    return "\033[32m" . $s . "\033[0m";
}

function colorRed(string $s): string
{
    return "\033[31m" . $s . "\033[0m";
}

function colorYellow(string $s): string
{
    return "\033[33m" . $s . "\033[0m";
}

function group(string $name): void
{
    echo "\n### {$name} ###\n";
}

function pass(string $msg): void
{
    global $passed;
    $passed++;
    echo '  ' . colorGreen('PASS') . ' ' . $msg . "\n";
}

function fail(string $msg, string $detail = ''): void
{
    global $failed;
    $failed++;
    echo '  ' . colorRed('FAIL') . ' ' . $msg . "\n";
    if ($detail !== '') {
        echo '    ' . colorRed($detail) . "\n";
    }
}

function skip(string $msg): void
{
    global $skipped;
    $skipped++;
    echo '  ' . colorYellow('SKIP') . ' ' . $msg . "\n";
}

function assertSame($expected, $actual, string $msg): void
{
    if ($expected === $actual) {
        pass($msg);
    } else {
        fail($msg, 'expected: ' . var_export($expected, true) . "\n    actual:   " . var_export($actual, true));
    }
}

function assertTrue($cond, string $msg): void
{
    if ($cond) {
        pass($msg);
    } else {
        fail($msg, 'expected: true' . "\n    actual:   false");
    }
}

function assertContains(string $needle, string $haystack, string $msg): void
{
    if (str_contains($haystack, $needle)) {
        pass($msg);
    } else {
        fail($msg, 'missing substring: ' . var_export($needle, true));
    }
}

function assertNotContains(string $needle, string $haystack, string $msg): void
{
    if (!str_contains($haystack, $needle)) {
        pass($msg);
    } else {
        fail($msg, 'unexpected substring: ' . var_export($needle, true));
    }
}

/**
 * HTTP request against the test server.
 * opts: json (array), form (array), headers (string[]), cookie (jar path)
 * returns: status, headers (assoc, lowercase), body, json (decoded or null)
 */
function req(string $method, string $path, array $opts = []): array
{
    global $BASE;
    $ch = curl_init($BASE . $path);
    $headers = [];
    foreach ($opts['headers'] ?? [] as $k => $v) {
        $headers[] = is_int($k) ? $v : "$k: $v";
    }
    $payload = null;

    if (isset($opts['json'])) {
        $payload = json_encode($opts['json']);
        $headers[] = 'Content-Type: application/json';
    } elseif (isset($opts['raw'])) {
        $payload = $opts['raw'];
    } elseif (isset($opts['form'])) {
        $payload = http_build_query($opts['form']);
        $headers[] = 'Content-Type: application/x-www-form-urlencoded';
    }

    $curlOpts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_FOLLOWLOCATION => false,
    ];
    if ($method === 'HEAD') {
        $curlOpts[CURLOPT_NOBODY] = true;
    } else {
        $curlOpts[CURLOPT_CUSTOMREQUEST] = $method;
    }
    if (!empty($opts['cookie'])) {
        $curlOpts[CURLOPT_COOKIEFILE] = $opts['cookie'];
        $curlOpts[CURLOPT_COOKIEJAR] = $opts['cookie'];
    }
    if ($payload !== null) {
        $curlOpts[CURLOPT_POSTFIELDS] = $payload;
    }
    if ($headers) {
        $curlOpts[CURLOPT_HTTPHEADER] = $headers;
    }
    curl_setopt_array($ch, $curlOpts);

    $raw = curl_exec($ch);
    if ($raw === false) {
        curl_close($ch);
        return ['status' => 0, 'headers' => [], 'body' => '', 'json' => null];
    }
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $headerSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);

    $headerBlock = substr($raw, 0, $headerSize);
    $body = substr($raw, $headerSize);
    $headersAssoc = [];
    foreach (explode("\r\n", $headerBlock) as $line) {
        if (str_contains($line, ':')) {
            [$k, $v] = explode(':', $line, 2);
            $headersAssoc[strtolower(trim($k))] = trim($v);
        }
    }

    return [
        'status' => $status,
        'headers' => $headersAssoc,
        'body' => $body,
        'json' => json_decode($body, true),
    ];
}

function newSession(): string
{
    return tempnam(sys_get_temp_dir(), 'writer_test_');
}

/** Extract the _csrf hidden input value from an HTML page. */
function csrfFrom(string $html): string
{
    if (preg_match('/name="_csrf"\s+value="([^"]+)"/', $html, $m)) {
        return $m[1];
    }
    if (preg_match('/value="([^"]+)"\s+name="_csrf"/', $html, $m)) {
        return $m[1];
    }
    return '';
}

/** Log in over the web form; returns the cookie jar, CSRF token, and responses. */
function webLogin(string $password, string $user = 'admin', string $ip = ''): array
{
    $jar = newSession();
    $headers = $ip !== '' ? ['X-Real-IP' => $ip] : [];
    $get = req('GET', '/login', ['cookie' => $jar, 'headers' => $headers]);
    $csrf = csrfFrom($get['body']);
    $post = req('POST', '/login', [
        'cookie' => $jar,
        'headers' => $headers,
        'form' => ['_csrf' => $csrf, 'username' => $user, 'password' => $password],
    ]);
    // Note: the CSRF token rotates on login, so $csrf is the pre-login token;
    // use freshCsrf($jar) for authenticated form posts.
    return ['jar' => $jar, 'csrf' => $csrf, 'preCsrf' => $csrf, 'get' => $get, 'post' => $post];
}

/** Current (post-login) CSRF token from an authenticated page. */
function freshCsrf(string $jar): string
{
    $page = req('GET', '/settings', ['cookie' => $jar]);
    return csrfFrom($page['body']);
}

function summary(): never
{
    global $passed, $failed, $skipped;
    $bar = str_repeat('=', 80);
    $total = $passed + $failed + $skipped;
    echo "\n{$bar}\n";
    echo colorGreen("{$passed} PASSED.") . ' ' . ($failed > 0 ? colorRed("{$failed} FAILED.") : "{$failed} FAILED.") . ' ' . colorYellow("{$skipped} SKIP.") . "\n";
    echo "TOTAL: {$total} TEST CASES.\n";
    echo "{$bar}\n";
    exit($failed > 0 ? 1 : 0);
}

echo "Writer Test Suite\n";
echo str_repeat('-', 40) . "\n";

// ─── HEALTH ────────────────────────────────────────────────
group('Health Check');

$r = req('GET', '/api/health');
assertSame(200, $r['status'], 'GET /api/health returns 200');
assertSame('ok', $r['json']['status'] ?? null, 'health status is "ok"');
assertTrue(
    is_string($r['json']['timestamp'] ?? null)
        && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}/', $r['json']['timestamp']) === 1,
    'health timestamp is ISO 8601'
);
assertSame('application/json', $r['headers']['content-type'] ?? null, 'health returns JSON content type');

// ─── SENSITIVE FILES ───────────────────────────────────────
group('Sensitive Files');

$bakBackup = is_file(__DIR__ . '/writer.sqlite.bak') ? file_get_contents(__DIR__ . '/writer.sqlite.bak') : null;
file_put_contents(__DIR__ . '/writer.sqlite.bak', 'x');
$r = req('GET', '/writer.sqlite.bak');
assertSame(404, $r['status'], '.sqlite.bak is not served');
if ($bakBackup === null) {
    unlink(__DIR__ . '/writer.sqlite.bak');
} else {
    file_put_contents(__DIR__ . '/writer.sqlite.bak', $bakBackup);
}

file_put_contents(__DIR__ . '/guard.sqlite-wal', 'x');
$r = req('GET', '/guard.sqlite-wal');
assertSame(404, $r['status'], 'a sqlite WAL sidecar is not served');
unlink(__DIR__ . '/guard.sqlite-wal');

file_put_contents(__DIR__ . '/guard.sqlite-shm', 'x');
$r = req('GET', '/guard.sqlite-shm');
assertSame(404, $r['status'], 'a sqlite SHM sidecar is not served');
unlink(__DIR__ . '/guard.sqlite-shm');

$r = req('GET', '/tests.php');
assertSame(404, $r['status'], 'tests.php is not served');

$importBackup = is_file(__DIR__ . '/import.php') ? file_get_contents(__DIR__ . '/import.php') : null;
file_put_contents(__DIR__ . '/import.php', '<?php // temp');
$r = req('GET', '/import.php');
assertSame(404, $r['status'], 'import.php is not served');
if ($importBackup === null) {
    unlink(__DIR__ . '/import.php');
} else {
    file_put_contents(__DIR__ . '/import.php', $importBackup);
}

$envBackup = is_file(__DIR__ . '/.env') ? file_get_contents(__DIR__ . '/.env') : null;
file_put_contents(__DIR__ . '/.env', 'SESSION_KEY=x');
$r = req('GET', '/.env');
assertSame(404, $r['status'], '.env is not served');
if ($envBackup === null) {
    unlink(__DIR__ . '/.env');
} else {
    file_put_contents(__DIR__ . '/.env', $envBackup);
}

$r = req('GET', '/storage/data/posts.json');
assertSame(404, $r['status'], 'storage/data is not served');

// Exposed-file blocklist: create each fixture for real so a 404 proves the
// guard blocked an existing file, not merely that the file was absent.
// Existing files are backed up and restored.
$guardFixtures = [
    // [relative path, label]
    ['writer.sqlite-journal', 'a sqlite journal sidecar is not served'],
    ['guard-test.zip', 'a zip archive is not served'],
    ['guard-test.tar.gz', 'a tar.gz archive is not served'],
    ['docs/guard-test.json', 'a json file under docs/ is not served'],
    ['docs/guard-test.md', 'a markdown file under docs/ is not served'],
    ['.env.local', '.env.local is not served'],
    ['.env.production', '.env.production is not served'],
    ['guard-test.php~', 'an editor backup (~) is not served'],
    ['guard-test.php.swp', 'a vim swap file (.swp) is not served'],
    ['guard-test.php.orig', 'a merge leftover (.orig) is not served'],
    ['bare.config.json', 'bare.config.json is not served'],
];
foreach ($guardFixtures as [$rel, $label]) {
    $abs = __DIR__ . '/' . $rel;
    $backup = is_file($abs) ? file_get_contents($abs) : null;
    file_put_contents($abs, 'guard-fixture');
    $r = req('GET', '/' . $rel);
    assertSame(404, $r['status'], $label);
    assertNotContains('guard-fixture', $r['body'], $label . ' (body withheld)');
    if ($backup === null) {
        unlink($abs);
    } else {
        file_put_contents($abs, $backup);
    }
}

// A real docs file and the real .htaccess are blocked too.
$r = req('GET', '/docs/SPEC.md');
assertSame(404, $r['status'], 'docs/SPEC.md is not served');
$r = req('GET', '/.htaccess');
assertSame(404, $r['status'], '.htaccess is not served');

// storage/data with a real file in place (dirs created only if absent).
$storageCreated = [];
foreach ([__DIR__ . '/storage', __DIR__ . '/storage/data'] as $dir) {
    if (!is_dir($dir)) {
        mkdir($dir);
        $storageCreated[] = $dir;
    }
}
$storageFixture = __DIR__ . '/storage/data/guard-test.json';
$storageBackup = is_file($storageFixture) ? file_get_contents($storageFixture) : null;
file_put_contents($storageFixture, 'guard-fixture');
$r = req('GET', '/storage/data/guard-test.json');
assertSame(404, $r['status'], 'a json file under storage/ is not served');
assertNotContains('guard-fixture', $r['body'], 'storage json body is withheld');
if ($storageBackup === null) {
    unlink($storageFixture);
} else {
    file_put_contents($storageFixture, $storageBackup);
}
foreach (array_reverse($storageCreated) as $dir) {
    @rmdir($dir);
}

// Static assets that must keep working.
$r = req('HEAD', '/assets/fonts/DejaVuSans.ttf');
assertSame(200, $r['status'], 'assets/fonts still serves');

$ogGuardDir = __DIR__ . '/og-images';
$ogGuardDirCreated = !is_dir($ogGuardDir);
if ($ogGuardDirCreated) {
    mkdir($ogGuardDir);
}
$ogGuardFixture = $ogGuardDir . '/guard-test.png';
$ogGuardBackup = is_file($ogGuardFixture) ? file_get_contents($ogGuardFixture) : null;
file_put_contents($ogGuardFixture, 'guard-png');
$r = req('GET', '/og-images/guard-test.png');
assertSame(200, $r['status'], 'og-images still serves');
assertSame('guard-png', $r['body'], 'og-images body is served intact');
if ($ogGuardBackup === null) {
    unlink($ogGuardFixture);
} else {
    file_put_contents($ogGuardFixture, $ogGuardBackup);
}
if ($ogGuardDirCreated) {
    @rmdir($ogGuardDir);
}

// tests.php refuses to run under a web SAPI even when served directly,
// with no index.php router guard in front of it.
$directProc = proc_open(
    sprintf('exec php -S localhost:8092 -t %s', escapeshellarg(__DIR__)),
    [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
    $directPipes
);
if (!$directProc) {
    fail('direct-serve test server starts');
} else {
    $directReady = false;
    for ($i = 0; $i < 50; $i++) {
        $sock = @fsockopen('localhost', 8092, $errno, $errstr, 0.1);
        if ($sock) {
            fclose($sock);
            $directReady = true;
            break;
        }
        usleep(100_000);
    }
    if (!$directReady) {
        fail('direct-serve test server becomes ready');
    } else {
        $savedBase = $BASE;
        $BASE = 'http://localhost:8092';
        $r = req('GET', '/tests.php');
        $BASE = $savedBase;
        assertSame(404, $r['status'], 'tests.php exits 404 under a web SAPI');
        assertSame('Not Found', $r['body'], 'tests.php does not run the suite over HTTP');
    }
    proc_terminate($directProc);
    proc_close($directProc);
}

// ─── SCHEMA MIGRATIONS ─────────────────────────────────────
group('Schema Migrations');

initDatabase();
initDatabase(); // idempotent

$db = getDb();
$tables = $db->query("SELECT name FROM sqlite_master WHERE type='table' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
foreach (['confirmations', 'gist_cache', 'login_attempts', 'posts', 'posts_fts', 'settings'] as $t) {
    assertTrue(in_array($t, $tables, true), "table {$t} exists");
}
assertSame(2, (int) $db->query('PRAGMA user_version')->fetchColumn(), 'user_version is 2');

$triggers = $db->query("SELECT name FROM sqlite_master WHERE type='trigger'")->fetchAll(PDO::FETCH_COLUMN);
foreach (['posts_ai', 'posts_ad', 'posts_au'] as $t) {
    assertTrue(in_array($t, $triggers, true), "trigger {$t} exists");
}

$cols = $db->query("PRAGMA table_info(login_attempts)")->fetchAll(PDO::FETCH_COLUMN, 1);
foreach (['bucket', 'ip', 'attempted_at', 'success'] as $c) {
    assertTrue(in_array($c, $cols, true), "login_attempts.$c column exists");
}

$cols = $db->query("PRAGMA table_info(settings)")->fetchAll(PDO::FETCH_COLUMN, 1);
foreach (['id', 'title', 'author', 'description', 'username', 'password_hash', 'recovery_key_hash', 'auth_token', 'about', 'custom_scripts', 'csp_script_domains', 'onboarding_complete', 'show_docs', 'created_at', 'updated_at'] as $c) {
    assertTrue(in_array($c, $cols, true), "settings.$c column exists");
}

$cols = $db->query("PRAGMA table_info(posts)")->fetchAll(PDO::FETCH_COLUMN, 1);
foreach (['id', 'title', 'slug', 'body', 'excerpt', 'cover_image', 'keywords', 'meta_description', 'reading_time', 'status', 'tags', 'created_at', 'updated_at', 'published_at'] as $c) {
    assertTrue(in_array($c, $cols, true), "posts.$c column exists");
}

$uniq = $db->query("SELECT sql FROM sqlite_master WHERE name='posts'")->fetchColumn();
assertContains('UNIQUE', $uniq, 'posts.slug has a UNIQUE constraint');

// ─── FTS INDEX ────────────────────────────────────────────
group('FTS Index');

$db->exec("INSERT INTO posts (id, title, slug, body, excerpt, keywords, meta_description, reading_time, status, tags, created_at, updated_at, published_at)
           VALUES ('fts-1', 'Hello World', 'hello-world', 'The quick brown fox', 'The quick brown fox', 'fox, brown', '', 1, 'published', '[\"alpha\"]', '2026-01-01', '2026-01-01', '2026-01-01')");
$db->exec("INSERT INTO posts (id, title, slug, body, excerpt, keywords, meta_description, reading_time, status, tags, created_at, updated_at, published_at)
           VALUES ('fts-2', 'Second Post', 'second-post', 'Something else entirely', '', '', '', 1, 'draft', '[]', '2026-01-02', '2026-01-02', '2026-01-02')");
$db->exec("INSERT INTO posts (id, title, slug, body, excerpt, keywords, meta_description, reading_time, status, tags, created_at, updated_at, published_at)
           VALUES ('fts-3', 'Third Post', 'third-post', 'More content here', '', '', '', 1, 'draft', '[]', '2026-01-03', '2026-01-03', '2026-01-03')");

$rows = $db->query("SELECT p.id FROM posts p JOIN posts_fts f ON f.rowid = p.rowid WHERE posts_fts MATCH 'ello'")->fetchAll(PDO::FETCH_COLUMN);
assertSame(['fts-1'], $rows, 'trigram match finds substring "ello" in "Hello World"');

$rows = $db->query("SELECT p.id FROM posts p JOIN posts_fts f ON f.rowid = p.rowid WHERE posts_fts MATCH 'quick'")->fetchAll(PDO::FETCH_COLUMN);
assertSame(['fts-1'], $rows, 'body term is indexed');

$db->exec("UPDATE posts SET body = 'Nothing matches now', excerpt = 'Nothing matches now' WHERE id = 'fts-1'");
$rows = $db->query("SELECT p.id FROM posts p JOIN posts_fts f ON f.rowid = p.rowid WHERE posts_fts MATCH 'quick'")->fetchAll(PDO::FETCH_COLUMN);
assertSame([], $rows, 'UPDATE removes old text from index');
$rows = $db->query("SELECT p.id FROM posts p JOIN posts_fts f ON f.rowid = p.rowid WHERE posts_fts MATCH 'nothing'")->fetchAll(PDO::FETCH_COLUMN);
assertSame(['fts-1'], $rows, 'UPDATE indexes new text');

$db->exec("DELETE FROM posts WHERE id = 'fts-1'");
$rows = $db->query("SELECT p.id FROM posts p JOIN posts_fts f ON f.rowid = p.rowid WHERE posts_fts MATCH 'nothing'")->fetchAll(PDO::FETCH_COLUMN);
assertSame([], $rows, 'DELETE removes row from index');
$count = (int) $db->query("SELECT count(*) FROM posts_fts")->fetchColumn();
assertSame(2, $count, 'index holds only remaining rows');

$db->exec("DELETE FROM posts");

// ─── MARKDOWN RENDER ──────────────────────────────────────
group('Markdown Render');

$mdCases = [
    'heading renders h1' => ['# Hello World', "<h1>Hello World</h1>\n"],
    'heading renders h2' => ['## Sub Heading', "<h2>Sub Heading</h2>\n"],
    'horizontal rule' => ['---', "<hr>\n"],
    'paragraph' => ['Just a paragraph.', "<p>Just a paragraph.</p>\n"],
    'bold' => ['This is **bold** text.', "<p>This is <strong>bold</strong> text.</p>\n"],
    'italic' => ['This is *italic* text.', "<p>This is <em>italic</em> text.</p>\n"],
    'nested strong/em' => ['**a *b* c**', "<p><strong>a <em>b</em> c</strong></p>\n"],
    'two strongs' => ['**a** **b**', "<p><strong>a</strong> <strong>b</strong></p>\n"],
    'inline code' => ['Use `print()` here.', "<p>Use <code>print()</code> here.</p>\n"],
    'link' => ['[Example](https://example.com)', "<p><a href=\"https://example.com\">Example</a></p>\n"],
    'link with title' => ['[Example](https://example.com "T")', "<p><a href=\"https://example.com\" title=\"T\">Example</a></p>\n"],
    'autolink' => ['<https://example.com>', "<p><a href=\"https://example.com\">https://example.com</a></p>\n"],
    'image' => ['![Alt text](https://img.example/x.png)', "<p><img src=\"https://img.example/x.png\" alt=\"Alt text\"></p>\n"],
    'strikethrough' => ['~~coded~~', "<p><del>coded</del></p>\n"],
    'hard break' => ["line one  \nline two", "<p>line one<br>line two</p>\n"],
    'escaped asterisks' => ['\\*not em\\*', "<p>*not em*</p>\n"],
    'entity preserved' => ['a &amp; b', "<p>a &amp; b</p>\n"],
    'unordered list' => ["- one\n- two", "<ul>\n<li>one</li>\n<li>two</li>\n</ul>\n"],
    'ordered list' => ["1. one\n2. two", "<ol>\n<li>one</li>\n<li>two</li>\n</ol>\n"],
    'blockquote' => ['> quoted line', "<blockquote>\n<p>quoted line</p>\n</blockquote>\n"],
    'fenced code' => ["```php\necho 1;\n```", "<pre><code>echo 1;\n</code></pre>\n"],
    'gfm table' => [
        "| A | B |\n| --- | --- |\n| 1 | 2 |",
        "<table>\n<thead>\n<tr>\n<th>A</th>\n<th>B</th>\n</tr>\n</thead>\n<tbody><tr>\n<td>1</td>\n<td>2</td>\n</tr>\n</tbody></table>\n",
    ],
];
foreach ($mdCases as $name => [$input, $expected]) {
    assertSame($expected, renderBodyHtml($input), $name);
}

// ─── SANITIZER ────────────────────────────────────────────
group('Sanitizer');

assertSame('', renderBodyHtml('<script>alert(1)</script>'), 'a non-gist script is removed');
assertSame('', renderBodyHtml('<script>alert(1)</script >'), 'a script with a spaced closer is removed');
assertSame('', renderBodyHtml("<script>alert(1)</script\t>"), 'a script with a tabbed closer is removed');
assertSame('', renderBodyHtml('<script>alert(1)'), 'an unterminated script is removed');
assertSame('', renderBodyHtml('<script type="text/javascript">alert(1)</script>'), 'a typed script is removed');
assertNotContains('<script', renderBodyHtml('a <script>bad()</script> b'), 'inline script content never survives');
assertSame('<div>hi</div>', renderBodyHtml('<div>hi</div>'), 'an allowed block tag is kept');
$gistTag = '<script src="https://gist.github.com/user/abc123.js"></script>';
assertSame($gistTag, renderBodyHtml($gistTag), 'a gist script survives sanitizing');
assertNotContains('onerror', renderBodyHtml('<img src="x.png" onerror="alert(1)">'), 'an onerror handler is stripped');
assertNotContains('onclick', renderBodyHtml('<a href="https://ok.example" onclick="alert(1)">go</a>'), 'an onclick handler is stripped');
assertNotContains('javascript:', renderBodyHtml('[x](javascript:alert(1))'), 'a javascript: URL is neutralized');
assertNotContains('<iframe', renderBodyHtml('<iframe src="https://evil.example"></iframe>'), 'an iframe is neutralized');
assertNotContains('<style>', renderBodyHtml('<style>body{color:red}</style>'), 'a style tag is neutralized');

// Sanitizer hardening: gist shape, duplicates, data:, protocol-relative,
// poster/cite schemes, forced rel, cover_image scheme.
assertContains('gist.github.com/user/abc123.js?file=x.php', renderBodyHtml('<script src="https://gist.github.com/user/abc123.js?file=x.php"></script>'), 'a gist embed with a file query survives');
assertNotContains('<script', renderBodyHtml('<script src="https://gist.github.com.evil.example/user/abc123.js"></script>'), 'a gist lookalike host script is removed');
assertNotContains('<script', renderBodyHtml('<script src="https://gist.github.com@evil.example/user/abc123.js"></script>'), 'a gist userinfo trick script is removed');
assertNotContains('<script', renderBodyHtml('<script src="https://gist.github.com/user/abc123"></script>'), 'a gist script without .js is removed');
assertNotContains('evil.example', renderBodyHtml('<script src="https://gist.github.com/user/abc123.js" src="https://evil.example/x.js"></script>'), 'a duplicate-src script payload is rejected');
assertNotContains('<script', renderBodyHtml('<script src="https://gist.github.com/user/abc123.js" src="https://evil.example/x.js"></script>'), 'a duplicate-src script is removed entirely');
assertNotContains('<script', renderBodyHtml('<script src="https://evil.example/x.js" src="https://gist.github.com/user/abc123.js"></script>'), 'a reversed duplicate-src script is removed');
$dupHref = renderBodyHtml('<a href="https://ok.example" href="javascript:alert(1)">go</a>');
assertTrue(substr_count($dupHref, 'href=') === 1 && str_contains($dupHref, 'https://ok.example') && !str_contains($dupHref, 'javascript:'), 'a duplicate href keeps only the first');
assertNotContains('javascript:', renderBodyHtml('<a href="javascript:alert(1)" href="https://ok.example">go</a>'), 'a duplicate href cannot resurrect a safe second value');
$dupImg = renderBodyHtml('<img src="https://ok.example/a.png" src="https://evil.example/b.png">');
assertTrue(substr_count($dupImg, 'src=') === 1 && !str_contains($dupImg, 'evil.example'), 'a duplicate img src keeps only the first');
assertNotContains('data:image/svg', renderBodyHtml('<img src="data:image/svg+xml;base64,PHN2Zz4=">'), 'a data:image/svg+xml img src is rejected');
assertContains('data:image/png;base64,iVBORw0KGgo=', renderBodyHtml('<img src="data:image/png;base64,iVBORw0KGgo=">'), 'a raster data:image img src is kept');
assertNotContains('data:', renderBodyHtml('<a href="data:image/png;base64,iVBORw0KGgo=">x</a>'), 'a data: URL on a link href is rejected');
assertNotContains('data:', renderBodyHtml('<a href="data:text/html;base64,PHNjcmlwdD4=">x</a>'), 'a data:text/html link href is rejected');
assertNotContains('data:', renderBodyHtml('<video src="data:video/mp4;base64,AAAA"></video>'), 'a data: video src is rejected');
assertNotContains('evil.example', renderBodyHtml('<a href="//evil.example/x">x</a>'), 'a protocol-relative href is rejected');
assertNotContains('evil.example', renderBodyHtml('<a href="/\\evil.example/x">x</a>'), 'a slash-backslash href is rejected');
assertNotContains('evil.example', renderBodyHtml('<a href="\\/evil.example/x">x</a>'), 'a backslash-slash href is rejected');
assertNotContains('evil.example', renderBodyHtml('<img src="//evil.example/x.png">'), 'a protocol-relative img src is rejected');
assertNotContains('evil.example', renderBodyHtml('<a href="&sol;&sol;evil.example/x">x</a>'), 'an entity-encoded protocol-relative href is rejected');
assertNotContains('javascript:', renderBodyHtml('<a href="&Tab;javascript:alert(1)">x</a>'), 'an entity-tab javascript: href is rejected');
assertContains('href="/local/page"', renderBodyHtml('<a href="/local/page">x</a>'), 'a site-relative href is kept');
assertNotContains('javascript:', renderBodyHtml('<video poster="javascript:alert(1)" src="https://ok.example/v.mp4"></video>'), 'a javascript: video poster is rejected');
assertContains('poster="https://ok.example/p.jpg"', renderBodyHtml('<video poster="https://ok.example/p.jpg" src="https://ok.example/v.mp4"></video>'), 'an https video poster is kept');
assertNotContains('javascript:', renderBodyHtml('<blockquote cite="javascript:alert(1)">q</blockquote>'), 'a javascript: blockquote cite is rejected');
assertContains('cite="https://ok.example/source"', renderBodyHtml('<blockquote cite="https://ok.example/source">q</blockquote>'), 'an https blockquote cite is kept');
assertContains('rel="noopener noreferrer"', renderBodyHtml('<a href="https://ok.example" target="_blank">x</a>'), 'target=_blank forces rel=noopener noreferrer');
$relOut = renderBodyHtml('<a href="https://ok.example" target="_blank" rel="opener nofollow">x</a>');
assertTrue(str_contains($relOut, 'rel="nofollow noopener noreferrer"'), 'an author rel=opener is replaced, other tokens kept');
assertSame('https://ok.example/c.jpg', safeCoverImageUrl('https://ok.example/c.jpg'), 'an https cover_image is accepted');
assertSame('', safeCoverImageUrl('javascript:alert(1)'), 'a javascript: cover_image is rejected');
assertSame('', safeCoverImageUrl('//evil.example/c.jpg'), 'a protocol-relative cover_image is rejected');
assertSame('', safeCoverImageUrl('/\\evil.example/c.jpg'), 'a slash-backslash cover_image is rejected');
assertSame('', safeCoverImageUrl('data:image/svg+xml;base64,PHN2Zz4='), 'a data:image/svg+xml cover_image is rejected');
assertSame('/images/c.jpg', safeCoverImageUrl('/images/c.jpg'), 'a relative cover_image is accepted');
assertTrue(validatePostInput(['title' => 'T', 'body' => 'B', 'cover_image' => 'javascript:alert(1)']) !== [], 'saving a javascript: cover_image fails validation');
assertSame([], validatePostInput(['title' => 'T', 'body' => 'B', 'cover_image' => 'https://ok.example/c.jpg']), 'saving an https cover_image passes validation');
assertSame('https://ok.example/cover.jpg', firstImageFromBody('![a](javascript:alert(1))', 'https://ok.example/cover.jpg'), 'an unsafe first body image falls back to the cover');
assertSame('', firstImageFromBody('', '//evil.example/c.jpg'), 'an unsafe cover is not used as first image');
$coverView = viewPost(['post' => ['slug' => 's', 'title' => 'T', 'cover_image' => 'javascript:alert(1)', 'published_at' => '2026-01-01T00:00:00Z', 'reading_time' => 1, 'tags' => [], 'bodyHtml' => '<p>b</p>'], 'settings' => [], 'prevPost' => null, 'nextPost' => null]);
assertNotContains('javascript:', $coverView, 'rendering drops an unsafe stored cover_image');
$coverViewOk = viewPost(['post' => ['slug' => 's', 'title' => 'T', 'cover_image' => 'https://ok.example/c.jpg', 'published_at' => '2026-01-01T00:00:00Z', 'reading_time' => 1, 'tags' => [], 'bodyHtml' => '<p>b</p>'], 'settings' => [], 'prevPost' => null, 'nextPost' => null]);
assertContains('post-cover-image', $coverViewOk, 'rendering keeps a safe cover_image');

// ─── METADATA ─────────────────────────────────────────────
group('Metadata');

assertSame('hello-world', generateSlug('Hello World'), 'generateSlug lowercases title');
assertSame('test-post', generateSlug('Test @# Post!'), 'generateSlug removes special characters');
assertSame('multiple-spaces', generateSlug('Multiple   Spaces'), 'generateSlug handles multiple spaces');
assertSame('', generateSlug(''), 'generateSlug handles empty string');

assertSame('hello', generateUniqueSlug([['slug' => 'other']], 'hello'), 'uniqueSlug returns base when unused');
assertSame('hello-1', generateUniqueSlug([['slug' => 'hello']], 'hello'), 'uniqueSlug appends -1 when taken');
assertSame('hello-3', generateUniqueSlug([['slug' => 'hello'], ['slug' => 'hello-1'], ['slug' => 'hello-2']], 'hello'), 'uniqueSlug finds next number');
assertSame('hello', generateUniqueSlug([['id' => '1', 'slug' => 'hello'], ['id' => '2', 'slug' => 'hello-1']], 'hello', '1'), 'uniqueSlug excludes id');
assertSame('site-1', generateUniqueSlug([], 'site'), 'uniqueSlug reserves the site slug for the site OG card');
assertSame('site-2', generateUniqueSlug([['slug' => 'site-1']], 'site'), 'uniqueSlug suffixes past a taken site-1');

assertSame(OG_DIR . '/hello-world.png', ogCachePath('hello-world'), 'ogCachePath accepts an allowlisted slug');
assertSame(OG_DIR . '/site.png', ogCachePath('site'), 'ogCachePath accepts the reserved site slug');
assertSame(null, ogCachePath('../index'), 'ogCachePath rejects a traversal slug');
assertSame(null, ogCachePath('a/b'), 'ogCachePath rejects a slug with a separator');
assertSame(null, ogCachePath('Hello_World'), 'ogCachePath rejects an imported slug outside the allowlist');
assertSame(null, ogCachePath(''), 'ogCachePath rejects an empty slug');

$kw = extractKeywords('JavaScript Tutorial', 'Learn JavaScript programming with examples and tutorials');
assertContains('javascript', $kw, 'extractKeywords finds javascript');
assertContains('tutorial', $kw, 'extractKeywords finds tutorial');
assertTrue(!str_contains(extractKeywords('The Test', 'the a an and but'), 'the'), 'extractKeywords filters stop words');
assertSame('', extractKeywords('', ''), 'extractKeywords returns empty for empty input');

$longDesc = generateMetaDescription(str_repeat('A', 200));
assertTrue(mb_strlen($longDesc) <= 160, 'generateMetaDescription truncates to 160');
assertTrue(str_ends_with($longDesc, '...'), 'generateMetaDescription ends with ellipsis');
assertSame('Short', generateMetaDescription('Short'), 'generateMetaDescription keeps short text');

assertSame(1, calculateReadingTime(str_repeat('word ', 200)), 'readingTime: 200 words is 1 minute');
assertSame(2, calculateReadingTime(str_repeat('word ', 201)), 'readingTime rounds up');
assertSame(1, calculateReadingTime('short'), 'readingTime minimum is 1 minute');

assertTrue(mb_strlen(generateExcerpt(str_repeat('A', 300), 200)) <= 200, 'generateExcerpt truncates to max length');
$md = generateExcerpt("# Header\n![alt](img.jpg)\n[link](url.com)\n**bold** and ~strike~");
assertTrue(!str_contains($md, '[') && !str_contains($md, '!') && !str_contains($md, '*') && !str_contains($md, '~'), 'generateExcerpt removes markdown syntax');
assertSame('This is  text with  content', generateExcerpt('This is ~removed~ text with ~~also removed~~ content'), 'generateExcerpt removes strikethrough content');
$scr = generateExcerpt('Some text <script src="gist.js">alert(1)</script> more text');
assertTrue(!str_contains($scr, 'gist') && !str_contains($scr, 'alert') && !str_contains($scr, '<script'), 'generateExcerpt removes script tags and content');
assertSame('Some text  more text', trim($scr), 'generateExcerpt leaves surrounding text');

$meta = inferMetadata('Test Title', 'This is the body content');
assertTrue(
    isset($meta['slug'], $meta['keywords'], $meta['meta_description'], $meta['reading_time'], $meta['excerpt']),
    'inferMetadata returns all metadata fields'
);
assertSame('my-test-post', inferMetadata('My Test Post', '')['slug'], 'inferMetadata generates slug from title');

// ─── CLIENT IP / TRUSTED PROXY ────────────────────────────
group('Client IP Trusted Proxy');

$savedServer = $_SERVER;
$savedTrustProxy = getenv('WRITER_TRUST_PROXY');
unset($_ENV['WRITER_TRUST_PROXY'], $_SERVER['WRITER_TRUST_PROXY']);
$_SERVER['REMOTE_ADDR'] = '192.0.2.10';
$_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.1';
$_SERVER['HTTP_X_REAL_IP'] = '203.0.113.2';
$_SERVER['HTTP_CF_CONNECTING_IP'] = '203.0.113.3';

putenv('WRITER_TRUST_PROXY');
assertSame('192.0.2.10', clientIp(), 'by default forwarding headers are ignored for REMOTE_ADDR');

putenv('WRITER_TRUST_PROXY=cloudflare');
assertSame('203.0.113.3', clientIp(), 'cloudflare mode honours CF-Connecting-IP over spoofed XFF');
$_SERVER['HTTP_CF_CONNECTING_IP'] = 'not-an-ip';
assertSame('192.0.2.10', clientIp(), 'cloudflare mode ignores an invalid CF-Connecting-IP');
unset($_SERVER['HTTP_CF_CONNECTING_IP']);
assertSame('192.0.2.10', clientIp(), 'cloudflare mode without the header falls back to REMOTE_ADDR');

putenv('WRITER_TRUST_PROXY=1');
$_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.1, 198.51.100.23';
assertSame('198.51.100.23', clientIp(), 'proxy mode uses the XFF entry appended by the proxy, not the client-supplied first');
unset($_SERVER['HTTP_X_FORWARDED_FOR']);
assertSame('203.0.113.2', clientIp(), 'proxy mode falls back to X-Real-IP without XFF');
$_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.23, garbage';
$_SERVER['HTTP_X_REAL_IP'] = 'also-garbage';
assertSame('192.0.2.10', clientIp(), 'proxy mode ignores invalid forwarding headers');
$_SERVER['HTTP_X_FORWARDED_FOR'] = '2001:db8::1';
assertSame('2001:db8::1', clientIp(), 'proxy mode accepts a valid IPv6 XFF entry');

putenv('WRITER_TRUST_PROXY=yes');
assertSame('192.0.2.10', clientIp(), 'an unrecognised WRITER_TRUST_PROXY value fails closed to REMOTE_ADDR');

putenv('WRITER_TRUST_PROXY');
$_SERVER['REMOTE_ADDR'] = 'not-an-ip';
assertSame('0.0.0.0', clientIp(), 'an invalid REMOTE_ADDR is ignored');

$_SERVER = $savedServer;
if ($savedTrustProxy === false) {
    putenv('WRITER_TRUST_PROXY');
} else {
    putenv('WRITER_TRUST_PROXY=' . $savedTrustProxy);
}

// The limiter prunes expired rows globally and counts atomically.
$oldAt = time() - 7200;
getDb()->prepare("INSERT INTO login_attempts (bucket, ip, attempted_at, success) VALUES ('login', '203.0.113.99', ?, 0), ('onboarding', '203.0.113.98', ?, 0)")
    ->execute([$oldAt, $oldAt]);
assertSame(false, rateLimitExceeded('unittest', '192.0.2.55', 2, 900), 'first limiter attempt is allowed');
assertSame(false, rateLimitExceeded('unittest', '192.0.2.55', 2, 900), 'second limiter attempt is allowed');
assertSame(true, rateLimitExceeded('unittest', '192.0.2.55', 2, 900), 'third limiter attempt exceeds the max');
$stale = (int) getDb()->query("SELECT COUNT(*) FROM login_attempts WHERE ip IN ('203.0.113.99', '203.0.113.98')")->fetchColumn();
assertSame(0, $stale, 'expired attempts from other buckets/IPs are pruned globally');
getDb()->exec("DELETE FROM login_attempts WHERE bucket = 'unittest'");

// ─── API: DOCS + SECURITY HEADERS ─────────────────────────
group('API Docs & Headers');

$r = req('GET', '/api');
assertSame(200, $r['status'], 'GET /api returns 200');
assertSame('Writer API', $r['json']['name'] ?? null, 'GET /api returns API docs');
assertSame('nosniff', $r['headers']['x-content-type-options'] ?? null, 'GET /api sends X-Content-Type-Options');
assertSame('DENY', $r['headers']['x-frame-options'] ?? null, 'GET /api sends X-Frame-Options');
assertTrue(isset($r['headers']['content-security-policy']), 'GET /api sends CSP');
assertTrue(isset($r['headers']['strict-transport-security']), 'GET /api sends HSTS');

$r = req('GET', '/');
assertSame(302, $r['status'], 'an unconfigured blog redirects the home page');
assertSame('/onboarding', $r['headers']['location'] ?? '', 'the home page redirects to /onboarding');
assertSame('nosniff', $r['headers']['x-content-type-options'] ?? null, 'GET / sends X-Content-Type-Options');
assertSame('DENY', $r['headers']['x-frame-options'] ?? null, 'GET / sends X-Frame-Options');
assertTrue(isset($r['headers']['content-security-policy']), 'GET / sends CSP');
assertTrue(isset($r['headers']['strict-transport-security']), 'GET / sends HSTS');

$r = req('GET', '/search');
assertSame('/onboarding', $r['headers']['location'] ?? '', 'search redirects to onboarding before setup');
$r = req('GET', '/docs');
assertSame('/onboarding', $r['headers']['location'] ?? '', 'docs redirects to onboarding before setup');
$r = req('GET', '/post/anything');
assertSame('/onboarding', $r['headers']['location'] ?? '', 'a post page redirects to onboarding before setup');

$r = req('GET', '/api/health');
assertSame(200, $r['status'], 'the health check is not redirected before setup');
$r = req('GET', '/feed.xml');
assertSame(200, $r['status'], 'the feed is not redirected before setup');

$r = req('GET', '/api/settings');
assertSame('nosniff', $r['headers']['x-content-type-options'] ?? null, 'GET /api/settings sends security headers');

// ─── API: ONBOARDING + SETTINGS ───────────────────────────
group('Onboarding & Settings');

// First boot generated a setup token beside the DB, owner-only, never served.
assertTrue(is_file($TEST_SETUP_TOKEN_FILE), 'first boot creates setup-token.txt beside the database');
$setupToken = is_file($TEST_SETUP_TOKEN_FILE) ? trim((string) file_get_contents($TEST_SETUP_TOKEN_FILE)) : '';
assertTrue(strlen($setupToken) === 64, 'generated setup token is 64 chars');
assertSame(0600, fileperms($TEST_SETUP_TOKEN_FILE) & 0777, 'setup-token.txt is 0600');
$r = req('GET', '/setup-token.txt');
assertSame(404, $r['status'], 'setup-token.txt is not served');
assertNotContains($setupToken, $r['body'], 'setup token does not leak over HTTP');

$r = req('POST', '/api/onboarding', ['json' => ['title' => 'Test Blog', 'author' => 'Test Author']]);
assertSame(403, $r['status'], 'onboarding without a setup token is rejected');

$r = req('POST', '/api/onboarding', ['json' => ['title' => 'Test Blog', 'author' => 'Test Author', 'setup_token' => 'wrong-token']]);
assertSame(403, $r['status'], 'onboarding with a wrong setup token is rejected');

// Validation: every attempt uses the valid setup token so it reaches field
// validation; reset the rate-limit bucket between batches (same REMOTE_ADDR).
getDb()->exec("DELETE FROM login_attempts WHERE bucket = 'onboarding'");
$r = req('POST', '/api/onboarding', ['json' => ['setup_token' => $setupToken, 'title' => 'T', 'password' => 'long-enough']]);
assertSame(400, $r['status'], 'onboarding without a username returns 400');
assertContains('Username is required', $r['json']['message'] ?? '', 'missing username is reported');
$r = req('POST', '/api/onboarding', ['json' => ['setup_token' => $setupToken, 'title' => 'T', 'username' => 'admin']]);
assertSame(400, $r['status'], 'onboarding without a password returns 400');
assertContains('Password is required', $r['json']['message'] ?? '', 'missing password is reported');
$r = req('POST', '/api/onboarding', ['json' => ['setup_token' => $setupToken, 'title' => 'T', 'username' => 'admin', 'password' => 'short']]);
assertSame(400, $r['status'], 'onboarding with a short password returns 400');
assertContains('at least 8 characters', $r['json']['message'] ?? '', 'short password is reported');
$r = req('POST', '/api/onboarding', ['json' => ['setup_token' => $setupToken, 'title' => 'T', 'username' => 'admin', 'password' => ['x']]]);
assertSame(400, $r['status'], 'onboarding with an array password returns 400 (not "Array")');
getDb()->exec("DELETE FROM login_attempts WHERE bucket = 'onboarding'");
$r = req('POST', '/api/onboarding', ['json' => ['setup_token' => $setupToken, 'title' => ['T'], 'username' => 'admin', 'password' => 'long-enough']]);
assertSame(400, $r['status'], 'onboarding with an array title returns 400');
$r = req('POST', '/api/onboarding', ['json' => ['setup_token' => $setupToken, 'title' => str_repeat('a', 201), 'username' => 'admin', 'password' => 'long-enough']]);
assertSame(400, $r['status'], 'onboarding with an overlong title returns 400');
$r = req('POST', '/api/onboarding', ['json' => ['setup_token' => $setupToken, 'title' => 'T', 'author' => ['A'], 'username' => 'admin', 'password' => 'long-enough']]);
assertSame(400, $r['status'], 'onboarding with an array author returns 400');

getDb()->exec("DELETE FROM login_attempts WHERE bucket = 'onboarding'");
$r = req('POST', '/api/onboarding', ['json' => ['title' => 'Test Blog', 'author' => 'Test Author', 'username' => 'admin', 'password' => 'onboarding-pass', 'setup_token' => $setupToken, 'custom_scripts' => '<script>alert(1)</script>']]);
assertSame(201, $r['status'], 'POST /api/onboarding returns 201');
assertSame('', $r['json']['custom_scripts'] ?? null, 'custom_scripts from onboarding input is dropped');
clearstatcache(true, $TEST_SETUP_TOKEN_FILE);
assertTrue(!is_file($TEST_SETUP_TOKEN_FILE), 'generated setup-token.txt is removed after setup');
$token = $r['json']['auth_token'] ?? '';
assertTrue(is_string($token) && strlen($token) === 64, 'onboarding returns a 64-char auth token');
assertSame(true, $r['json']['onboarding_complete'] ?? null, 'onboarding_complete is true');

$r = req('GET', '/api/settings');
assertSame(200, $r['status'], 'GET /api/settings returns 200');
assertTrue(array_key_exists('onboarding_complete', $r['json'] ?? []), 'settings exposes onboarding_complete');
assertTrue(!array_key_exists('auth_token', $r['json'] ?? []), 'GET /api/settings does not leak auth_token');
assertTrue(!array_key_exists('username', $r['json'] ?? []), 'GET /api/settings does not leak username');
assertTrue(!array_key_exists('custom_scripts', $r['json'] ?? []), 'public GET /api/settings does not leak custom_scripts');
assertTrue(!array_key_exists('csp_script_domains', $r['json'] ?? []), 'public GET /api/settings does not leak csp_script_domains');
assertTrue(!array_key_exists('hasPassword', $r['json'] ?? []), 'public GET /api/settings does not leak hasPassword');
$publicKeys = array_keys($r['json'] ?? []);
sort($publicKeys);
assertSame(['about', 'author', 'description', 'onboarding_complete', 'show_docs', 'title'], $publicKeys, 'public GET /api/settings returns only the public fields');

$r = req('POST', '/api/onboarding', ['json' => ['title' => 'Again', 'username' => 'admin', 'password' => 'long-enough']]);
assertSame(400, $r['status'], 'second onboarding returns 400 conflict');
assertContains('already configured', $r['json']['message'] ?? '', 'conflict message is clear');

// ─── API: AUTH ────────────────────────────────────────────
group('API Auth');

$r = req('POST', '/api/posts', ['json' => ['title' => 'X', 'body' => 'Y']]);
assertSame(401, $r['status'], 'POST /api/posts without token returns 401');
assertContains('X-Auth-Token', $r['json']['message'] ?? '', '401 explains the required header');

$r = req('POST', '/api/posts', ['headers' => ['X-Auth-Token' => 'wrong'], 'json' => ['title' => 'X', 'body' => 'Y']]);
assertSame(401, $r['status'], 'POST /api/posts with wrong token returns 401');
assertContains('Invalid auth token', $r['json']['message'] ?? '', '401 message is "Invalid auth token"');

// ─── API: POSTS CRUD ──────────────────────────────────────
group('API Posts CRUD');

$r = req('POST', '/api/posts', ['headers' => ['X-Auth-Token' => $token], 'json' => ['title' => 'Test Post', 'body' => 'Test body']]);
assertSame(201, $r['status'], 'POST /api/posts returns 201');
assertSame('test-post', $r['json']['slug'] ?? null, 'created post slug is inferred from title');
assertSame('draft', $r['json']['status'] ?? null, 'created post defaults to draft');
assertSame(1, $r['json']['reading_time'] ?? null, 'created post reading_time is computed');
assertSame('Test body', $r['json']['excerpt'] ?? null, 'created post excerpt is generated');
assertSame([], $r['json']['tags'] ?? null, 'created post tags default to empty array');
assertTrue(array_key_exists('bodyHtml', $r['json'] ?? []), 'created post includes bodyHtml');

$r = req('POST', '/api/posts', ['headers' => ['X-Auth-Token' => $token], 'json' => ['title' => 'Published Post', 'body' => 'Published body', 'status' => 'published', 'tags' => ['a', 'b']]]);
assertSame(201, $r['status'], 'create published post returns 201');
assertSame('published', $r['json']['status'] ?? null, 'published status is stored');
assertSame(['a', 'b'], $r['json']['tags'] ?? null, 'tags are stored and returned');

$r = req('GET', '/api/posts');
assertSame(200, $r['status'], 'GET /api/posts returns 200');
$statuses = array_column($r['json']['posts'] ?? [], 'status');
assertTrue($statuses !== [] && array_unique($statuses) === ['published'], 'GET /api/posts returns only published posts');
assertTrue(isset($r['json']['pagination']['total'], $r['json']['pagination']['pages']), 'listing includes pagination meta');

$r = req('GET', '/api/posts/published-post');
assertSame(200, $r['status'], 'GET published post by slug returns 200');

$r = req('GET', '/api/posts/test-post');
assertSame(404, $r['status'], 'GET draft post unauthenticated returns 404');

$r = req('GET', '/api/posts/test-post', ['headers' => ['X-Auth-Token' => $token]]);
assertSame(200, $r['status'], 'GET draft post authenticated returns 200');

$r = req('GET', '/api/posts/nonexistent');
assertSame(404, $r['status'], 'GET missing post returns 404');

// ─── API: POST VALIDATION ─────────────────────────────────
group('API Post Validation');

$r = req('POST', '/api/posts', ['headers' => ['X-Auth-Token' => $token], 'json' => ['title' => 'Test', 'body' => true]]);
assertSame(400, $r['status'], 'POST non-string body returns 400');
assertContains('Body is required', $r['json']['message'] ?? '', 'body error message is specific');

$r = req('POST', '/api/posts', ['headers' => ['X-Auth-Token' => $token], 'json' => ['title' => 'Validation Test', 'body' => 'Original body']]);
$vslug = $r['json']['slug'] ?? '';

$r = req('PUT', "/api/posts/$vslug", ['headers' => ['X-Auth-Token' => $token], 'json' => ['body' => []]]);
assertSame(400, $r['status'], 'PUT non-string body returns 400');
assertContains('Body must be a string', $r['json']['message'] ?? '', 'PUT body error message is specific');

$r = req('PUT', "/api/posts/$vslug", ['headers' => ['X-Auth-Token' => $token], 'json' => ['title' => []]]);
assertSame(400, $r['status'], 'PUT non-string title returns 400');
assertContains('Title must be a string', $r['json']['message'] ?? '', 'PUT title error message is specific');

$r = req('POST', '/api/posts', ['headers' => ['X-Auth-Token' => $token, 'Content-Type' => 'application/json'], 'raw' => 'not valid json']);
assertSame(400, $r['status'], 'POST malformed JSON returns 400');

$r = req('PUT', "/api/posts/$vslug", ['headers' => ['X-Auth-Token' => $token], 'json' => ['title' => 'Updated Title']]);
assertSame(200, $r['status'], 'PUT with new title returns 200');
assertSame('Original body', $r['json']['body'] ?? null, 'PUT preserves body when omitted');
assertSame('validation-test', $r['json']['slug'] ?? null, 'PUT without body does not change slug');

// ─── API: CONFIRMATION FLOW ───────────────────────────────
group('Confirmation Flow');

$r = req('POST', '/api/posts', ['headers' => ['X-Auth-Token' => $token], 'json' => ['title' => 'Delete Me', 'body' => 'bye']]);
$delSlug = $r['json']['slug'] ?? '';

$r = req('DELETE', "/api/posts/$delSlug", ['headers' => ['X-Auth-Token' => $token]]);
assertSame(202, $r['status'], 'DELETE requires confirmation (202)');
assertSame(true, $r['json']['confirmation_required'] ?? null, 'delete response requires confirmation');
$delUrl = $r['json']['confirmation_url'] ?? '';
assertTrue(str_starts_with($delUrl, '/api/confirm/'), 'delete returns a confirmation_url');

$r = req('POST', $delUrl, ['headers' => ['X-Auth-Token' => $token]]);
assertSame(200, $r['status'], 'confirming delete returns 200');
assertSame('Post deleted successfully', $r['json']['message'] ?? null, 'delete confirmation message matches');
assertSame($delSlug, $r['json']['slug'] ?? null, 'delete confirmation reports the slug');

$r = req('GET', "/api/posts/$delSlug", ['headers' => ['X-Auth-Token' => $token]]);
assertSame(404, $r['status'], 'confirmed delete removed the post');

$r = req('POST', '/api/settings/rotate-token', ['headers' => ['X-Auth-Token' => $token]]);
assertSame(202, $r['status'], 'rotate-token requires confirmation (202)');
$rotUrl = $r['json']['confirmation_url'] ?? '';

$r = req('POST', $rotUrl, ['headers' => ['X-Auth-Token' => $token]]);
assertSame(200, $r['status'], 'confirming rotate returns 200');
assertSame('Auth token rotated successfully', $r['json']['message'] ?? null, 'rotate confirmation message matches');
$newToken = $r['json']['auth_token'] ?? '';
assertTrue(is_string($newToken) && strlen($newToken) === 64, 'rotate returns a new token');
assertTrue($newToken !== $token, 'rotated token differs from the old one');
$token = $newToken;

$r = req('POST', '/api/confirm/invalidtoken123', ['headers' => ['X-Auth-Token' => $token]]);
assertSame(410, $r['status'], 'invalid confirmation token returns 410');

$r = req('GET', '/api/posts/test-post', ['headers' => ['X-Auth-Token' => $token]]);
assertSame(200, $r['status'], 'new token authenticates after rotation');

// ─── PASSWORD VERIFY ──────────────────────────────────────
group('Password Verify');

$shaHash = hash('sha256', 'hunter2');
assertTrue(verifyPasswordSecret('hunter2', $shaHash), 'legacy sha256 hash verifies');
assertTrue(!verifyPasswordSecret('nope', $shaHash), 'legacy sha256 rejects a wrong password');

$salt = bin2hex(random_bytes(16));
$key = bin2hex(sodium_crypto_pwhash_scryptsalsa208sha256(64, 'scryptpw', $salt, 524288, 16777216));
$scryptHash = '$scrypt$' . $salt . '$' . $key;
assertTrue(verifyPasswordSecret('scryptpw', $scryptHash), '$scrypt$ hash verifies (sodium)');
assertTrue(!verifyPasswordSecret('nope', $scryptHash), '$scrypt$ rejects a wrong password');
assertTrue(!verifyPasswordSecret('x', '$scrypt$bad'), 'malformed $scrypt$ hash is rejected');

$bcryptHash = hashPasswordSecret('bcryptpw');
assertTrue(str_starts_with($bcryptHash, '$2y$'), 'new hashes are bcrypt');
assertTrue(verifyPasswordSecret('bcryptpw', $bcryptHash), 'bcrypt hash verifies');
assertTrue(!verifyPasswordSecret('nope', $bcryptHash), 'bcrypt rejects a wrong password');
assertTrue(!verifyPasswordSecret('x', ''), 'empty stored hash rejects');

assertSame(false, passwordNeedsRehash($bcryptHash), 'bcrypt does not need rehash');
assertSame(true, passwordNeedsRehash($shaHash), 'sha256 needs rehash');
assertSame(true, passwordNeedsRehash($scryptHash), '$scrypt$ needs rehash');

// ─── RECOVERY KEY ─────────────────────────────────────────
group('Recovery Key');

$recovery = generateRecoveryKey();
assertSame(32, strlen($recovery), 'recovery key is 32 hex characters');
$recoveryHash = hashRecoveryKey($recovery);
assertSame(64, strlen($recoveryHash), 'recovery hash is a sha256 hex digest');
assertTrue(verifyRecoveryKey($recovery, $recoveryHash), 'recovery key verifies against its hash');
assertTrue(!verifyRecoveryKey('deadbeef', $recoveryHash), 'wrong recovery key is rejected');
assertTrue(!verifyRecoveryKey($recovery, ''), 'empty stored recovery hash rejects');

// ─── SETTINGS API ─────────────────────────────────────────
group('Settings API');

$r = req('PUT', '/api/settings', ['headers' => ['X-Auth-Token' => $token], 'json' => ['title' => 'Renamed Blog', 'about' => 'About text', 'description' => 'Desc', 'show_docs' => false]]);
assertSame(200, $r['status'], 'PUT /api/settings returns 200');
assertSame('Renamed Blog', $r['json']['title'] ?? null, 'PUT returns the updated title');
assertTrue(!array_key_exists('auth_token', $r['json'] ?? []), 'PUT /api/settings does not return the auth token or its hash');
assertNotContains($token, $r['body'], 'PUT /api/settings body contains no raw auth token');

$r = req('GET', '/api/settings');
assertSame('Renamed Blog', $r['json']['title'] ?? null, 'title persisted');
assertSame('About text', $r['json']['about'] ?? null, 'about persisted');
assertSame('Desc', $r['json']['description'] ?? null, 'description persisted');
assertSame(false, $r['json']['show_docs'] ?? null, 'show_docs persisted as a boolean');

$r = req('PUT', '/api/settings', ['headers' => ['X-Auth-Token' => 'wrong'], 'json' => ['title' => 'X']]);
assertSame(401, $r['status'], 'PUT /api/settings rejects a bad token');

// ─── CREDENTIALS API ──────────────────────────────────────
group('Credentials API');

$r = req('PUT', '/api/settings/credentials', ['headers' => ['X-Auth-Token' => $token], 'json' => ['username' => 'admin', 'password' => 's3cret-pw']]);
assertSame(200, $r['status'], 'PUT /api/settings/credentials returns 200');
assertSame('admin', $r['json']['username'] ?? null, 'credentials returns the username');
assertSame(true, $r['json']['hasPassword'] ?? null, 'credentials reports hasPassword');
assertSame('Credentials updated successfully', $r['json']['message'] ?? null, 'credentials message matches');

$stored = getDb()->query("SELECT password_hash FROM settings WHERE id = 'settings'")->fetchColumn();
assertTrue(is_string($stored) && str_starts_with($stored, '$2y$'), 'new credential password is stored as bcrypt');
assertTrue(verifyPasswordSecret('s3cret-pw', $stored), 'stored bcrypt verifies the password');

$r = req('GET', '/api/settings');
assertTrue(!array_key_exists('username', $r['json'] ?? []), 'GET settings still hides username');

// ─── SETTINGS COLUMN UPDATES (no credential resurrection) ──
group('Settings Column Updates');

// Simulate a settings PUT that read the row before a concurrent rotation:
// it must write only its own columns, never the stale credential values.
$staleRow = settingsFetch();
$rotated = executeRotateToken();
$rotatedToken = $rotated['auth_token'];
assertTrue($rotatedToken !== $staleRow['auth_token'], 'rotation changes the token');
$rotatedPasswordHash = hashPasswordSecret('rotated-pw');
$rotatedRecoveryHash = hashRecoveryKey(generateRecoveryKey());
settingsUpdateColumns([
    'password_hash' => $rotatedPasswordHash,
    'recovery_key_hash' => $rotatedRecoveryHash,
]);
assertTrue(settingsUpdateColumns(['title' => 'Stale Title']), 'stale settings save succeeds');
$afterStale = settingsFetch();
assertSame('Stale Title', $afterStale['title'], 'stale save writes its own column');
assertSame(authTokenHash($rotatedToken), $afterStale['auth_token'], 'stale save does not resurrect the old auth token');
assertSame($rotatedPasswordHash, $afterStale['password_hash'], 'stale save does not resurrect the old password hash');
assertSame($rotatedRecoveryHash, $afterStale['recovery_key_hash'], 'stale save does not resurrect the old recovery hash');

// A failing guard (e.g. token rotated mid-request) writes nothing.
assertSame(false, settingsUpdateColumns(
    ['title' => 'Guarded Title'],
    fn(array $row): bool => hash_equals((string) $row['auth_token'], $staleRow['auth_token'])
), 'guarded update with a revoked token is refused');
assertSame('Stale Title', settingsFetch()['title'], 'refused guarded update writes nothing');
$token = $rotatedToken;

// Credential update still works and leaves the token untouched.
$r = req('PUT', '/api/settings/credentials', ['headers' => ['X-Auth-Token' => $token], 'json' => ['username' => 'admin', 'password' => 's3cret-pw']]);
assertSame(200, $r['status'], 'credentials update works after rotation');
$stored = getDb()->query("SELECT password_hash FROM settings WHERE id = 'settings'")->fetchColumn();
assertTrue(verifyPasswordSecret('s3cret-pw', $stored), 'credentials update stores the new password');
assertSame(authTokenHash($token), settingsFetch()['auth_token'], 'credentials update does not change the auth token');

// Rotation still works over HTTP and preserves other columns.
$r = req('POST', '/api/settings/rotate-token', ['headers' => ['X-Auth-Token' => $token]]);
$rotUrl = $r['json']['confirmation_url'] ?? '';
$r = req('POST', $rotUrl, ['headers' => ['X-Auth-Token' => $token]]);
assertSame(200, $r['status'], 'confirming rotate still returns 200');
assertTrue(($r['json']['auth_token'] ?? '') !== $token, 'rotation returns a different token');
$token = $r['json']['auth_token'];
assertSame('Stale Title', settingsFetch()['title'], 'rotation preserves other settings columns');
$r = req('PUT', '/api/settings', ['headers' => ['X-Auth-Token' => $rotatedToken], 'json' => ['title' => 'Revoked']]);
assertSame(401, $r['status'], 'revoked token cannot update settings');
req('PUT', '/api/settings', ['headers' => ['X-Auth-Token' => $token], 'json' => ['title' => 'Renamed Blog']]);

// ─── CSP SCRIPT DOMAINS ───────────────────────────────────
group('CSP Script Domains');

$r = req('GET', '/');
$csp = $r['headers']['content-security-policy'] ?? '';
assertContains("script-src 'self' 'unsafe-inline'", $csp, 'default CSP includes self and unsafe-inline');
assertContains("object-src 'none'", $csp, "CSP sends object-src 'none'");
assertContains("base-uri 'self'", $csp, "CSP sends base-uri 'self'");
assertContains("form-action 'self'", $csp, "CSP sends form-action 'self'");
assertContains("frame-ancestors 'none'", $csp, "CSP sends frame-ancestors 'none'");
assertNotContains('googletagmanager.com', $csp, 'default CSP has no extra domains');

$r = req('PUT', '/api/settings', ['headers' => ['X-Auth-Token' => $token], 'json' => ['csp_script_domains' => 'https://www.googletagmanager.com, https://www.google-analytics.com']]);
assertSame(200, $r['status'], 'PUT /api/settings updates csp_script_domains');

$r = req('GET', '/');
$csp = $r['headers']['content-security-policy'] ?? '';
assertContains('https://www.googletagmanager.com', $csp, 'CSP includes the configured domain');
assertContains('https://www.google-analytics.com', $csp, 'CSP includes the second configured domain');

$r = req('PUT', '/api/settings', ['headers' => ['X-Auth-Token' => $token], 'json' => ['csp_script_domains' => 'https://example.com, , ,  ']]);
assertSame(200, $r['status'], 'PUT tolerates whitespace-only domains');
$r = req('GET', '/');
$csp = $r['headers']['content-security-policy'] ?? '';
assertContains('https://example.com', $csp, 'CSP includes the only valid domain');
assertNotContains('googletagmanager.com', $csp, 'CSP drops domains no longer configured');

$r = req('PUT', '/api/settings', ['headers' => ['X-Auth-Token' => $token], 'json' => ['csp_script_domains' => '']]);
assertSame(200, $r['status'], 'PUT clears csp_script_domains');
$r = req('GET', '/');
$csp = $r['headers']['content-security-policy'] ?? '';
assertNotContains('https://example.com', $csp, 'CSP resets when cleared');

$r = req('PUT', '/api/settings', ['headers' => ['X-Auth-Token' => $token], 'json' => ['csp_script_domains' => 'https://cdn.example.com', 'custom_scripts' => '<script>/*secret-marker*/</script>']]);
assertSame('https://cdn.example.com', $r['json']['csp_script_domains'] ?? null, 'PUT returns the persisted csp_script_domains');

$r = req('GET', '/api/settings');
assertTrue(!array_key_exists('csp_script_domains', $r['json'] ?? []), 'public GET hides csp_script_domains even when set');
assertTrue(!array_key_exists('custom_scripts', $r['json'] ?? []), 'public GET hides custom_scripts even when set');
assertTrue(!array_key_exists('hasPassword', $r['json'] ?? []), 'public GET hides hasPassword even when set');
assertNotContains('secret-marker', $r['body'], 'public GET body contains no custom_scripts content');

$r = req('GET', '/api/settings', ['headers' => ['X-Auth-Token' => 'wrong']]);
assertTrue(!array_key_exists('csp_script_domains', $r['json'] ?? []), 'GET with a wrong token still gets only public fields');

$r = req('GET', '/api/settings', ['headers' => ['X-Auth-Token' => $token]]);
assertSame('https://cdn.example.com', $r['json']['csp_script_domains'] ?? null, 'authenticated GET returns csp_script_domains');
assertTrue(array_key_exists('custom_scripts', $r['json'] ?? []), 'authenticated GET returns custom_scripts');
assertTrue(!array_key_exists('auth_token', $r['json'] ?? []), 'authenticated GET still omits auth_token');

req('PUT', '/api/settings', ['headers' => ['X-Auth-Token' => $token], 'json' => ['custom_scripts' => '']]);

// Bad CSP domains are rejected at save time and never persisted.
foreach ([
    "https://evil.example.com; script-src 'unsafe-eval'",
    'https://evil.example.com https://other.example.com',
    "https://evil.example.com'",
    'https://evil.example.com"',
    'https://*.example.com',
    '*',
    'http://example.com',
    'example.com',
    'https://example.com/path',
    'https://example.com?x=1',
    'https://user@example.com',
    'https://example.com:99999',
    'https://-bad.example.com',
    'https://ok.example.com, https://evil.example.com; object-src *',
] as $bad) {
    $r = req('PUT', '/api/settings', ['headers' => ['X-Auth-Token' => $token], 'json' => ['csp_script_domains' => $bad]]);
    assertSame(400, $r['status'], "PUT rejects invalid csp_script_domains: $bad");
}
$r = req('GET', '/api/settings', ['headers' => ['X-Auth-Token' => $token]]);
assertSame('https://cdn.example.com', $r['json']['csp_script_domains'] ?? null, 'rejected CSP domains are not persisted');
$r = req('GET', '/');
$csp = $r['headers']['content-security-policy'] ?? '';
assertNotContains('unsafe-eval', $csp, 'CSP header contains no injected unsafe-eval');
assertNotContains('evil.example.com', $csp, 'CSP header contains no rejected domain');

// A valid origin with a port is accepted and normalized.
$r = req('PUT', '/api/settings', ['headers' => ['X-Auth-Token' => $token], 'json' => ['csp_script_domains' => 'HTTPS://CDN.Example.COM:8443']]);
assertSame(200, $r['status'], 'PUT accepts an https origin with a port');
assertSame('https://cdn.example.com:8443', $r['json']['csp_script_domains'] ?? null, 'CSP origin is normalized');
req('PUT', '/api/settings', ['headers' => ['X-Auth-Token' => $token], 'json' => ['csp_script_domains' => 'https://cdn.example.com']]);

// Defense in depth: a legacy/invalid stored value is ignored at header
// build time instead of being concatenated into the CSP.
getDb()->exec("UPDATE settings SET csp_script_domains = 'https://evil.example.com; script-src ''unsafe-eval'', https://also-ok.example.com, *' WHERE id = 'settings'");
$r = req('GET', '/');
$csp = $r['headers']['content-security-policy'] ?? '';
assertNotContains('unsafe-eval', $csp, 'legacy stored injection does not reach the CSP header');
assertNotContains('evil.example.com', $csp, 'invalid legacy domain is dropped from the CSP header');
assertContains('https://also-ok.example.com', $csp, 'valid legacy domain still reaches the CSP header');
assertContains("object-src 'none'", $csp, 'hardening directives survive a legacy stored value');
req('PUT', '/api/settings', ['headers' => ['X-Auth-Token' => $token], 'json' => ['csp_script_domains' => 'https://cdn.example.com']]);

// ─── ONBOARDING RATE LIMIT ────────────────────────────────
group('Onboarding Rate Limit');

// No WRITER_TRUST_PROXY on the test server: rotating spoofed forwarding
// headers must not rotate the rate-limit bucket away from REMOTE_ADDR.
getDb()->exec("DELETE FROM login_attempts WHERE bucket = 'onboarding'");
for ($i = 1; $i <= 5; $i++) {
    $spoof = ['X-Real-IP' => "203.0.113.{$i}", 'X-Forwarded-For' => "198.51.100.{$i}"];
    $r = req('POST', '/api/onboarding', ['headers' => $spoof, 'json' => ['title' => 'RL', 'username' => 'admin', 'password' => 'long-enough']]);
    assertSame(400, $r['status'], "onboarding attempt {$i} is allowed through (400 conflict)");
}
$r = req('POST', '/api/onboarding', ['headers' => ['X-Real-IP' => '203.0.113.99', 'X-Forwarded-For' => '198.51.100.99'], 'json' => ['title' => 'RL', 'username' => 'admin', 'password' => 'long-enough']]);
assertSame(429, $r['status'], 'sixth onboarding attempt is rate limited');
assertContains('Too many onboarding', $r['json']['message'] ?? '', 'rate-limit message matches');

// ─── WEB: TOPICS CONTRACT ─────────────────────────────────
group('Web Topics Contract');

$topicTags = ['alpha', 'beta', 'gamma', 'delta'];
foreach ($topicTags as $t) {
    req('POST', '/api/posts', ['headers' => ['X-Auth-Token' => $token], 'json' => [
        'title' => "Topic $t", 'body' => "Body $t", 'tags' => [$t], 'status' => 'published',
    ]]);
}

$r = req('GET', '/');
assertSame(200, $r['status'], 'GET / returns 200');
assertContains('class="tag tag-list-toggle"', $r['body'], 'home renders the topics expand control');
assertContains('aria-controls="tag-list"', $r['body'], 'topics control exposes aria-controls');
assertContains('aria-expanded="false"', $r['body'], 'topics control starts collapsed');
assertContains('class="tag-list-more"', $r['body'], 'topics control has the "more" label');
assertContains('Show all topics', $r['body'], 'topics control has the expand label text');
assertContains('class="tag-list-less"', $r['body'], 'topics control has the "less" label');
assertContains('Show less', $r['body'], 'topics control has the collapse text');

$r = req('GET', '/search?q=post');
assertSame(200, $r['status'], 'GET /search returns 200');
assertContains('class="tag tag-list-toggle"', $r['body'], 'search renders the topics expand control');
assertContains('aria-controls="tag-list"', $r['body'], 'search topics control exposes aria-controls');

$r = req('GET', '/?tag=alpha');
assertSame(200, $r['status'], 'GET /?tag= returns 200');
assertTrue(preg_match('/class="tag"\s+data-filter=""/', $r['body']) === 1, 'home renders an All anchor');
foreach ($topicTags as $t) {
    assertContains('data-filter="' . $t . '"', $r['body'], "home renders a tag anchor for $t");
}
assertTrue(preg_match('/class="tag is-active"\s+data-filter="alpha"/', $r['body']) === 1, 'the active tag is marked');
assertTrue(preg_match('/class="tag"\s+data-filter="beta"/', $r['body']) === 1, 'inactive tags are not marked');

$r = req('GET', '/');
assertTrue(preg_match('/class="tag is-active"\s+data-filter=""/', $r['body']) === 1, 'home with no tag marks All as active');

$r = req('GET', '/search?q=post');
assertTrue(preg_match('/class="tag is-active"/', $r['body']) === 0, 'search marks no tag as active');

// ─── WEB: HOME PAGE ───────────────────────────────────────
group('Web Home Page');

$r = req('GET', '/');
assertSame(200, $r['status'], 'home returns 200');
assertContains('class="posts-grid"', $r['body'], 'home renders the posts grid');
assertContains('Topic alpha', $r['body'], 'home lists a published post');
assertContains('class="search-box"', $r['body'], 'home renders the search box');
assertContains('<title>' . h(webSettings()['title']) . '</title>', $r['body'], 'home renders the blog title in <title>');

$r = req('HEAD', '/');
assertSame(200, $r['status'], 'HEAD / matches the GET route');
$r = req('HEAD', '/api/health');
assertSame(200, $r['status'], 'HEAD /api/health matches the GET route');

$r = req('GET', '/?tag=alpha');
assertContains('Topic alpha', $r['body'], 'tag filter keeps matching posts');
assertNotContains('Topic beta', $r['body'], 'tag filter drops non-matching posts');

$r = req('GET', '/?tag=nosuchtag');
assertContains('empty-state', $r['body'], 'unknown tag renders the empty state');

for ($i = 1; $i <= 12; $i++) {
    req('POST', '/api/posts', ['headers' => ['X-Auth-Token' => $token], 'json' => [
        'title' => sprintf('Pager %02d', $i), 'body' => "Pager body $i", 'tags' => ['pager'], 'status' => 'published',
    ]]);
}
$r = req('GET', '/?tag=pager');
assertSame(200, $r['status'], 'tagged listing returns 200');
assertContains('class="pagination"', $r['body'], 'tagged listing paginates past ten posts');
assertContains('page=2&amp;tag=pager', $r['body'], 'pagination links to page 2 with the tag');
$r = req('GET', '/?tag=pager&page=2');
assertSame(200, $r['status'], 'page 2 returns 200');
assertContains('Pager ', $r['body'], 'page 2 lists the remaining posts');

// ─── WEB: SEARCH (FTS) ────────────────────────────────────
group('Web Search (FTS)');

req('POST', '/api/posts', ['headers' => ['X-Auth-Token' => $token], 'json' => [
    'title' => 'Falcon Guide', 'body' => 'nothing here', 'tags' => ['birds'], 'status' => 'published',
]]);
req('POST', '/api/posts', ['headers' => ['X-Auth-Token' => $token], 'json' => [
    'title' => 'Body Only Article', 'body' => 'falcon', 'tags' => ['birds'], 'status' => 'published',
]]);
req('POST', '/api/posts', ['headers' => ['X-Auth-Token' => $token], 'json' => [
    'title' => 'Falcon Draft', 'body' => 'falcon falcon', 'status' => 'draft',
]]);

$r = req('GET', '/search?q=falcon');
assertSame(200, $r['status'], 'search returns 200');
assertContains('Falcon Guide', $r['body'], 'search finds a title match');
assertContains('Body Only Article', $r['body'], 'search finds a body match');
assertNotContains('Falcon Draft', $r['body'], 'search excludes drafts');
assertTrue(
    strpos($r['body'], 'Falcon Guide') < strpos($r['body'], 'Body Only Article'),
    'a title match ranks above a body-only match'
);

$r = req('GET', '/search?q=fa');
assertContains('Falcon Guide', $r['body'], 'short query falls back to a title LIKE');
assertNotContains('Body Only Article', $r['body'], 'short query does not scan the body');

$r = req('GET', '/search?q=');
assertSame(200, $r['status'], 'empty search returns 200');
assertContains('Enter a search term', $r['body'], 'empty search shows the prompt');

$r = req('GET', '/search?q=zzzznomatch');
assertSame(200, $r['status'], 'no-match search returns 200');
assertContains('No posts found', $r['body'], 'no-match search shows the empty state');

// ─── WEB: POST PAGE ───────────────────────────────────────
group('Web Post Page');

$r = req('GET', '/post/published-post');
assertSame(200, $r['status'], 'GET a published post returns 200');
assertContains('class="post-detail-title"', $r['body'], 'post page renders the title');
assertContains('Published Post', $r['body'], 'post page shows the post title');
assertContains('class="post-nav"', $r['body'], 'post page renders prev/next navigation');
assertContains('min read', $r['body'], 'post page shows the reading time');

$r = req('GET', '/post/test-post');
assertSame(404, $r['status'], 'a draft is 404 for anonymous visitors');
assertContains('This post may be a draft or has been removed.', $r['body'], 'draft 404 explains why');

$r = req('GET', '/post/does-not-exist');
assertSame(404, $r['status'], 'an unknown slug returns 404');
assertContains('Page Not Found', $r['body'], 'unknown slug renders the 404 page');

// ─── WEB: FOOTER CREDITS ──────────────────────────────────
group('Footer Credits');

$r = req('GET', '/');
assertContains('Powered by', $r['body'], 'footer says "Powered by"');
assertContains('>Writer</a>', $r['body'], 'footer credits Writer');
assertNotContains('#' . APP_VERSION, $r['body'], 'footer no longer shows the Writer version');
assertNotContains('API Docs', $r['body'], 'show_docs=false hides the API Docs link');

// ─── WEB: SETTINGS UPDATE FORM ────────────────────────────
group('Web Settings Update Form');

$login = webLogin('s3cret-pw', 'admin', '198.51.100.14');
$jar = $login['jar'];
$r = req('POST', '/settings/update', ['cookie' => $jar, 'form' => ['_csrf' => freshCsrf($jar), 'title' => 'Web Form Blog']]);
assertSame(302, $r['status'], '/settings/update redirects after saving');
assertSame('/settings', $r['headers']['location'] ?? null, '/settings/update redirects to /settings');
$r = req('GET', '/api/settings');
assertSame('Web Form Blog', $r['json']['title'] ?? null, '/settings/update persisted the title');

$r = req('POST', '/settings/update', ['cookie' => $jar, 'form' => ['title' => 'No CSRF']]);
assertSame(403, $r['status'], '/settings/update without CSRF is forbidden');

$r = req('POST', '/settings/update', ['form' => ['_csrf' => $login['csrf'], 'title' => 'X']]);
assertSame(302, $r['status'], '/settings/update without a session redirects');
assertContains('/login', $r['headers']['location'] ?? '', '/settings/update sends anonymous users to /login');

// ─── WEB: LOGIN ───────────────────────────────────────────
group('Web Login');

$r = req('GET', '/login');
assertSame(200, $r['status'], 'GET /login returns 200');
assertContains('name="_csrf"', $r['body'], 'login form embeds a CSRF token');
assertContains('name="username"', $r['body'], 'login form shows the username field');
assertContains('Enter your credentials', $r['body'], 'login form shows the subtitle');
assertContains('class="login-version"', $r['body'], 'login page shows the version line');
assertContains('Writer #' . APP_VERSION, $r['body'], 'login page shows the Writer version');

$login = webLogin('s3cret-pw', 'admin', '198.51.100.10');
assertSame(302, $login['post']['status'], 'valid credentials redirect');
$jar = $login['jar'];
$r = req('GET', '/post/test-post', ['cookie' => $jar]);
assertSame(200, $r['status'], 'a session can preview a draft');
assertContains('Preview mode', $r['body'], 'draft preview shows the banner');
assertContains('edit-post-link', $r['body'], 'authenticated post view shows the edit link');

$r = req('GET', '/login', ['cookie' => $jar]);
assertSame(302, $r['status'], 'authenticated GET /login redirects away');

$bad = webLogin('wrong-password', 'admin', '198.51.100.16');
assertSame(200, $bad['post']['status'], 'invalid credentials re-render the login page');
assertContains('Invalid credentials', $bad['post']['body'], 'invalid credentials show an error');

// ─── WEB: REHASH ON LOGIN ─────────────────────────────────
group('Rehash On Login');

getDb()->prepare("UPDATE settings SET password_hash = ? WHERE id = 'settings'")->execute([hash('sha256', 'legacy-pw')]);
$login = webLogin('legacy-pw', 'admin', '198.51.100.11');
assertSame(302, $login['post']['status'], 'a legacy sha256 password still logs in');
$stored = getDb()->query("SELECT password_hash FROM settings WHERE id = 'settings'")->fetchColumn();
assertTrue(str_starts_with($stored, '$2y$'), 'the legacy hash is rehashed to bcrypt on login');
getDb()->prepare("UPDATE settings SET password_hash = ? WHERE id = 'settings'")->execute([hashPasswordSecret('s3cret-pw')]);

// ─── WEB: RECOVERY KEY LOGIN ──────────────────────────────
group('Recovery Key Login');

$rk = generateRecoveryKey();
getDb()->prepare("UPDATE settings SET recovery_key_hash = ? WHERE id = 'settings'")->execute([hashRecoveryKey($rk)]);
$login = webLogin($rk, 'admin', '198.51.100.12');
assertSame(302, $login['post']['status'], 'a recovery key logs in');
$after = getDb()->query("SELECT recovery_key_hash FROM settings WHERE id = 'settings'")->fetchColumn();
assertTrue($after !== hashRecoveryKey($rk), 'the recovery key rotates after use');
assertTrue(!verifyRecoveryKey($rk, $after), 'the used recovery key no longer verifies');

$r = req('GET', '/', ['cookie' => $login['jar']]);
assertContains('notification is-warning', $r['body'], 'the rotated key is announced as a warning banner');
assertContains('Save your new recovery key', $r['body'], 'the new recovery key is shown after use');
$r = req('GET', '/', ['cookie' => $login['jar']]);
assertNotContains('Save your new recovery key', $r['body'], 'the new recovery key is shown only once');

// ─── WEB: LOGOUT ──────────────────────────────────────────
group('Web Logout');

$login = webLogin('s3cret-pw', 'admin', '198.51.100.13');
$jar = $login['jar'];
$r = req('POST', '/logout', ['cookie' => $jar, 'form' => ['_csrf' => freshCsrf($jar)]]);
assertSame(302, $r['status'], 'logout redirects');
$r = req('GET', '/post/test-post', ['cookie' => $jar]);
assertSame(404, $r['status'], 'logout clears the session');

// ─── LOGIN RATE LIMIT ─────────────────────────────────────
group('Login Rate Limit');

getDb()->exec("DELETE FROM login_attempts WHERE bucket = 'login'");
$jar = newSession();
$get = req('GET', '/login', ['cookie' => $jar]);
$csrf = csrfFrom($get['body']);
// Rotating spoofed X-Real-IP/X-Forwarded-For must not evade the limiter:
// without WRITER_TRUST_PROXY the bucket stays on REMOTE_ADDR.
for ($i = 1; $i <= 5; $i++) {
    $spoof = ['X-Real-IP' => "198.51.100.{$i}", 'X-Forwarded-For' => "203.0.113.{$i}"];
    $r = req('POST', '/login', ['cookie' => $jar, 'headers' => $spoof, 'form' => ['_csrf' => $csrf, 'username' => 'admin', 'password' => 'wrong']]);
    assertSame(200, $r['status'], "failed login attempt $i is allowed");
}
$r = req('POST', '/login', ['cookie' => $jar, 'headers' => ['X-Real-IP' => '198.51.100.99', 'X-Forwarded-For' => '203.0.113.99'], 'form' => ['_csrf' => $csrf, 'username' => 'admin', 'password' => 'wrong']]);
assertSame(429, $r['status'], 'the sixth failed login is rate limited despite rotated spoofed headers');

// A CSRF failure is rejected before the limiter, so it is never counted
// (and here, while limited, still answers 403 rather than 429).
$r = req('POST', '/login', ['cookie' => $jar, 'form' => ['username' => 'admin', 'password' => 'wrong']]);
assertSame(403, $r['status'], 'a login without CSRF is forbidden before rate limiting');

getDb()->exec("DELETE FROM login_attempts WHERE bucket = 'login'");
for ($i = 1; $i <= 6; $i++) {
    $login = webLogin('s3cret-pw', 'admin', '198.51.100.61');
    assertSame(302, $login['post']['status'], "successful login $i is never rate limited");
}

// ─── SESSION ROTATION INVALIDATES ─────────────────────────
group('Session Rotation Invalidates');

$login = webLogin('s3cret-pw', 'admin', '198.51.100.15');
$jar = $login['jar'];
$r = req('GET', '/post/test-post', ['cookie' => $jar]);
assertSame(200, $r['status'], 'a session previews a draft before rotation');

$r = req('POST', '/api/settings/rotate-token', ['headers' => ['X-Auth-Token' => $token]]);
$rot = $r['json']['confirmation_url'] ?? '';
$r = req('POST', $rot, ['headers' => ['X-Auth-Token' => $token]]);
assertSame(200, $r['status'], 'token rotation is confirmed');
$token = $r['json']['auth_token'] ?? $token;

$r = req('GET', '/post/test-post', ['cookie' => $jar]);
assertSame(404, $r['status'], 'an existing session is invalidated by token rotation');

// ─── RSS FEED ─────────────────────────────────────────────
group('RSS Feed');

req('PUT', '/api/settings', ['headers' => ['X-Auth-Token' => $token], 'json' => ['title' => 'Tom & Jerry <Blog>', 'description' => 'RSS <desc>']]);

$r = req('GET', '/feed.xml');
assertSame(200, $r['status'], 'GET /feed.xml returns 200');
assertContains('application/rss+xml', $r['headers']['content-type'] ?? '', 'feed is served as RSS');
assertSame('public, max-age=3600', $r['headers']['cache-control'] ?? null, 'feed sets a 1-hour cache');
assertTrue(str_starts_with($r['body'], '<?xml version="1.0" encoding="UTF-8"?>'), 'feed starts with the XML declaration');
assertContains('<rss version="2.0">', $r['body'], 'feed declares RSS 2.0');
assertContains('<channel>', $r['body'], 'feed has a channel');
assertContains('<title>Tom &amp; Jerry &lt;Blog&gt;</title>', $r['body'], 'feed escapes the channel title');
assertContains('<description>RSS &lt;desc&gt;</description>', $r['body'], 'feed escapes the channel description');
assertContains('<language>en-us</language>', $r['body'], 'feed declares a language');
assertContains('<generator>Writer</generator>', $r['body'], 'feed credits the generator');
assertContains('<item>', $r['body'], 'feed contains at least one item');
assertContains('<title>Published Post</title>', $r['body'], 'feed lists the published post');
assertContains('<link>http://localhost:8091/post/published-post</link>', $r['body'], 'feed links the published post');
assertContains('<guid isPermaLink="true">http://localhost:8091/post/published-post</guid>', $r['body'], 'feed sets a permanent guid');
assertContains('GMT</pubDate>', $r['body'], 'feed pubDate is an RFC 1123 GMT date');
assertNotContains('/post/test-post', $r['body'], 'feed excludes drafts');

// A post body containing a CDATA terminator must not break out of the
// item description or inject markup; XML-invalid controls are stripped.
req('POST', '/api/posts', ['headers' => ['X-Auth-Token' => $token], 'json' => [
    'title' => 'RSS Breakout',
    'body' => "]]><svg onload=alert(1)>\x01\x0b tail",
    'status' => 'published',
]]);
$r = req('GET', '/feed.xml');
assertNotContains('<svg', $r['body'], 'feed does not inject markup from a ]]> post body');
assertNotContains(']]>', $r['body'], 'feed contains no CDATA terminator from post content');
assertContains('&lt;svg', $r['body'], 'feed escapes the breakout attempt as text');
assertNotContains("\x01", $r['body'], 'feed strips XML-invalid control characters');
assertTrue(simplexml_load_string($r['body']) !== false, 'feed with a ]]> post body is well-formed XML');
req('PUT', '/api/posts/rss-breakout', ['headers' => ['X-Auth-Token' => $token], 'json' => ['status' => 'draft']]);

// A spoofed/malformed Host must not be reflected into feed links; the
// feed falls back to relative links instead of poisoning its cache.
$r = req('GET', '/feed.xml', ['headers' => ['Host' => 'evil.example"><svg onload=alert(1)>']]);
assertSame(200, $r['status'], 'feed with a spoofed Host still returns 200');
assertNotContains('evil.example', $r['body'], 'spoofed Host is not reflected in the feed');
assertNotContains('<svg', $r['body'], 'spoofed Host cannot inject markup into the feed');
assertContains('<link>/</link>', $r['body'], 'feed channel link falls back to relative on a bad Host');
assertContains('<link>/post/published-post</link>', $r['body'], 'feed item links fall back to relative on a bad Host');
assertTrue(simplexml_load_string($r['body']) !== false, 'feed with a spoofed Host is well-formed XML');

// Unit: host allowlist and XML escaping.
assertSame('example.com:8080', validatedHost('Example.COM:8080'), 'validatedHost accepts a hostname with port');
assertSame('127.0.0.1:8091', validatedHost('127.0.0.1:8091'), 'validatedHost accepts IPv4 with port');
assertSame('[::1]:8080', validatedHost('[::1]:8080'), 'validatedHost accepts bracketed IPv6 with port');
assertSame(null, validatedHost('evil.example/path'), 'validatedHost rejects a path');
assertSame(null, validatedHost('user@evil.example'), 'validatedHost rejects userinfo');
assertSame(null, validatedHost('evil.example:99999'), 'validatedHost rejects an out-of-range port');
assertSame(null, validatedHost('999.1.1.1'), 'validatedHost rejects a bogus IPv4 address');
assertSame(null, validatedHost('evil example'), 'validatedHost rejects whitespace');
assertSame(']]&gt;&lt;svg&gt;', escapeXml(']]><svg>'), 'escapeXml escapes a CDATA terminator');
assertSame('ab', escapeXml("a\x01\x0bb"), 'escapeXml strips XML-invalid controls');

req('PUT', '/api/settings', ['headers' => ['X-Auth-Token' => $token], 'json' => ['title' => 'Renamed Blog', 'description' => 'Desc']]);

// ─── OG IMAGES ────────────────────────────────────────────
group('OG Images');

$ogDir = __DIR__ . '/og-images';
@unlink($ogDir . '/site.png');
@unlink($ogDir . '/published-post.png');

$r = req('GET', '/og/site.png');
assertSame(200, $r['status'], 'GET /og/site.png returns 200');
assertSame('image/png', $r['headers']['content-type'] ?? null, 'site OG is served as image/png');
assertSame('public, max-age=86400', $r['headers']['cache-control'] ?? null, 'site OG sets a 1-day cache');
assertTrue(str_starts_with($r['body'], "\x89PNG\r\n\x1a\n"), 'site OG body is a PNG');
clearstatcache();
assertTrue(is_file($ogDir . '/site.png'), 'site OG is written to the cache');

$r = req('GET', '/og/published-post.png');
assertSame(200, $r['status'], 'GET /og/<published slug>.png returns 200');
assertSame('image/png', $r['headers']['content-type'] ?? null, 'post OG is served as image/png');
assertTrue(str_starts_with($r['body'], "\x89PNG\r\n\x1a\n"), 'post OG body is a PNG');
clearstatcache();
assertTrue(is_file($ogDir . '/published-post.png'), 'post OG is written to the cache');
$png = getimagesize($ogDir . '/published-post.png');
assertSame([1200, 630], [$png[0] ?? 0, $png[1] ?? 0], 'post OG is 1200x630');

$r = req('GET', '/og/nonexistent.png');
assertSame(404, $r['status'], 'GET /og/<unknown>.png returns 404');
assertSame('Not found', $r['body'], 'unknown OG slug returns plain "Not found"');

$r = req('GET', '/og/test-post.png');
assertSame(404, $r['status'], 'GET /og/<draft slug>.png returns 404');

// A stale cache file must not resurrect a draft (or unknown) post's OG card:
// the published check runs before the cache is served.
@mkdir($ogDir, 0755, true);
file_put_contents($ogDir . '/test-post.png', 'stale-draft-og');
file_put_contents($ogDir . '/nonexistent.png', 'stale-unknown-og');
clearstatcache();
assertTrue(is_file($ogDir . '/test-post.png'), 'stale draft OG cache file is planted');
$r = req('GET', '/og/test-post.png');
assertSame(404, $r['status'], 'draft OG returns 404 despite a stale cache file');
assertSame('Not found', $r['body'], 'stale draft OG cache bytes are not served');
$r = req('GET', '/og/nonexistent.png');
assertSame(404, $r['status'], 'unknown OG returns 404 despite a stale cache file');
@unlink($ogDir . '/test-post.png');
@unlink($ogDir . '/nonexistent.png');

// Traversal / non-allowlisted slugs are rejected before any cache path is used.
$r = req('GET', '/og/..%2f..%2findex.png');
assertSame(404, $r['status'], 'an OG traversal slug returns 404');
assertTrue(in_array($r['body'], ['Not found', 'Not Found'], true), 'an OG traversal slug is rejected without an image');
$r = req('GET', '/og/Hello_World.png');
assertSame(404, $r['status'], 'an OG slug outside the allowlist returns 404');

// The site slug is reserved at create and update (site OG collision).
$r = req('POST', '/api/posts', ['headers' => ['X-Auth-Token' => $token], 'json' => ['title' => 'Site', 'body' => 'Reserved slug body']]);
assertSame(201, $r['status'], 'creating a post titled Site succeeds');
assertSame('site-1', $r['json']['slug'] ?? null, 'a post titled Site is suffixed, not given the reserved slug');
$r = req('POST', '/api/posts', ['headers' => ['X-Auth-Token' => $token], 'json' => ['title' => 'Rename Me', 'body' => 'Before rename']]);
assertSame('rename-me', $r['json']['slug'] ?? null, 'rename fixture post is created');
$r = req('PUT', '/api/posts/rename-me', ['headers' => ['X-Auth-Token' => $token], 'json' => ['title' => 'Site', 'body' => 'After rename']]);
assertSame(200, $r['status'], 'renaming a post to Site succeeds');
assertSame('site-2', $r['json']['slug'] ?? null, 'renaming to Site is suffixed past the reserved slug');

$r = req('GET', '/og/published-post.png');
assertSame(file_get_contents($ogDir . '/published-post.png'), $r['body'], 'cached OG bytes are served on the second request');

$r = req('PUT', '/api/posts/published-post', ['headers' => ['X-Auth-Token' => $token], 'json' => ['body' => 'Updated body for OG']]);
assertSame(200, $r['status'], 'updating the post succeeds');
clearstatcache();
assertTrue(!is_file($ogDir . '/published-post.png'), 'a post update clears its OG cache');

$r = req('PUT', '/api/settings', ['headers' => ['X-Auth-Token' => $token], 'json' => ['title' => 'OG Blog']]);
assertSame(200, $r['status'], 'settings update succeeds');
$r = req('GET', '/og/site.png');
clearstatcache();
assertTrue(is_file($ogDir . '/site.png'), 'site OG regenerates after a settings update');
$r = req('PUT', '/api/settings', ['headers' => ['X-Auth-Token' => $token], 'json' => ['title' => 'Renamed Blog']]);
clearstatcache();
assertTrue(!is_file($ogDir . '/site.png'), 'a settings update clears the site OG cache');

// ─── GIST EMBEDS ──────────────────────────────────────────
group('Gist Embeds');

assertSame('abc123def456', extractGistId('https://gist.github.com/user/abc123def456.js'), 'extracts the gist id from a .js URL');
assertSame(null, extractGistId('https://example.com/nope.js'), 'returns null for a non-gist URL');
assertSame('<p>hi</p>', renderGistsInHtml('<p>hi</p>'), 'html without gists is returned unchanged');
assertContains('Unable to load gist', renderGistError('abc123def456'), 'the gist error block offers a fallback');

// Gist fetch hardening (finding 9): pure validators/caps, no network.
assertTrue(gistApiUrlAllowed('https://api.github.com/gists/abc123'), 'gist API URL on api.github.com is allowed');
assertSame(false, gistApiUrlAllowed('http://api.github.com/gists/abc123'), 'plain-http gist API URL is rejected');
assertSame(false, gistApiUrlAllowed('https://api.github.com.evil.example/gists/abc123'), 'lookalike gist API host is rejected');
assertSame(false, gistApiUrlAllowed('https://evil.example/gists/abc123'), 'foreign gist API host is rejected');
assertSame(false, gistApiUrlAllowed('https://api.github.com@evil.example/gists/abc123'), 'userinfo-spoofed gist API URL is rejected');
assertSame(false, gistApiUrlAllowed('https://api.github.com:8443/gists/abc123'), 'non-standard gist API port is rejected');
assertSame('https://api.github.com/gists/abc123', gistRedirectTarget('https://api.github.com/gists/abc123', '/gists/abc123'), 'relative gist redirect stays on api.github.com');
assertSame('https://api.github.com/gists/def456', gistRedirectTarget('https://api.github.com/gists/abc123', 'https://api.github.com/gists/def456'), 'same-host gist redirect is followed');
assertSame(null, gistRedirectTarget('https://api.github.com/gists/abc123', 'https://evil.example/steal'), 'cross-host gist redirect is refused');
assertSame(null, gistRedirectTarget('https://api.github.com/gists/abc123', '//evil.example/steal'), 'protocol-relative gist redirect is refused');
assertSame(null, gistRedirectTarget('https://api.github.com/gists/abc123', 'http://api.github.com/gists/abc123'), 'downgrade gist redirect is refused');
assertSame(null, gistRedirectTarget('https://api.github.com/gists/abc123', null), 'missing gist redirect target is refused');
assertSame(null, httpGetJson('https://evil.example/gists/abc123', 0.1), 'gist fetch refuses a non-api.github.com URL without network');

assertSame('language-php', gistLanguageClass('PHP'), 'known gist language maps to its hljs class');
assertSame('language-cpp', gistLanguageClass('C++'), 'C++ gist language maps to the cpp hljs class');
assertSame('language-bash', gistLanguageClass('Shell'), 'Shell gist language maps to the bash hljs class');
assertSame('', gistLanguageClass('php" onmouseover="alert(1)'), 'crafted gist language yields no class');
assertSame('', gistLanguageClass('NotARealLanguage'), 'unknown gist language yields no class');
assertSame('', gistLanguageClass(null), 'missing gist language yields no class');
$evilFile = renderGistFile('x.php', 'code', 'php"><svg onload=alert(1)>', 'javascript:alert(1)');
assertNotContains('onload', $evilFile, 'crafted gist language cannot inject markup');
assertNotContains('javascript:', $evilFile, 'crafted gist URL cannot inject a javascript: link');
assertContains('href="https://gist.github.com/"', $evilFile, 'crafted gist URL falls back to gist.github.com');

assertSame('https://gist.github.com/user/abc123', gistSafeHtmlUrl('https://gist.github.com/user/abc123', 'fallback'), 'valid gist html_url is kept');
assertSame('fallback', gistSafeHtmlUrl('https://gist.github.com.evil.example/user/abc123', 'fallback'), 'lookalike gist html_url host is rejected');
assertSame('fallback', gistSafeHtmlUrl('http://gist.github.com/user/abc123', 'fallback'), 'plain-http gist html_url is rejected');
assertSame('fallback', gistSafeHtmlUrl('https://gist.github.com@evil.example/user/abc123', 'fallback'), 'userinfo-spoofed gist html_url is rejected');
assertSame('fallback', gistSafeHtmlUrl(['https://gist.github.com/user/abc123'], 'fallback'), 'non-string gist html_url is rejected');
assertSame('fallback', gistSafeHtmlUrl(null, 'fallback'), 'missing gist html_url uses the fallback');

$now = 1_700_000_000;
assertSame('fetch', gistCacheDecision(null, $now), 'uncached gist is fetched');
assertSame('hit', gistCacheDecision(['payload' => '{"files":{}}', 'fetched_at' => $now - 60], $now), 'fresh cached gist is a hit');
assertSame('fetch', gistCacheDecision(['payload' => '{"files":{}}', 'fetched_at' => $now - GIST_CACHE_TTL - 1], $now), 'stale cached gist is refetched');
assertSame('negative', gistCacheDecision(['payload' => '', 'fetched_at' => $now - 60], $now), 'recent gist failure is negative-cached');
assertSame('fetch', gistCacheDecision(['payload' => '', 'fetched_at' => $now - GIST_NEGATIVE_CACHE_TTL - 1], $now), 'expired negative gist cache is retried');

$selection = gistEmbedSelection(['aaa111', 'bbb222', 'aaa111', 'ccc333', 'ddd444'], 2);
assertSame(['aaa111' => true, 'bbb222' => true, 'ccc333' => false, 'ddd444' => false], $selection, 'gist cap allows the first distinct gists and duplicates are free');
assertSame([], gistEmbedSelection([], 2), 'gist cap selection of no gists is empty');

// Negative cache + per-post cap end to end, served from gist_cache (no network):
// a fresh failure row must render the error block instead of refetching.
$deadId = 'deadbeefcafe';
getDb()->prepare('INSERT OR REPLACE INTO gist_cache (gist_id, payload, fetched_at) VALUES (?, ?, ?)')
    ->execute([$deadId, '', time()]);
$deadHtml = renderGistsInHtml('<script src="https://gist.github.com/user/' . $deadId . '.js"></script>');
assertContains('Unable to load gist', $deadHtml, 'negative-cached gist renders the fallback without refetching');

// More distinct gists than the cap: excess degrade to the link fallback even
// though every one of them is cached and would otherwise render.
$manyHtml = '';
for ($i = 0; $i < GIST_MAX_PER_POST + 2; $i++) {
    $capId = sprintf('cafe%04d', $i);
    getDb()->prepare('INSERT OR REPLACE INTO gist_cache (gist_id, payload, fetched_at) VALUES (?, ?, ?)')
        ->execute([$capId, json_encode([
            'html_url' => 'https://evil.example/' . $capId,
            'files' => ['f.txt' => ['filename' => 'f.txt', 'language' => 'Text', 'content' => 'cap-body-' . $i]],
        ]), time()]);
    $manyHtml .= '<script src="https://gist.github.com/user/' . $capId . '.js"></script>';
}
$manyRendered = renderGistsInHtml($manyHtml);
assertSame(GIST_MAX_PER_POST, substr_count($manyRendered, 'class="gist-embed"'), 'at most the capped number of gists render per post');
assertSame(2, substr_count($manyRendered, 'gist-error'), 'excess gists degrade to the link fallback');
assertNotContains('evil.example', $manyRendered, 'cached foreign html_url is never rendered');
assertContains('https://gist.github.com/cafe0000', $manyRendered, 'foreign html_url falls back to the canonical gist URL');
// A duplicate of an already-rendered gist reuses the rendering.
$dupHtml = renderGistsInHtml(
    '<script src="https://gist.github.com/user/cafe0000.js"></script>'
    . '<script src="https://gist.github.com/user/cafe0000.js"></script>'
);
assertSame(2, substr_count($dupHtml, 'cap-body-0'), 'duplicate gist tags both render from one lookup');

$gistId = 'abc123def456';
$gistPayload = json_encode([
    'html_url' => 'https://gist.github.com/user/' . $gistId,
    'files' => [
        'example.php' => ['filename' => 'example.php', 'language' => 'PHP', 'content' => "<?php\necho 'hi';\n"],
    ],
]);
getDb()->prepare('INSERT OR REPLACE INTO gist_cache (gist_id, payload, fetched_at) VALUES (?, ?, ?)')
    ->execute([$gistId, $gistPayload, time()]);

$r = req('POST', '/api/posts', ['headers' => ['X-Auth-Token' => $token], 'json' => [
    'title' => 'Gist Post',
    'body' => "Before\n\n<script src=\"https://gist.github.com/user/$gistId.js\"></script>\n\nAfter",
    'status' => 'published',
]]);
assertSame(201, $r['status'], 'create a post containing a gist');
$gistSlug = $r['json']['slug'] ?? '';

$r = req('GET', '/post/' . $gistSlug);
assertSame(200, $r['status'], 'GET the gist post returns 200');
assertContains('class="gist-embed"', $r['body'], 'the gist script is replaced by an embed');
assertContains('class="gist-file"', $r['body'], 'the embed renders a gist file');
assertContains('class="gist-filename">example.php', $r['body'], 'the embed shows the filename');
assertContains('class="hljs language-php"', $r['body'], 'the code block carries the hljs language hook');
assertContains('&lt;?php', $r['body'], 'gist code is HTML-escaped');
assertContains('View on GitHub', $r['body'], 'the embed links back to GitHub');
assertNotContains('gist.github.com/user/' . $gistId . '.js', $r['body'], 'the original gist script tag is gone');
assertContains('class="gist-file-body"', $r['body'], 'the embed renders the code body');

// ─── PANEL UI ─────────────────────────────────────────────
group('Panel UI');

$r = req('GET', '/panel');
assertSame(302, $r['status'], 'GET /panel redirects anonymous visitors');
assertContains('/login?redirect=', $r['headers']['location'] ?? '', 'the panel redirect targets login');

$r = req('GET', '/posts');
assertSame(302, $r['status'], 'GET /posts redirects');
assertSame('/panel', $r['headers']['location'] ?? '', '/posts redirects to /panel');

$login = webLogin('s3cret-pw', 'admin', '198.51.100.30');
$jar = $login['jar'];
$r = req('GET', '/panel', ['cookie' => $jar]);
assertSame(200, $r['status'], 'GET /panel returns 200 when authenticated');
assertContains('class="panel-layout"', $r['body'], 'panel renders the panel layout');
assertContains('class="panel-nav"', $r['body'], 'panel renders the admin nav');
assertContains('class="panel-logo" href="/panel"', $r['body'], 'panel nav links to the panel');
assertContains('class="panel-search-form"', $r['body'], 'panel renders the search form');
assertContains('data-action="create-post"', $r['body'], 'panel offers a New Post button');
assertContains('class="posts-table"', $r['body'], 'panel lists posts in a table');
assertContains('data-action="edit-post"', $r['body'], 'panel lists editable posts');
assertContains('data-action="delete-post"', $r['body'], 'panel lists deletable posts');
assertContains('id="editForm"', $r['body'], 'panel includes the edit form');
assertContains('id="tiptap-editor"', $r['body'], 'panel includes the Tiptap mount point');
assertContains('esm.sh/@tiptap/core@2.11.7', $r['body'], 'panel loads Tiptap from the CDN');
assertContains('esm.sh/turndown@7.2.4', $r['body'], 'panel loads Turndown from the CDN');
assertNotContains($token, $r['body'], 'panel HTML contains no raw auth token');
assertContains('X-CSRF-Token', $r['body'], 'panel editor authenticates via session + CSRF header');
assertContains('no-store', $r['headers']['cache-control'] ?? '', 'panel sends Cache-Control: no-store');

$r = req('GET', '/panel?q=published', ['cookie' => $jar]);
assertSame(200, $r['status'], 'panel search returns 200');
assertContains('Published Post', $r['body'], 'panel search finds a matching post');
assertContains('class="panel-search-clear"', $r['body'], 'panel search shows a Clear link');

$r = req('GET', '/panel?q=zzzznomatch', ['cookie' => $jar]);
assertSame(200, $r['status'], 'panel search with no hits returns 200');
assertContains('No posts match your search.', $r['body'], 'panel shows an empty search state');

// Pagination: create enough posts to cross the 15-per-page limit.
for ($i = 1; $i <= 16; $i++) {
    req('POST', '/api/posts', ['headers' => ['X-Auth-Token' => $token], 'json' => [
        'title' => 'Bulk Post ' . $i,
        'body' => 'Bulk body ' . $i,
        'status' => 'draft',
    ]]);
}
$r = req('GET', '/panel', ['cookie' => $jar]);
assertContains('id="pagination"', $r['body'], 'panel paginates once it exceeds one page');
assertContains('class="pagination-info"', $r['body'], 'panel shows the page counter');
$r = req('GET', '/panel?page=2', ['cookie' => $jar]);
assertSame(200, $r['status'], 'panel page 2 returns 200');
assertContains('class="pagination-link"', $r['body'], 'panel page 2 links back');

$r = req('GET', '/panel?q=bulk&page=2', ['cookie' => $jar]);
assertContains('&amp;q=bulk', $r['body'], 'panel pagination preserves the query string');

// ─── SETTINGS UI ──────────────────────────────────────────
group('Settings UI');

$r = req('GET', '/settings');
assertSame(302, $r['status'], 'GET /settings redirects anonymous visitors');
assertContains('/login', $r['headers']['location'] ?? '', 'the settings redirect targets login');

$r = req('GET', '/settings', ['cookie' => $jar]);
assertSame(200, $r['status'], 'GET /settings returns 200 when authenticated');
assertContains('class="panel-layout"', $r['body'], 'settings renders the panel layout');
assertContains('class="panel-nav"', $r['body'], 'settings renders the admin nav');
assertContains('href="/panel"', $r['body'], 'settings nav links back to the panel');
assertContains('id="settingsForm"', $r['body'], 'settings has the general form');
assertContains('id="credentialsForm"', $r['body'], 'settings has the credentials form');
assertContains('id="aboutForm"', $r['body'], 'settings has the about form');
assertContains('id="customScriptsForm"', $r['body'], 'settings has the custom scripts form');
assertContains('id="rotateTokenForm"', $r['body'], 'settings has the rotate token form');
assertContains('name="csp_script_domains"', $r['body'], 'settings has the CSP domains field');
assertContains('action="/settings/update"', $r['body'], 'the general form posts to the web route');
assertContains('action="/settings/update-credentials"', $r['body'], 'the credentials form posts to the web route');
assertContains('id="result"', $r['body'], 'settings includes the token result box');
$csrf = csrfFrom($r['body']);
assertTrue($csrf !== '', 'the settings page embeds a CSRF token');

req('PUT', '/api/settings', ['headers' => ['X-Auth-Token' => $token], 'json' => ['title' => 'A & B <C>']]);
$r = req('GET', '/settings', ['cookie' => $jar]);
assertContains('value="A &amp; B &lt;C&gt;"', $r['body'], 'the settings title field is HTML-escaped');
assertContains('A &amp; B &lt;C&gt;', $r['body'], 'the settings page renders the title everywhere');

// General form via the no-JS fallback (form-encoded).
$r = req('POST', '/settings/update', ['cookie' => $jar, 'form' => [
    '_csrf' => $csrf, 'title' => 'Panel Blog', 'author' => 'Panel Author', 'show_docs' => 'on',
]]);
assertSame(302, $r['status'], 'the settings form redirects on success');
assertSame('/settings', $r['headers']['location'] ?? '', 'the settings form redirects to /settings');
$r = req('GET', '/api/settings');
assertSame('Panel Blog', $r['json']['title'] ?? null, 'the web settings form persists the title');
assertSame(true, $r['json']['show_docs'] ?? null, 'a checked show_docs checkbox persists as true');

// Credentials form: mismatch re-renders, match updates and redirects.
$r = req('POST', '/settings/update-credentials', ['cookie' => $jar, 'form' => [
    '_csrf' => $csrf, 'username' => 'admin', 'password' => 'aaa', 'confirmPassword' => 'bbb',
]]);
assertSame(200, $r['status'], 'a password mismatch re-renders the settings page');
assertContains('Passwords do not match', $r['body'], 'the mismatch is reported');

$r = req('POST', '/settings/update-credentials', ['cookie' => $jar, 'form' => [
    '_csrf' => $csrf, 'username' => 'editor', 'password' => 'panel-pass', 'confirmPassword' => 'panel-pass',
]]);
assertSame(302, $r['status'], 'the credentials form redirects on success');
$r = req('POST', '/settings/update-credentials', ['cookie' => $jar, 'form' => ['username' => 'x']]);
assertSame(403, $r['status'], 'the credentials form requires CSRF');

$fresh = webLogin('panel-pass', 'editor', '198.51.100.31');
assertSame(302, $fresh['post']['status'], 'the new web credentials authenticate');
$r = req('GET', '/panel', ['cookie' => $fresh['jar']]);
assertSame(200, $r['status'], 'the new credentials grant panel access');

// ─── SECURITY HARDENING ───────────────────────────────────
group('Security Hardening');

// Protected API routes reject anonymous callers.
$r = req('PUT', '/api/posts/published-post', ['json' => ['title' => 'X']]);
assertSame(401, $r['status'], 'PUT /api/posts/:slug requires a token');
$r = req('DELETE', '/api/posts/published-post');
assertSame(401, $r['status'], 'DELETE /api/posts/:slug requires a token');
$r = req('PUT', '/api/settings/credentials', ['json' => ['username' => 'x']]);
assertSame(401, $r['status'], 'PUT /api/settings/credentials requires a token');
$r = req('POST', '/api/confirm/abc123');
assertSame(401, $r['status'], 'POST /api/confirm/:token requires a token');

// CSRF on the web login/logout forms (checked before the login limiter).
$csrfJar = newSession();
$r = req('POST', '/login', ['cookie' => $csrfJar, 'headers' => ['X-Real-IP' => '203.0.113.7'], 'form' => ['username' => 'admin', 'password' => 'panel-pass']]);
assertSame(403, $r['status'], 'POST /login without CSRF is forbidden');
$r = req('POST', '/logout', ['cookie' => $csrfJar, 'form' => []]);
assertSame(403, $r['status'], 'POST /logout without CSRF is forbidden');

// Open redirect: /login must ignore an off-site redirect target.
$r = req('GET', '/login?redirect=//evil.example');
assertSame(200, $r['status'], 'GET /login returns 200 for an off-site redirect');
assertContains('name="redirect" value="/"', $r['body'], 'an off-site redirect target is reset to /');

// Onboarding rejects form-encoded bodies (cross-site form vector).
$r = req('POST', '/api/onboarding', ['form' => ['title' => 'Owned', 'username' => 'x', 'password' => 'y']]);
assertSame(415, $r['status'], 'form-encoded onboarding is rejected');

// OG path traversal is rejected.
$r = req('GET', '/og/..%2f..%2f..%2findex.png');
assertSame(404, $r['status'], 'an OG slug with traversal is rejected');

// Unknown paths return 404 (HTML page and API).
$r = req('GET', '/no-such-page');
assertSame(404, $r['status'], 'an unknown web path returns 404');
assertContains('could not be found', $r['body'], 'the generic 404 renders the message');
$r = req('GET', '/api/no-such-endpoint');
assertSame(404, $r['status'], 'an unknown API path returns 404');

// ─── WEB MISC ─────────────────────────────────────────────
group('Web Misc');

$onb = viewOnboarding();
assertContains('name="setup_token"', $onb, 'the onboarding form asks for the setup token');
assertContains('<h2>Blog Created!</h2>', $onb, 'the result box uses an h2 title');
assertContains('<h4>Your auth token:</h4>', $onb, 'the token label is an h4');
assertContains('class="token-usage"', $onb, 'the token note carries the token-usage class');
assertContains('<h4>Your recovery key (save it somewhere safe):</h4>', $onb, 'the recovery label is an h4');
assertContains('Use the token in the <code>X-Auth-Token</code> header for all protected API operations.', $onb, 'the result box explains the token header');
assertTrue(strpos($onb, 'X-Auth-Token</code> header') < strpos($onb, 'Save this token!'), 'the token guidance sits above the save warning');
assertContains('Your recovery key is a backup credential.', $onb, 'the result box explains the recovery key');
assertTrue(strpos($onb, 'Your recovery key (save it somewhere safe)') < strpos($onb, 'backup credential'), 'the recovery key explanation follows its value');
assertContains('.onboarding-result .token-warning', cssInline(), 'the tight spacing is a CSS rule, not inline style');
assertNotContains('style="margin', $onb, 'the result box uses no inline spacing styles');

$r = req('GET', '/docs');
assertSame(200, $r['status'], 'GET /docs returns 200');
assertContains('X-Auth-Token', $r['body'], 'the docs page describes API auth');

$r = req('GET', '/onboarding');
assertSame(302, $r['status'], 'GET /onboarding redirects once configured');
assertSame('/', $r['headers']['location'] ?? '', 'onboarding redirects to the home page');

req('PUT', '/api/settings', ['headers' => ['X-Auth-Token' => $token], 'json' => ['custom_scripts' => '<meta name="wtest" content="1">']]);
$r = req('GET', '/');
assertContains('<meta name="wtest" content="1">', $r['body'], 'custom_scripts are injected into the page');
req('PUT', '/api/settings', ['headers' => ['X-Auth-Token' => $token], 'json' => ['custom_scripts' => '']]);

// ─── PUBLIC RENDER PAGINATION (unauthenticated DoS) ───────
group('Public Render Pagination');

// 12 published posts with controlled future dates (newest = 12) plus
// newer drafts sharing the tag/term: drafts must neither leak into nor
// displace any public listing, and totals must count published only.
$renderInsert = getDb()->prepare(
    'INSERT INTO posts (id, title, slug, body, excerpt, cover_image, keywords, meta_description,
                        reading_time, status, tags, created_at, updated_at, published_at)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
);
for ($i = 1; $i <= 12; $i++) {
    $date = sprintf('2027-01-%02dT00:00:00Z', $i);
    $renderInsert->execute([
        "render-page-$i", sprintf('RenderPage %02d', $i), "render-page-$i",
        'renderquixotic body ' . $i, '', '', '', '', 1, 'published',
        '["renderpage"]', $date, $date, $date,
    ]);
}
for ($i = 1; $i <= 3; $i++) {
    $date = sprintf('2027-02-%02dT00:00:00Z', $i);
    $renderInsert->execute([
        "render-draft-$i", "RenderDraft $i", "render-draft-$i",
        'renderquixotic draftsecret ' . str_repeat('# draft ', 2000), '', '', '', '', 1, 'draft',
        '["renderpage","draftonlytag"]', $date, $date, $date,
    ]);
}

// Home/tag listing: SQL page of 10, newest first, total from published only.
$r = req('GET', '/?tag=renderpage');
assertSame(200, $r['status'], 'tagged render listing returns 200');
assertSame(10, substr_count($r['body'], 'class="post-card"'), 'home page 1 shows exactly one page of cards');
assertContains('RenderPage 12', $r['body'], 'home page 1 starts with the newest published post');
assertContains('RenderPage 03', $r['body'], 'home page 1 ends at the tenth newest published post');
assertNotContains('RenderPage 02', $r['body'], 'home page 1 does not load page 2 posts');
assertTrue(
    strpos($r['body'], 'RenderPage 12') < strpos($r['body'], 'RenderPage 11'),
    'home ordering is newest first'
);
assertContains('1 / 2', $r['body'], 'home pagination total counts published posts only');
assertNotContains('RenderDraft', $r['body'], 'home excludes drafts');
assertNotContains('draftsecret', $r['body'], 'home does not leak draft bodies');
assertNotContains('data-filter="draftonlytag"', $r['body'], 'sidebar tags exclude draft-only tags');

$r = req('GET', '/?tag=renderpage&page=2');
assertSame(2, substr_count($r['body'], 'class="post-card"'), 'home page 2 shows the remaining cards');
assertContains('RenderPage 02', $r['body'], 'home page 2 lists the older posts');
assertContains('RenderPage 01', $r['body'], 'home page 2 lists the oldest post');
assertNotContains('RenderPage 12', $r['body'], 'home page 2 does not repeat page 1');
assertContains('2 / 2', $r['body'], 'home page 2 pagination info is correct');
assertNotContains('RenderDraft', $r['body'], 'home page 2 excludes drafts');

// Search: paginated in SQL, drafts excluded from results and totals.
$r = req('GET', '/search?q=renderquixotic');
assertSame(200, $r['status'], 'render search returns 200');
assertSame(10, substr_count($r['body'], 'class="post-card"'), 'search page 1 shows exactly one page of cards');
assertContains('1 / 2', $r['body'], 'search pagination total counts published matches only');
assertNotContains('RenderDraft', $r['body'], 'search excludes drafts');
assertNotContains('draftsecret', $r['body'], 'search does not leak draft bodies');
$searchPage1 = $r['body'];
$r = req('GET', '/search?q=renderquixotic&page=2');
assertSame(2, substr_count($r['body'], 'class="post-card"'), 'search page 2 shows the remaining cards');
assertContains('2 / 2', $r['body'], 'search page 2 pagination info is correct');
for ($i = 1; $i <= 12; $i++) {
    $title = sprintf('RenderPage %02d', $i);
    assertTrue(
        str_contains($searchPage1, $title) xor str_contains($r['body'], $title),
        "search pages partition $title exactly once"
    );
}

// Short-query LIKE fallback is paginated and draft-free too.
$r = req('GET', '/search?q=Re');
assertSame(200, $r['status'], 'short render search returns 200');
assertNotContains('RenderDraft', $r['body'], 'short search excludes drafts');

// API list: published-only SQL page, ordering and totals preserved.
$r = req('GET', '/api/posts?page=1&limit=5');
assertSame(200, $r['status'], 'render API list returns 200');
assertSame(5, count($r['json']['posts'] ?? []), 'API page 1 returns the requested limit');
assertSame(
    ['render-page-12', 'render-page-11', 'render-page-10', 'render-page-9', 'render-page-8'],
    array_column($r['json']['posts'] ?? [], 'slug'),
    'API ordering is newest published first, drafts do not displace'
);
assertTrue(($r['json']['pagination']['total'] ?? 0) >= 12, 'API total counts published posts');
assertSame(
    (int) ceil(($r['json']['pagination']['total'] ?? 0) / 5),
    $r['json']['pagination']['pages'] ?? null,
    'API page count derives from the published total'
);
$apiTotal = $r['json']['pagination']['total'] ?? 0;
$r = req('GET', '/api/posts?page=2&limit=5');
assertSame(
    ['render-page-7', 'render-page-6', 'render-page-5', 'render-page-4', 'render-page-3'],
    array_column($r['json']['posts'] ?? [], 'slug'),
    'API page 2 continues the published ordering'
);
assertSame($apiTotal, $r['json']['pagination']['total'] ?? null, 'API total is stable across pages');
$r = req('GET', '/api/posts?limit=100');
assertNotContains('RenderDraft', $r['body'], 'API list excludes drafts');
assertNotContains('draftsecret', $r['body'], 'API list does not leak draft bodies');
assertTrue(
    array_unique(array_column($r['json']['posts'] ?? [], 'status')) === ['published'],
    'API list returns published status only'
);

// Feed: newest 20 published only.
$r = req('GET', '/feed.xml');
assertSame(200, $r['status'], 'render feed returns 200');
assertTrue(substr_count($r['body'], '<item>') <= 20, 'feed is capped at 20 items');
assertContains('<title>RenderPage 12</title>', $r['body'], 'feed starts from the newest published post');
assertTrue(
    strpos($r['body'], 'RenderPage 12') < strpos($r['body'], 'RenderPage 11'),
    'feed ordering is newest first'
);
assertNotContains('RenderDraft', $r['body'], 'feed excludes drafts');
assertNotContains('draftsecret', $r['body'], 'feed does not leak draft bodies');

// Post page neighbours come from published posts only.
$r = req('GET', '/post/render-page-12');
assertSame(200, $r['status'], 'newest render post returns 200');
assertContains('RenderPage 11', $r['body'], 'post page next neighbour is the older published post');
assertNotContains('RenderDraft', $r['body'], 'a newer draft is not the prev neighbour');
$r = req('GET', '/post/render-page-6');
assertContains('/post/render-page-7', $r['body'], 'post page prev neighbour is the newer published post');
assertContains('/post/render-page-5', $r['body'], 'post page next neighbour is the older published post');

// Page/query caps.
$_GET['page'] = '999999999';
assertSame(MAX_PUBLIC_PAGE, publicPageParam(), 'public page parameter is capped');
$_GET['page'] = '-3';
assertSame(1, publicPageParam(), 'public page parameter floors at 1');
unset($_GET['page']);
assertSame(MAX_SEARCH_QUERY_LENGTH, mb_strlen(cappedSearchQuery(str_repeat('x', 5000))), 'search query is capped');
$r = req('GET', '/api/posts?page=999999999&limit=5');
assertSame(200, $r['status'], 'huge API page returns 200');
assertSame(MAX_PUBLIC_PAGE, $r['json']['pagination']['page'] ?? null, 'huge API page is clamped to the cap');
assertSame([], $r['json']['posts'] ?? null, 'clamped API page beyond the end is empty');
assertSame($apiTotal, $r['json']['pagination']['total'] ?? null, 'clamped API page keeps the published total');
$r = req('GET', '/?tag=renderpage&page=999999999');
assertSame(200, $r['status'], 'huge home page returns 200');
assertNotContains('RenderDraft', $r['body'], 'huge home page excludes drafts');
$r = req('GET', '/search?q=' . urlencode(str_repeat('renderquixotic ', 100)));
assertSame(200, $r['status'], 'oversized search query returns 200');
assertContains('RenderPage', $r['body'], 'oversized search query is truncated, not rejected');
assertNotContains('RenderDraft', $r['body'], 'oversized search query excludes drafts');
// ─── MISC LOW HARDENING ───────────────────────────────────
group('Misc Low Hardening');

// Open redirect: backslash / control / encoded variants are rejected.
assertSame('/', safeRedirectPath('/\\evil.example'), 'backslash redirect is reset to /');
assertSame('/', safeRedirectPath('//evil.example'), 'protocol-relative redirect is reset to /');
assertSame('/', safeRedirectPath('/%5cevil.example'), 'encoded-backslash redirect is reset to /');
assertSame('/', safeRedirectPath('/%2fevil.example'), 'encoded-slash redirect is reset to /');
assertSame('/', safeRedirectPath("/panel\r\nLocation: https://evil.example"), 'control characters in redirect are rejected');
assertSame('/', safeRedirectPath(['x']), 'non-string redirect is reset to /');
assertSame('/panel', safeRedirectPath('/panel'), 'a same-site redirect is kept');
$r = req('GET', '/login?redirect=' . urlencode('/\\evil.example'));
assertContains('name="redirect" value="/"', $r['body'], 'login page resets a backslash redirect target');

// Settings type/length validation (400, never 500).
$r = req('PUT', '/api/settings', ['headers' => ['X-Auth-Token' => $token], 'json' => ['title' => ['x']]]);
assertSame(400, $r['status'], 'PUT settings with an array title returns 400');
$r = req('PUT', '/api/settings', ['headers' => ['X-Auth-Token' => $token], 'json' => ['title' => str_repeat('a', 201)]]);
assertSame(400, $r['status'], 'PUT settings with an overlong title returns 400');
$r = req('PUT', '/api/settings', ['headers' => ['X-Auth-Token' => $token], 'json' => ['custom_scripts' => ['x']]]);
assertSame(400, $r['status'], 'PUT settings with array custom_scripts returns 400');
$r = req('PUT', '/api/settings', ['headers' => ['X-Auth-Token' => $token], 'json' => ['show_docs' => ['x']]]);
assertSame(400, $r['status'], 'PUT settings with array show_docs returns 400');

// Credentials validation + missing username = unchanged (username is 'editor' here).
$r = req('PUT', '/api/settings/credentials', ['headers' => ['X-Auth-Token' => $token], 'json' => ['password' => ['x']]]);
assertSame(400, $r['status'], 'credentials with an array password returns 400');
$stored = getDb()->query("SELECT password_hash FROM settings WHERE id = 'settings'")->fetchColumn();
assertTrue(!verifyPasswordSecret('Array', $stored), 'array password was not stored as "Array"');
$r = req('PUT', '/api/settings/credentials', ['headers' => ['X-Auth-Token' => $token], 'json' => ['password' => 'short']]);
assertSame(400, $r['status'], 'credentials with a short password returns 400');
$r = req('PUT', '/api/settings/credentials', ['headers' => ['X-Auth-Token' => $token], 'json' => ['username' => ['x'], 'password' => 'long-enough']]);
assertSame(400, $r['status'], 'credentials with an array username returns 400');
$r = req('PUT', '/api/settings/credentials', ['headers' => ['X-Auth-Token' => $token], 'json' => ['password' => 'panel-pass']]);
assertSame(200, $r['status'], 'password-only credentials update returns 200');
assertSame('editor', $r['json']['username'] ?? null, 'missing username leaves the username unchanged');
$r = req('PUT', '/api/settings/credentials', ['headers' => ['X-Auth-Token' => $token], 'json' => ['username' => '', 'password' => 'panel-pass']]);
assertSame('editor', $r['json']['username'] ?? null, 'blank username leaves the username unchanged');

// CSRF: empty tokens never validate; the token rotates on login.
assertSame(false, csrfTokenValid('', ''), 'empty CSRF token does not validate against empty');
assertSame(false, csrfTokenValid('abc', ''), 'empty supplied CSRF token is rejected');
assertSame(false, csrfTokenValid('abc', null), 'missing CSRF token is rejected');
assertSame(false, csrfTokenValid('abc', ['abc']), 'array CSRF token is rejected');
assertSame(true, csrfTokenValid('abc', 'abc'), 'matching CSRF token validates');
$rot = webLogin('panel-pass', 'editor', '198.51.100.40');
assertSame(302, $rot['post']['status'], 'login for CSRF rotation succeeds');
$rotCsrf = freshCsrf($rot['jar']);
assertTrue($rot['preCsrf'] !== '' && $rotCsrf !== '' && $rot['preCsrf'] !== $rotCsrf, 'CSRF token rotates on login');
$r = req('POST', '/settings/update', ['cookie' => $rot['jar'], 'form' => ['_csrf' => $rot['preCsrf'], 'title' => 'Stale CSRF']]);
assertSame(403, $r['status'], 'the pre-login CSRF token is rejected after login');
$r = req('POST', '/settings/update', ['cookie' => $rot['jar'], 'form' => ['_csrf' => '', 'title' => 'Empty CSRF']]);
assertSame(403, $r['status'], 'an empty CSRF token is rejected over HTTP');

// Session ini hardening.
$ini = sessionIniSettings();
assertSame('1', $ini['session.use_strict_mode'] ?? null, 'session strict mode is enabled');
assertSame('1', $ini['session.use_only_cookies'] ?? null, 'session only-cookies is enabled');
assertSame('0', $ini['session.use_trans_sid'] ?? null, 'session trans-sid is disabled');

// Generic 500 + display_errors off.
[$status, $contentType, $body] = genericServerErrorResponse('/api/posts');
assertSame(500, $status, 'generic error response is a 500');
assertNotContains('exception', strtolower($body), 'generic API 500 leaks no exception detail');
[$status, $contentType, $body] = genericServerErrorResponse('/panel');
assertSame(500, $status, 'generic web error response is a 500');
assertContains('Internal Server Error', $body, 'generic web 500 is a plain error page');
assertContains("ini_set('display_errors', '0')", file_get_contents(__DIR__ . '/index.php'), 'display_errors is turned off');

// LIKE wildcards match literally in short-query search.
req('POST', '/api/posts', ['headers' => ['X-Auth-Token' => $token], 'json' => ['title' => '100% Coverage', 'body' => 'x', 'status' => 'published']]);
req('POST', '/api/posts', ['headers' => ['X-Auth-Token' => $token], 'json' => ['title' => '1000 Coverage', 'body' => 'x', 'status' => 'published']]);
req('POST', '/api/posts', ['headers' => ['X-Auth-Token' => $token], 'json' => ['title' => 'Under_score Post', 'body' => 'x', 'status' => 'published']]);
req('POST', '/api/posts', ['headers' => ['X-Auth-Token' => $token], 'json' => ['title' => 'UnderXscore Post', 'body' => 'x', 'status' => 'published']]);
$r = req('GET', '/search?q=' . urlencode('%'));
assertContains('100% Coverage', $r['body'], 'searching % finds the literal-percent title');
assertNotContains('1000 Coverage', $r['body'], 'searching % does not act as a wildcard');
$r = req('GET', '/search?q=' . urlencode('_'));
assertContains('Under_score Post', $r['body'], 'searching _ finds the literal-underscore title');
assertNotContains('UnderXscore Post', $r['body'], 'searching _ does not act as a wildcard');
assertSame('100\\%\\_\\\\', escapeLike('100%_\\'), 'escapeLike escapes %, _ and backslash');

// ─── IMPORTER ─────────────────────────────────────────────
group('Importer');

$importScript = __DIR__ . '/import.php';
$importSource = __DIR__ . '/storage/data/posts.json';
if (!is_file($importScript) || !is_file($importSource)) {
    skip('transitional importer or storage/data is absent');
} else {
    $importDb = sys_get_temp_dir() . '/writer_import_test.sqlite';
    @unlink($importDb);
    @unlink($importDb . '-wal');
    @unlink($importDb . '-shm');

    $handle = popen('WRITER_DB_PATH=' . escapeshellarg($importDb) . ' php ' . escapeshellarg($importScript) . ' 2>&1', 'r');
    $importOut = (string) stream_get_contents($handle);
    pclose($handle);

    assertContains('Posts: 92 (published 16, draft 76)', $importOut, 'the dry run counts the corpus');
    assertContains('Posts imported: 92', $importOut, 'the importer inserts all 92 posts');
    assertContains('FTS rebuilt.', $importOut, 'the importer rebuilds the FTS index');

    $idb = new PDO('sqlite:' . $importDb);
    assertSame(92, (int) $idb->query('SELECT COUNT(*) FROM posts')->fetchColumn(), 'the imported DB holds 92 posts');
    assertSame(16, (int) $idb->query("SELECT COUNT(*) FROM posts WHERE status = 'published'")->fetchColumn(), '16 posts import as published');
    assertSame(1, (int) $idb->query('SELECT COUNT(*) FROM settings')->fetchColumn(), 'the settings row imports');
    $fts = (int) $idb->query('SELECT COUNT(*) FROM posts_fts WHERE posts_fts MATCH \'"blog"\'')->fetchColumn();
    assertTrue($fts > 0, 'the rebuilt FTS index is searchable');

    @unlink($importDb);
    @unlink($importDb . '-wal');
    @unlink($importDb . '-shm');
}

// ─── AUTH TOKEN HASH AT REST ──────────────────────────────
group('Auth Token Hash At Rest');

// Only sha256(raw token) is persisted; the raw token still authenticates.
$stored = getDb()->query("SELECT auth_token FROM settings WHERE id = 'settings'")->fetchColumn();
assertSame('sha256:' . hash('sha256', $token), $stored, 'DB stores sha256(auth_token), prefixed');
assertTrue($stored !== $token, 'DB does not store the raw auth token');
$r = req('PUT', '/api/settings', ['headers' => ['X-Auth-Token' => $token], 'json' => ['description' => 'Desc']]);
assertSame(200, $r['status'], 'API token auth still works against the stored hash');
assertNotContains($stored, $r['body'], 'settings response contains no token hash');
$r = req('POST', '/api/posts', ['headers' => ['X-Auth-Token' => $stored], 'json' => ['title' => 'Hash As Token', 'body' => 'x']]);
assertSame(401, $r['status'], 'the stored hash itself is not a usable token');

// custom_scripts run on public pages only, never on auth pages; no raw
// token in admin HTML; authenticated pages are no-store.
req('PUT', '/api/settings', ['headers' => ['X-Auth-Token' => $token], 'json' => ['custom_scripts' => '<script>window.__wtestCustom = 1;</script>']]);
$login = webLogin('panel-pass', 'editor', '198.51.100.40');
assertSame(302, $login['post']['status'], 'password login works with a hashed token at rest');
$jar = $login['jar'];
$r = req('GET', '/', ['cookie' => $jar]);
assertContains('__wtestCustom', $r['body'], 'custom_scripts still render on the public home page');
$r = req('GET', '/panel', ['cookie' => $jar]);
assertSame(200, $r['status'], 'panel loads for the session');
assertNotContains('__wtestCustom', $r['body'], 'custom_scripts are not rendered on /panel');
assertNotContains($token, $r['body'], 'panel HTML has no raw auth token');
assertContains('no-store', $r['headers']['cache-control'] ?? '', '/panel sends Cache-Control: no-store');
$r = req('GET', '/settings', ['cookie' => $jar]);
assertSame(200, $r['status'], 'settings loads for the session');
assertNotContains('<script>window.__wtestCustom', $r['body'], 'custom_scripts are not executed on /settings (escaped textarea only)');
assertNotContains($token, $r['body'], 'settings HTML has no raw auth token');
assertContains('X-CSRF-Token', $r['body'], 'settings JS authenticates via session + CSRF header');
assertContains('no-store', $r['headers']['cache-control'] ?? '', '/settings sends Cache-Control: no-store');
$csrf = csrfFrom($r['body']);
assertTrue($csrf !== '', 'settings page embeds a CSRF token for the API calls');
$r = req('GET', '/login');
assertNotContains('__wtestCustom', $r['body'], 'custom_scripts are not rendered on /login');
assertContains('no-store', $r['headers']['cache-control'] ?? '', '/login sends Cache-Control: no-store');

// Session cookie + CSRF header can mutate; session alone cannot.
$r = req('PUT', '/api/settings', ['cookie' => $jar, 'headers' => ['X-CSRF-Token' => $csrf], 'json' => ['title' => 'Session CSRF Blog', 'custom_scripts' => '']]);
assertSame(200, $r['status'], 'session + CSRF mutation succeeds');
assertSame('Session CSRF Blog', $r['json']['title'] ?? null, 'session + CSRF mutation persisted');
$r = req('PUT', '/api/settings', ['cookie' => $jar, 'json' => ['title' => 'No CSRF Blog']]);
assertSame(403, $r['status'], 'session mutation without CSRF is rejected');
$r = req('GET', '/api/settings');
assertSame('Session CSRF Blog', $r['json']['title'] ?? null, 'rejected mutation did not persist');
$r = req('POST', '/api/posts', ['cookie' => $jar, 'headers' => ['X-CSRF-Token' => $csrf], 'json' => ['title' => 'Session Post', 'body' => 'via session']]);
assertSame(201, $r['status'], 'session + CSRF can create a post');
$r = req('POST', '/api/posts', ['cookie' => $jar, 'json' => ['title' => 'No CSRF Post', 'body' => 'x']]);
assertSame(403, $r['status'], 'session post creation without CSRF is rejected');
$r = req('GET', '/api/posts/session-post', ['cookie' => $jar]);
assertSame(200, $r['status'], 'session cookie alone can read a draft (panel editor)');

// Legacy plaintext token: still authenticates, then upgrades to the hash.
$legacyToken = bin2hex(random_bytes(32));
getDb()->prepare("UPDATE settings SET auth_token = ? WHERE id = 'settings'")->execute([$legacyToken]);
$r = req('POST', '/api/posts', ['headers' => ['X-Auth-Token' => $legacyToken], 'json' => ['title' => 'Legacy Token Post', 'body' => 'x']]);
assertSame(201, $r['status'], 'a legacy plaintext token still authenticates');
$stored = getDb()->query("SELECT auth_token FROM settings WHERE id = 'settings'")->fetchColumn();
assertSame('sha256:' . hash('sha256', $legacyToken), $stored, 'legacy token is upgraded to its hash on use');
$r = req('POST', '/api/posts', ['headers' => ['X-Auth-Token' => $legacyToken], 'json' => ['title' => 'Legacy Token Post 2', 'body' => 'x']]);
assertSame(201, $r['status'], 'the same token still authenticates after the upgrade');
$token = $legacyToken;

// Legacy plaintext + password login: upgraded, session carries no raw token.
$legacyToken = bin2hex(random_bytes(32));
getDb()->prepare("UPDATE settings SET auth_token = ? WHERE id = 'settings'")->execute([$legacyToken]);
$login = webLogin('panel-pass', 'editor', '198.51.100.41');
assertSame(302, $login['post']['status'], 'password login works with a legacy plaintext token row');
$stored = getDb()->query("SELECT auth_token FROM settings WHERE id = 'settings'")->fetchColumn();
assertSame('sha256:' . hash('sha256', $legacyToken), $stored, 'password login upgrades the legacy token row');
$r = req('GET', '/panel', ['cookie' => $login['jar']]);
assertSame(200, $r['status'], 'panel loads after the legacy upgrade');
assertNotContains($legacyToken, $r['body'], 'panel HTML has no legacy raw token');
$token = $legacyToken;

summary();