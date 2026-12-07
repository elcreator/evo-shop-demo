<?php
/**
 * LOCAL MOCK of the ai.artur.work gateway for aIMage on the evo-shop-demo stand.
 *
 * The web container starts it from the site root (docker/evo/entrypoint.sh):
 *   php -S 0.0.0.0:9300 /usr/local/share/evo-demo/aimage-mock.php
 * and aIMage points at it with gateway.base_url = http://evo:9300/api/v1 and the key mock-demo-key.
 *
 * Nothing here talks to a real model: the "planner" is a scripted tool-calling
 * reply chosen from the instruction text, and the "image models" draw with GD.
 * Every produced picture carries a "local mock gateway" label.
 */

const STATE = '/tmp/aimage-mock';
const CATALOG = '/usr/local/share/evo-demo/aimage-models.json'; // aIMage's own test fixture, copied at build time

@mkdir(STATE . '/tasks', 0777, true);
@mkdir(STATE . '/uploads', 0777, true);

$method = $_SERVER['REQUEST_METHOD'];
$path = preg_replace('#^/api/v1#', '', parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
$key = $_SERVER['HTTP_X_API_KEY'] ?? '';

function out($data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function body(): array
{
    return json_decode(file_get_contents('php://input'), true) ?: [];
}

function logline(string $line): void
{
    file_put_contents(STATE . '/requests.log', date('H:i:s') . ' ' . $line . "\n", FILE_APPEND);
}

logline("$method $path");

if ($method === 'GET' && $path === '/models') {
    header('Content-Type: application/json');
    readfile(CATALOG);
    exit;
}

// Only dummy keys starting with "mock-" are accepted; anything else is "rejected".
if (!str_starts_with($key, 'mock-')) {
    out(['error' => ['message' => 'Invalid API key (local mock gateway accepts only mock-* keys)']], 401);
}

if ($method === 'GET' && $path === '/account') {
    out([
        'balanceEur' => 18.40,
        'lowBalance' => false,
        'lowBalanceThresholdEur' => 2.0,
        'key' => ['capEur' => 25.0, 'spentEur' => 6.60, 'period' => 'month', 'resetsAt' => '2027-01-01T00:00:00Z'],
    ]);
}

if ($method === 'POST' && ($path === '/messages' || $path === '/chat/completions')) {
    $req = body();
    // The tool names aIMage offered this turn (it offers the gallery tools only when sGallery exists).
    $offered = array_map(fn ($t) => $t['name'] ?? ($t['function']['name'] ?? ''), (array) ($req['tools'] ?? []));
    logline('offered: ' . implode(',', $offered));
    [$text, $calls] = plan(normalise($req, $path === '/messages'), $offered);
    logline('planner: ' . implode(',', array_column($calls, 'name')));
    if ($path === '/messages') {
        $content = [];
        if ($text !== '') {
            $content[] = ['type' => 'text', 'text' => $text];
        }
        foreach ($calls as $i => $c) {
            $content[] = ['type' => 'tool_use', 'id' => 'toolu_mock_' . uniqid() . $i, 'name' => $c['name'], 'input' => (object) $c['input']];
        }
        out(['id' => 'msg_mock_' . uniqid(), 'type' => 'message', 'role' => 'assistant', 'model' => $req['model'] ?? '',
            'content' => $content, 'stop_reason' => $calls ? 'tool_use' : 'end_turn',
            'usage' => ['input_tokens' => 1800, 'output_tokens' => 240]]);
    }
    $toolCalls = [];
    foreach ($calls as $i => $c) {
        $toolCalls[] = ['id' => 'call_mock_' . uniqid() . $i, 'type' => 'function',
            'function' => ['name' => $c['name'], 'arguments' => json_encode((object) $c['input'])]];
    }
    out(['id' => 'chatcmpl-mock', 'object' => 'chat.completion', 'model' => $req['model'] ?? '',
        'choices' => [['index' => 0, 'finish_reason' => $calls ? 'tool_calls' : 'stop',
            'message' => array_filter(['role' => 'assistant', 'content' => $text, 'tool_calls' => $toolCalls ?: null])]],
        'usage' => ['prompt_tokens' => 1800, 'completion_tokens' => 240]]);
}

if ($method === 'POST' && $path === '/images/generations') {
    $req = body();
    $n = max(1, (int) ($req['options']['n'] ?? $req['n'] ?? 1));
    out(['taskId' => newTask(['kind' => 'generate', 'prompt' => (string) ($req['prompt'] ?? ''), 'n' => $n,
        'size' => (string) ($req['size'] ?? '1536x1024'), 'model' => (string) ($req['model'] ?? '')])]);
}

if ($method === 'POST' && in_array($path, ['/images/edits', '/images/variations', '/images/upscale'], true)) {
    $file = $_FILES['image'] ?? null;
    if (is_array($file) && is_array($file['tmp_name'])) {
        $file = ['tmp_name' => $file['tmp_name'][0], 'name' => $file['name'][0]];
    }
    if (!$file || !is_file($file['tmp_name'])) {
        out(['error' => ['message' => 'image is required']], 422);
    }
    $src = STATE . '/uploads/src-' . uniqid() . '.bin';
    copy($file['tmp_name'], $src);
    $kind = ['/images/edits' => 'edit', '/images/variations' => 'variate', '/images/upscale' => 'upscale'][$path];
    out(['taskId' => newTask(['kind' => $kind, 'src' => $src, 'prompt' => (string) ($_POST['prompt'] ?? ''),
        'n' => max(1, (int) ($_POST['n'] ?? 1)), 'scale' => max(2, (int) ($_POST['scale'] ?? 2)), 'name' => $file['name']])]);
}

if ($method === 'GET' && preg_match('#^/images/status/([^/]+)/([A-Za-z0-9_-]+)$#', $path, $m)) {
    $file = STATE . '/tasks/' . $m[2] . '.json';
    if (!is_file($file)) {
        out(['error' => ['message' => 'unknown task']], 404);
    }
    $task = json_decode(file_get_contents($file), true);
    if (microtime(true) < $task['ready_at']) {
        out((object) []); // unfinished: 200 with an empty body, as the real gateway answers
    }
    out(['data' => render($task), 'provenance' => ['run_id' => 'mock-run-' . $m[2], 'vendor_model' => 'local-mock-gd',
        'note' => 'Produced by the local mock gateway used for the demo recording.']]);
}

if ($method === 'POST' && $path === '/uploads') {
    $file = $_FILES['image'] ?? null;
    $id = 'up_' . uniqid();
    copy($file['tmp_name'], STATE . '/uploads/' . $id . '.bin');
    file_put_contents(STATE . '/uploads/' . $id . '.name', $file['name']);
    out(['id' => $id]);
}

if ($method === 'POST' && $path === '/images/analyze') {
    $req = body();
    $id = preg_replace('/[^A-Za-z0-9_]/', '', (string) ($req['upload'] ?? ''));
    $bin = STATE . '/uploads/' . $id . '.bin';
    if (!is_file($bin)) {
        out(['error' => ['message' => 'unknown upload']], 404);
    }
    $name = (string) @file_get_contents(STATE . '/uploads/' . $id . '.name');
    $im = imagecreatefromstring(file_get_contents($bin));
    out(['alt' => ['text' => altFor($name), 'lang' => (string) ($req['lang'] ?? 'en')],
        'colors' => colors($im), 'focal' => focal($im), 'run_id' => 'mock-run-' . $id]);
}

out(['error' => ['message' => "local mock gateway: no route for $method $path"]], 404);

// ----------------------------------------------------------------------
// Scripted planner
// ----------------------------------------------------------------------

/** Both dialects to one list of [role, text|null, tools[], results[]]. */
function normalise(array $req, bool $anthropic): array
{
    $turns = [];
    foreach ((array) ($req['messages'] ?? []) as $m) {
        $role = $m['role'] ?? 'user';
        $content = $m['content'] ?? '';
        if ($role === 'system') {
            continue;
        }
        if ($role === 'tool') {
            $turns[] = ['role' => 'tool', 'text' => null, 'tools' => [], 'results' => [(string) $content]];
            continue;
        }
        if (is_string($content) || $content === null) {
            $tools = [];
            foreach ((array) ($m['tool_calls'] ?? []) as $c) {
                $tools[] = $c['function']['name'] ?? '';
            }
            $turns[] = ['role' => $role, 'text' => (string) $content, 'tools' => $tools, 'results' => []];
            continue;
        }
        $text = ''; $tools = []; $results = [];
        foreach ($content as $block) {
            $type = $block['type'] ?? '';
            if ($type === 'text') { $text .= $block['text']; }
            if ($type === 'tool_use') { $tools[] = $block['name']; }
            if ($type === 'tool_result') { $results[] = is_string($block['content']) ? $block['content'] : json_encode($block['content']); }
        }
        $turns[] = ['role' => $results ? 'tool' : $role, 'text' => $text, 'tools' => $tools, 'results' => $results];
    }
    return $turns;
}

function plan(array $turns, array $offered = []): array
{
    $userTexts = [];
    $used = [];
    $lastResults = [];
    foreach ($turns as $t) {
        if ($t['role'] === 'user' && $t['text'] !== '' && !str_starts_with($t['text'], 'Do not reply with prose')) {
            $userTexts[] = $t['text'];
        }
        if ($t['role'] === 'assistant') { $used = array_merge($used, $t['tools']); }
        if ($t['role'] === 'tool') { $lastResults = $t['results']; }
    }
    $instruction = strtolower($userTexts[0] ?? '');
    $latest = strtolower(end($userTexts) ?: '');
    $folder = preg_match('#(assets/images[\w/-]*)#', $instruction, $m) ? rtrim($m[1], '/') : 'assets/images';

    // Scenario: a document's sGallery. Answers from the tool list aIMage actually offered.
    if (str_contains($instruction, 'gallery')) {
        if (!in_array('plan_gallery_alt', $offered, true)) {
            return ['', [['name' => 'ask_user', 'input' => [
                'question' => 'This site has no sGallery, so no gallery tools were offered to me - I cannot attach images to a document gallery or write gallery alt text. Shall I write alt text for a folder of images instead?',
            ]]]];
        }
        $doc = preg_match('/document\s+(\d+)/', $instruction, $m) ? (int) $m[1] : 1;
        return ['', [
            ['name' => 'plan_gallery_alt', 'input' => ['document_id' => $doc, 'lang' => 'en', 'context' => 'spring collection of a furniture and homeware shop']],
            ['name' => 'finish', 'input' => ['summary' => "Write English alt text for the gallery of document $doc"]],
        ]];
    }

    // Scenario: generate hero images. Ask first, then plan in several steps.
    if (preg_match('/hero|generate|banner/', $instruction)) {
        if (!in_array('ask_user', $used, true)) {
            return ['', [['name' => 'ask_user', 'input' => [
                'question' => 'How many hero images would you like, and at what quality? Wide 1536×1024 frames suit the homepage slider.',
                'options' => ['6 wide images, medium quality', '24 wide images, high quality'],
            ]]]];
        }
        $count = preg_match('/(\d+)/', $latest, $m) ? max(1, min(48, (int) $m[1])) : 6;
        $quality = str_contains($latest, 'high') ? 'high' : (str_contains($latest, 'low') ? 'low' : 'medium');
        $moods = [
            'first light, thin mist drifting over still water' => 'mist',
            'pink alpenglow on the snowy peaks' => 'alpenglow',
            'an old wooden jetty in the foreground' => 'jetty',
            'tall pines framing the shore' => 'pines',
            'a perfect mirror reflection of the mountains' => 'mirror',
            'a canoe resting on the pebble beach' => 'canoe',
        ];
        $steps = max(1, min(6, (int) ceil($count / 4)));
        $per = (int) ceil($count / $steps);
        $calls = [];
        $left = $count;
        foreach (array_slice($moods, 0, $steps, true) as $mood => $slug) {
            $n = min($per, $left);
            $left -= $n;
            $calls[] = ['name' => 'plan_generate', 'input' => [
                'prompt' => 'Photorealistic wide hero image of a mountain lake at dawn, ' . $mood . ', soft golden light, calm atmosphere, no text',
                'count' => $n, 'size' => '1536x1024', 'quality' => $quality, 'basename' => 'lake-dawn-' . $slug,
            ]];
        }
        $calls[] = ['name' => 'finish', 'input' => ['summary' => "Generate $count wide hero images of a mountain lake at dawn in $steps moods ($quality quality)"]];
        return ['', $calls];
    }

    $wantsList = preg_match('/warm|vintage|edit|retouch|upscale|variation|alt text|alt-text|describe/', $instruction);
    if ($wantsList && !in_array('list_images', $used, true)) {
        return ['', [['name' => 'list_images', 'input' => ['folder' => $folder, 'recursive' => false]]]];
    }
    if ($wantsList) {
        $paths = [];
        foreach ($lastResults as $r) {
            foreach (preg_split('/\R/', $r) as $line) {
                if (preg_match('#^(\S+\.(?:jpe?g|png|webp|gif)) \(#i', trim($line), $m)) { $paths[] = $m[1]; }
            }
        }
        if (!$paths) {
            return ['', [['name' => 'ask_user', 'input' => ['question' => "I found no images in \"$folder\". Which folder should I use?"]]]];
        }
        if (str_contains($instruction, 'upscale')) {
            return ['', [
                ['name' => 'plan_upscale', 'input' => ['paths' => $paths, 'scale' => 2]],
                ['name' => 'finish', 'input' => ['summary' => 'Upscale ' . count($paths) . ' image(s) from ' . $folder . ' to twice their size']],
            ]];
        }
        if (str_contains($instruction, 'variation')) {
            return ['', [
                ['name' => 'plan_variate', 'input' => ['paths' => $paths, 'count' => 2, 'prompt' => 'Same person and framing, different background colour']],
                ['name' => 'finish', 'input' => ['summary' => 'Make 2 variations of each of ' . count($paths) . ' image(s) in ' . $folder]],
            ]];
        }
        if (preg_match('/alt|describe/', $instruction)) {
            return ['', [
                ['name' => 'plan_analyze', 'input' => ['paths' => $paths, 'lang' => 'en', 'context' => 'online furniture and homeware shop']],
                ['name' => 'finish', 'input' => ['summary' => 'Write alt text, dominant colours and a focal point for ' . count($paths) . ' image(s) in ' . $folder]],
            ]];
        }
        return ['', [
            ['name' => 'plan_edit', 'input' => ['paths' => $paths,
                'prompt' => 'Give the photo a warm, vintage film look: golden tones, soft contrast, gentle vignette. Keep the product unchanged.']],
            ['name' => 'finish', 'input' => ['summary' => 'Give ' . count($paths) . ' photo(s) in ' . $folder . ' a warm vintage look (originals kept)']],
        ]];
    }

    return ['', [['name' => 'ask_user', 'input' => ['question' => 'What should happen to the images: generate new ones, edit, upscale or describe existing ones?']]]];
}

// ----------------------------------------------------------------------
// Fake image models (GD)
// ----------------------------------------------------------------------

function newTask(array $task): string
{
    $id = 'mock' . bin2hex(random_bytes(6));
    // Finishes a few seconds later, so the page shows queued / polling / done.
    $task['ready_at'] = microtime(true) + 4 + random_int(0, 8);
    file_put_contents(STATE . '/tasks/' . $id . '.json', json_encode($task));
    return $id;
}

function render(array $task): array
{
    $images = [];
    for ($i = 0; $i < ($task['kind'] === 'generate' || $task['kind'] === 'variate' ? $task['n'] : 1); $i++) {
        $im = match ($task['kind']) {
            'generate' => scene($task['prompt'], $i, $task['size']),
            'edit' => warm(imagecreatefromstring(file_get_contents($task['src']))),
            'variate' => hue(imagecreatefromstring(file_get_contents($task['src'])), $i),
            'upscale' => upscale(imagecreatefromstring(file_get_contents($task['src'])), $task['scale']),
        };
        label($im);
        ob_start();
        imagejpeg($im, null, 86);
        $images[] = ['b64_json' => base64_encode(ob_get_clean())];
    }
    return $images;
}

function label($im): void
{
    $w = imagesx($im); $h = imagesy($im);
    $text = 'local mock gateway';
    $tw = imagefontwidth(5) * strlen($text) + 12;
    $tag = imagecreatetruecolor($tw, 22);
    imagefilledrectangle($tag, 0, 0, $tw, 22, imagecolorallocate($tag, 20, 20, 20));
    imagestring($tag, 5, 6, 3, $text, imagecolorallocate($tag, 255, 255, 255));
    $k = max(1, (int) round($w / 700));
    imagecopyresampled($im, $tag, $w - $tw * $k - 12, $h - 22 * $k - 12, 0, 0, $tw * $k, 22 * $k, $tw, 22);
}

function lerp(array $a, array $b, float $t): array
{
    return [(int) ($a[0] + ($b[0] - $a[0]) * $t), (int) ($a[1] + ($b[1] - $a[1]) * $t), (int) ($a[2] + ($b[2] - $a[2]) * $t)];
}

function scene(string $prompt, int $index, string $size): GdImage
{
    [$w, $h] = preg_match('/^(\d+)x(\d+)$/', $size, $m) ? [(int) $m[1], (int) $m[2]] : [1536, 1024];
    $seed = crc32($prompt) + $index * 7919;
    mt_srand($seed);
    $im = imagecreatetruecolor($w, $h);
    $palettes = [
        [[40, 50, 110], [250, 160, 120], [255, 230, 190]],
        [[90, 60, 130], [255, 150, 160], [255, 220, 200]],
        [[30, 80, 140], [255, 190, 120], [255, 240, 200]],
        [[60, 40, 90], [240, 120, 90], [255, 210, 150]],
    ];
    [$top, $mid, $sun] = $palettes[mt_rand(0, 3)];
    $horizon = (int) ($h * (0.55 + mt_rand(0, 10) / 100));
    for ($y = 0; $y < $horizon; $y++) {
        $c = lerp($top, $mid, $y / $horizon);
        imageline($im, 0, $y, $w, $y, imagecolorallocate($im, ...$c));
    }
    $sx = (int) ($w * (0.2 + mt_rand(0, 60) / 100));
    imagefilledellipse($im, $sx, (int) ($horizon * 0.42), (int) ($h * .14), (int) ($h * .14), imagecolorallocate($im, ...$sun));
    foreach ([[0.42, [120, 110, 150]], [0.30, [80, 80, 120]], [0.18, [50, 55, 90]]] as [$amp, $col]) {
        $pts = [0, $horizon];
        for ($x = 0; $x <= $w + 120; $x += mt_rand(70, 180)) {
            $pts[] = $x; $pts[] = $horizon - mt_rand((int) ($h * $amp * .35), (int) ($h * $amp));
        }
        $pts[] = $w; $pts[] = $horizon;
        imagefilledpolygon($im, $pts, imagecolorallocate($im, ...$col));
    }
    for ($y = $horizon; $y < $h; $y++) {
        $c = lerp(lerp($mid, [20, 30, 60], .45), [15, 20, 40], ($y - $horizon) / ($h - $horizon));
        imageline($im, 0, $y, $w, $y, imagecolorallocate($im, ...$c));
    }
    imagefilledellipse($im, $sx, (int) ($horizon + ($h - $horizon) * .3), (int) ($h * .1), (int) ($h * .02), imagecolorallocatealpha($im, $sun[0], $sun[1], $sun[2], 40));
    for ($i = 0; $i < 60; $i++) {
        $y = mt_rand($horizon + 3, $h - 3); $x = mt_rand(0, $w);
        imageline($im, $x, $y, $x + mt_rand(30, 140), $y, imagecolorallocatealpha($im, 255, 230, 200, 95));
    }
    if (str_contains($prompt, 'mist')) {
        for ($i = 0; $i < 6; $i++) {
            imagefilledellipse($im, mt_rand(0, $w), $horizon - mt_rand(0, 30), mt_rand(400, 900), mt_rand(40, 90), imagecolorallocatealpha($im, 255, 255, 255, 105));
        }
    }
    if (str_contains($prompt, 'jetty')) {
        $wood = imagecolorallocate($im, 70, 45, 30);
        imagefilledpolygon($im, [(int) ($w * .3), $h, (int) ($w * .45), $horizon + 40, (int) ($w * .5), $horizon + 40, (int) ($w * .6), $h], $wood);
    }
    $pine = imagecolorallocate($im, 15, 30, 25);
    $pines = str_contains($prompt, 'pines') ? 1.0 : 0.35;
    for ($x = 0; $x < $w; $x += mt_rand(16, 34)) {
        if (abs($x - $w / 2) < $w * (0.5 - 0.25 * $pines)) { continue; }
        $th = mt_rand((int) ($h * .08), (int) ($h * .22));
        imagefilledpolygon($im, [$x, $horizon + 8, $x + 11, $horizon - $th, $x + 22, $horizon + 8], $pine);
    }
    if (str_contains($prompt, 'canoe')) {
        imagefilledellipse($im, (int) ($w * .3), (int) ($h * .9), (int) ($w * .22), (int) ($h * .05), imagecolorallocate($im, 180, 60, 40));
    }
    return $im;
}

function warm(GdImage $im): GdImage
{
    imagefilter($im, IMG_FILTER_COLORIZE, 34, 14, -22);
    $w = imagesx($im); $h = imagesy($im);
    $cx = $w / 2; $cy = $h / 2; $max = sqrt($cx * $cx + $cy * $cy);
    // Soft radial vignette.
    for ($y = 0; $y < $h; $y += 2) {
        for ($x = 0; $x < $w; $x += 2) {
            $d = sqrt(($x - $cx) ** 2 + ($y - $cy) ** 2) / $max;
            if ($d < 0.55) { continue; }
            $k = 1 - 0.75 * (($d - 0.55) / 0.45) ** 2;
            $c = imagecolorat($im, $x, $y);
            $col = imagecolorallocate($im, (int) ((($c >> 16) & 255) * $k), (int) ((($c >> 8) & 255) * $k), (int) (($c & 255) * $k));
            imagefilledrectangle($im, $x, $y, $x + 1, $y + 1, $col);
        }
    }
    return $im;
}

function hue(GdImage $im, int $i): GdImage
{
    $shift = [[30, -10, -30], [-30, 10, 40], [10, 30, -20], [-20, -20, 30]][$i % 4];
    imagefilter($im, IMG_FILTER_COLORIZE, ...$shift);
    return $im;
}

function upscale(GdImage $im, int $scale): GdImage
{
    $big = imagescale($im, imagesx($im) * $scale, imagesy($im) * $scale, IMG_BICUBIC);
    imageconvolution($big, [[0, -1, 0], [-1, 5, -1], [0, -1, 0]], 1, 0);
    return $big;
}

function altFor(string $name): string
{
    $n = strtolower(pathinfo($name, PATHINFO_FILENAME));
    return [
        'chair' => 'Wooden dining chair with a straight back, photographed on a warm cream background',
        'lamp' => 'Teal table lamp with a tapered shade and round base on a pale blue background',
        'mug' => 'Red ceramic mug with a large handle on a soft off-white background',
        'stool' => 'Dark slate-grey chair with slim legs on a light grey studio background',
        'anna' => 'Smiling team member with brown hair in a blue sweater, light blue background',
        'marek' => 'Smiling team member with dark hair in a green sweater, beige background',
    ][$n] ?? 'Mountain lake at dawn with pine trees along the shore';
}

function colors(GdImage $im): array
{
    $small = imagescale($im, 48, 48);
    $buckets = [];
    for ($x = 0; $x < 48; $x++) {
        for ($y = 0; $y < 48; $y++) {
            $rgb = imagecolorat($small, $x, $y);
            $r = ($rgb >> 16) & 255; $g = ($rgb >> 8) & 255; $b = $rgb & 255;
            $k = ($r >> 5) . '-' . ($g >> 5) . '-' . ($b >> 5);
            $buckets[$k] ??= [0, 0, 0, 0];
            $buckets[$k][0]++; $buckets[$k][1] += $r; $buckets[$k][2] += $g; $buckets[$k][3] += $b;
        }
    }
    uasort($buckets, fn ($a, $b) => $b[0] <=> $a[0]);
    $out = [];
    foreach (array_slice($buckets, 0, 4) as [$n, $r, $g, $b]) {
        $out[] = ['hex' => sprintf('#%02x%02x%02x', intdiv($r, $n), intdiv($g, $n), intdiv($b, $n)), 'share' => round($n / 2304, 2)];
    }
    return $out;
}

function focal(GdImage $im): array
{
    // Centre of the pixels that differ most from the corner (background) colour.
    $small = imagescale($im, 40, 40);
    $bg = imagecolorat($small, 1, 1);
    $sx = $sy = $sum = 0;
    for ($x = 0; $x < 40; $x++) {
        for ($y = 0; $y < 40; $y++) {
            $c = imagecolorat($small, $x, $y);
            $bg = imagecolorat($small, 1, $y);
            $d = abs((($c >> 16) & 255) - (($bg >> 16) & 255)) + abs((($c >> 8) & 255) - (($bg >> 8) & 255)) + abs(($c & 255) - ($bg & 255));
            if ($d > 90) { $sx += $x; $sy += $y; $sum++; }
        }
    }
    return $sum ? ['x' => round(($sx / $sum + .5) / 40, 2), 'y' => round(($sy / $sum + .5) / 40, 2)] : ['x' => 0.5, 'y' => 0.5];
}
