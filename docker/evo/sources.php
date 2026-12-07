<?php
/**
 * Package sources of PACKAGES=github (docker/evo/sources.lock).
 *
 *   php sources.php fetch LOCK TEMPLATE   image build: download the github rows by commit into
 *                                         /evo and /packages/<name>, write /composer.json
 *   php sources.php pin LOCK              rewrite LOCK: every row to the current head of its ref
 *
 * A row is installed from Packagist when a release has the same code as the pinned ref (only docs,
 * tests or CI files differ), otherwise from a GitHub tarball of the commit as a path package.
 * GitHub access: /run/secrets/github_token (build) or GITHUB_TOKEN (pin); only needed while some
 * repositories are private. The token is never printed.
 */

declare(strict_types=1);

const COLUMNS = ['name', 'source', 'repo', 'ref', 'commit', 'package', 'version'];
// Paths whose changes do not make a release differ from the branch.
const NON_CODE = '~(^|/)(README|CHANGELOG|LICENSE|CONTRIBUTING)[^/]*$|\.md$|^docs/|^tests/|^\.github/|^\.gitattributes$|^\.gitignore$|^phpunit\.xml(\.dist)?$~i';

function fail(string $message): never
{
    fwrite(STDERR, $message . PHP_EOL);
    exit(1);
}

function token(): string
{
    $file = '/run/secrets/github_token';
    $token = is_readable($file) ? trim((string) file_get_contents($file)) : '';
    return $token !== '' ? $token : trim((string) getenv('GITHUB_TOKEN'));
}

/** @return list<array<string, string>> */
function readLock(string $file): array
{
    $rows = [];
    foreach (file($file, FILE_IGNORE_NEW_LINES) ?: [] as $n => $line) {
        $line = trim(str_replace("\r", '', $line));
        if ($line === '' || $line[0] === '#') {
            continue;
        }
        $cells = preg_split('~\s+~', $line);
        if ($cells[0] === COLUMNS[0]) {
            continue; // the column header
        }
        count($cells) === count(COLUMNS) || fail("$file line " . ($n + 1) . ': expected ' . implode(' ', COLUMNS));
        $row = array_combine(COLUMNS, $cells);
        in_array($row['source'], ['github', 'packagist'], true) || fail("$file line " . ($n + 1) . ": source is github or packagist");
        $rows[] = $row;
    }
    return $rows;
}

/** @return array{0: int, 1: string} status and body; GitHub API calls carry the token when there is one */
function get(string $url, ?string $saveTo = null): array
{
    $headers = ['User-Agent: evo-shop-demo-sources'];
    $token = token();
    if ($token !== '' && str_starts_with($url, 'https://api.github.com/')) {
        $headers[] = 'Authorization: Bearer ' . $token;
        $headers[] = 'Accept: application/vnd.github+json';
    }
    $ch = curl_init($url);
    $out = $saveTo !== null ? fopen($saveTo, 'wb') : null;
    curl_setopt_array($ch, [CURLOPT_HTTPHEADER => $headers, CURLOPT_FOLLOWLOCATION => true, CURLOPT_CONNECTTIMEOUT => 20,
        CURLOPT_TIMEOUT => 600, CURLOPT_FAILONERROR => false]
        + ($out !== null ? [CURLOPT_FILE => $out] : [CURLOPT_RETURNTRANSFER => true]));
    $body = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $error = curl_error($ch);
    curl_close($ch);
    if ($out !== null) {
        fclose($out);
    }
    if ($status === 0) {
        fail("network error for " . preg_replace('~\?.*$~', '', $url) . ": $error");
    }
    return [$status, is_string($body) ? $body : ''];
}

function api(string $path): ?array
{
    [$status, $body] = get('https://api.github.com/' . ltrim($path, '/'));
    if ($status === 404) {
        return null;
    }
    $status === 200 || fail("GitHub API $path: HTTP $status " . substr($body, 0, 200) . (token() === '' ? ' (no token: rate limits are low)' : ''));
    return json_decode($body, true);
}

function download(array $row, string $target): void
{
    $tgz = tempnam(sys_get_temp_dir(), 'src');
    // Public repositories: codeload (no API rate limit). With a token: the API, which also serves private ones.
    $url = token() !== ''
        ? "https://api.github.com/repos/{$row['repo']}/tarball/{$row['commit']}"
        : "https://codeload.github.com/{$row['repo']}/tar.gz/{$row['commit']}";
    [$status] = get($url, $tgz);
    if ($status !== 200) {
        fail("Cannot download {$row['repo']} at " . substr($row['commit'], 0, 12) . " (HTTP $status). "
            . (token() === ''
                ? 'The repository is private: set GITHUB_TOKEN to a token with read access, or sign in with `gh auth login`.'
                : 'The token has no read access to this repository, or the commit does not exist.'));
    }
    $tmp = sys_get_temp_dir() . '/x-' . $row['name'];
    @mkdir($tmp, 0777, true);
    passthru('tar -xzf ' . escapeshellarg($tgz) . ' -C ' . escapeshellarg($tmp), $code);
    $code === 0 || fail("cannot unpack {$row['repo']}");
    unlink($tgz);
    $top = glob($tmp . '/*', GLOB_ONLYDIR) ?: [];
    count($top) === 1 || fail("unexpected tarball layout of {$row['repo']}");
    @mkdir(dirname($target), 0777, true);
    rename($top[0], $target) || fail("cannot move {$row['repo']} to $target");
    echo "github     {$row['name']} {$row['repo']}@" . substr($row['commit'], 0, 12) . PHP_EOL;
}

function fetch(string $lock, string $template): void
{
    $composer = json_decode((string) file_get_contents($template), true) ?: fail("bad template $template");
    $out = rtrim((string) getenv('SOURCES_ROOT'), '/'); // the image root; another folder for a dry run
    $repositories = [];
    $require = [];
    foreach (readLock($lock) as $row) {
        if ($row['name'] === 'evolution') {
            download($row, "$out/evo");
            continue;
        }
        if ($row['source'] === 'packagist') {
            $require[$row['package']] = $row['version'];
            echo "packagist  {$row['name']} {$row['package']} {$row['version']}" . PHP_EOL;
            continue;
        }
        download($row, "$out/packages/{$row['name']}");
        if ($row['version'] !== '-') {
            // A path package has no version of its own; dependants may need one (sCommerce: seiger/sgallery ^1.5).
            $file = "$out/packages/{$row['name']}/composer.json";
            $json = json_decode((string) file_get_contents($file), true);
            $json['version'] = $row['version'];
            file_put_contents($file, json_encode($json, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        }
        $repositories[] = ['type' => 'path', 'url' => "../../../../../packages/{$row['name']}", 'options' => ['symlink' => false]];
        $require[$row['package']] = '*@dev';
    }
    is_dir("$out/evo") || fail("$lock has no evolution row");
    @mkdir("$out/packages", 0777, true);
    $composer['repositories'] = array_merge($repositories, $composer['repositories'] ?? []);
    $composer['require'] = $require + ($composer['require'] ?? []);
    file_put_contents("$out/composer.json", json_encode($composer, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL);
}

/** Newest stable release on Packagist: [version, source commit], or null when the package is not there. */
function packagistLatest(string $package): ?array
{
    if ($package === '-') {
        return null;
    }
    [$status, $body] = get("https://repo.packagist.org/p2/$package.json");
    if ($status === 404) {
        return null;
    }
    $status === 200 || fail("Packagist $package: HTTP $status");
    $versions = json_decode($body, true)['packages'][$package] ?? [];
    $current = [];
    foreach ($versions as $entry) {
        // Composer's minified metadata: each entry only lists what changed since the previous one.
        foreach ($entry as $key => $value) {
            if ($value === '__unset') {
                unset($current[$key]);
            } else {
                $current[$key] = $value;
            }
        }
        if (preg_match('~^\d+\.\d+\.\d+\.\d+$~', (string) ($current['version_normalized'] ?? ''))) {
            return [ltrim((string) $current['version'], 'v'), (string) ($current['source']['reference'] ?? '')];
        }
    }
    return null;
}

/** True when the release commit has the same code as the branch head (only NON_CODE paths differ). */
function sameCode(string $repo, string $release, string $head): bool
{
    if ($release === $head) {
        return true;
    }
    $compare = api("repos/$repo/compare/$release...$head");
    if ($compare === null || !in_array($compare['status'] ?? '', ['identical', 'ahead'], true)) {
        return false;
    }
    foreach ($compare['files'] ?? [] as $file) {
        if (!preg_match(NON_CODE, (string) $file['filename'])) {
            return false;
        }
    }
    return true;
}

function pin(string $lock): void
{
    $rows = readLock($lock);
    foreach ($rows as &$row) {
        $latest = packagistLatest($row['package']);
        if ($row['ref'] === 'release') {
            $latest ?? fail("{$row['name']}: ref release, but {$row['package']} has no stable release on Packagist");
            [$row['source'], $row['version'], $row['commit']] = ['packagist', $latest[0], $latest[1]];
        } else {
            $head = api("repos/{$row['repo']}/commits/{$row['ref']}")['sha']
                ?? fail("{$row['repo']}: no ref {$row['ref']}" . (token() === '' ? ' (private? set GITHUB_TOKEN or sign in with gh)' : ''));
            if ($row['name'] !== 'evolution' && $latest !== null && sameCode($row['repo'], $latest[1], $head)) {
                [$row['source'], $row['version'], $row['commit']] = ['packagist', $latest[0], $latest[1]];
            } else {
                $row['source'] = 'github';
                $row['commit'] = $head;
                $row['version'] = $latest !== null && preg_match('~^v?(\d+)\.(\d+)~', $latest[0], $m) ? "$m[1].$m[2].x-dev" : '-';
            }
        }
        printf("%-12s %-9s %s %s%s\n", $row['name'], $row['source'], $row['repo'], substr($row['commit'], 0, 12),
            $row['version'] !== '-' ? " {$row['version']}" : '');
    }
    unset($row);

    $header = [];
    foreach (file($lock, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        if (!str_starts_with(ltrim($line), '#')) {
            break;
        }
        $header[] = rtrim($line, "\r");
    }
    $widths = array_map(static fn($c) => max(strlen($c), ...array_map(static fn($r) => strlen($r[$c]), $rows)), COLUMNS);
    $format = implode('  ', array_map(static fn($w) => "%-{$w}s", array_slice($widths, 0, -1))) . "  %s\n";
    $out = implode("\n", $header) . "\n" . rtrim(vsprintf($format, COLUMNS)) . "\n";
    foreach ($rows as $row) {
        $out .= rtrim(vsprintf($format, array_values($row))) . "\n";
    }
    file_put_contents($lock, $out);
}

$argv[1] ?? fail('usage: sources.php fetch LOCK TEMPLATE | pin LOCK');
match ($argv[1]) {
    'fetch' => fetch($argv[2] ?? fail('fetch LOCK TEMPLATE'), $argv[3] ?? fail('fetch LOCK TEMPLATE')),
    'pin' => pin($argv[2] ?? fail('pin LOCK')),
    default => fail('usage: sources.php fetch LOCK TEMPLATE | pin LOCK'),
};
