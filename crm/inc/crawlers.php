<?php
/**
 * Who is reading the website, and in particular which AI systems.
 *
 * There is no analytics on the site, so the access logs are the only record of what has happened.
 * They are written by the web server whether or not anybody set anything up, which makes them the
 * one place a question like "has our AI visibility improved" can be answered at all.
 *
 * Two kinds of visitor matter here and they are not the same thing:
 *
 *   - a CRAWLER reads pages to build an index or a training set. GPTBot, ClaudeBot and the rest.
 *     It tells you the site is readable and being read. It says nothing about customers.
 *   - a FETCH is an assistant opening a page because a person, at that moment, asked it something.
 *     ChatGPT-User, Claude-User, Perplexity-User. One of these is a real person being shown
 *     something from the site, so it is much closer to what the question is actually about.
 */
declare(strict_types=1);

/** Bots we can name, by the string that identifies them in the user agent. Order matters: the
 *  first match wins, so the user-triggered agents are listed before their crawler siblings. */
function crawler_agents(): array {
    return [
        // Somebody asked an assistant something and it opened the page.
        'ChatGPT-User'      => ['name' => 'ChatGPT (person asked)',    'kind' => 'fetch', 'who' => 'OpenAI'],
        'OAI-SearchBot'     => ['name' => 'ChatGPT search',            'kind' => 'fetch', 'who' => 'OpenAI'],
        'Claude-User'       => ['name' => 'Claude (person asked)',     'kind' => 'fetch', 'who' => 'Anthropic'],
        'Claude-SearchBot'  => ['name' => 'Claude search',             'kind' => 'fetch', 'who' => 'Anthropic'],
        'Perplexity-User'   => ['name' => 'Perplexity (person asked)', 'kind' => 'fetch', 'who' => 'Perplexity'],
        'DuckAssistBot'     => ['name' => 'DuckDuckGo assistant',      'kind' => 'fetch', 'who' => 'DuckDuckGo'],
        'MistralAI-User'    => ['name' => 'Mistral (person asked)',    'kind' => 'fetch', 'who' => 'Mistral'],

        // Reading the site to index or to train on.
        'GPTBot'            => ['name' => 'GPTBot',            'kind' => 'crawler', 'who' => 'OpenAI'],
        'ClaudeBot'         => ['name' => 'ClaudeBot',         'kind' => 'crawler', 'who' => 'Anthropic'],
        'anthropic-ai'      => ['name' => 'Anthropic (old)',   'kind' => 'crawler', 'who' => 'Anthropic'],
        'PerplexityBot'     => ['name' => 'PerplexityBot',     'kind' => 'crawler', 'who' => 'Perplexity'],
        'Google-Extended'   => ['name' => 'Google-Extended',   'kind' => 'crawler', 'who' => 'Google'],
        'Applebot-Extended' => ['name' => 'Applebot-Extended', 'kind' => 'crawler', 'who' => 'Apple'],
        'Applebot'          => ['name' => 'Applebot',          'kind' => 'crawler', 'who' => 'Apple'],
        'meta-externalagent' => ['name' => 'Meta AI',          'kind' => 'crawler', 'who' => 'Meta'],
        'FacebookBot'       => ['name' => 'FacebookBot',       'kind' => 'crawler', 'who' => 'Meta'],
        'Bytespider'        => ['name' => 'Bytespider',        'kind' => 'crawler', 'who' => 'ByteDance'],
        'Amazonbot'         => ['name' => 'Amazonbot',         'kind' => 'crawler', 'who' => 'Amazon'],
        'CCBot'             => ['name' => 'Common Crawl',      'kind' => 'crawler', 'who' => 'Common Crawl'],
        'cohere-ai'         => ['name' => 'Cohere',            'kind' => 'crawler', 'who' => 'Cohere'],
        'YouBot'            => ['name' => 'YouBot',            'kind' => 'crawler', 'who' => 'You.com'],
        'Diffbot'           => ['name' => 'Diffbot',           'kind' => 'crawler', 'who' => 'Diffbot'],
        'Timpibot'          => ['name' => 'Timpibot',          'kind' => 'crawler', 'who' => 'Timpi'],
        'ImagesiftBot'      => ['name' => 'ImagesiftBot',      'kind' => 'crawler', 'who' => 'Hive'],

        // Not AI, but worth seeing next to it for a sense of scale.
        'Googlebot'         => ['name' => 'Googlebot',         'kind' => 'search',  'who' => 'Google'],
        'bingbot'           => ['name' => 'Bingbot',           'kind' => 'search',  'who' => 'Microsoft'],
        'DuckDuckBot'       => ['name' => 'DuckDuckBot',       'kind' => 'search',  'who' => 'DuckDuckGo'],
    ];
}

/** Which bot a user agent belongs to, or null for everything else. */
function crawler_match(string $ua): ?array {
    foreach (crawler_agents() as $needle => $meta) {
        if (stripos($ua, $needle) !== false) return ['key' => $needle] + $meta;
    }
    return null;
}

/**
 * Where the access logs are. SiteGround puts them under the account's home, but the exact shape
 * differs between accounts and between the site and its subdomains, so rather than guess one path
 * this looks in all the usual places and reports what it actually found.
 */
function crawler_log_files(?string $home = null): array {
    $home = $home ?? (string)(getenv('HOME') ?: ($_SERVER['HOME'] ?? ''));
    if ($home === '') return [];
    // SiteGround keeps one logs folder per domain, and does not put the word "access" in every
    // name, so take everything in those folders and leave out only what is plainly not a hit log.
    $patterns = [
        '/www/*/logs/*',
        '/logs/*/*',
        '/logs/*',
        '/access-logs/*',
    ];
    $found = [];
    foreach ($patterns as $p) {
        foreach (glob($home . $p) ?: [] as $f) {
            if (!is_file($f) || !is_readable($f) || filesize($f) === 0) continue;
            if (preg_match('/(error|php_error|ssl_request|webstat)/i', basename($f))) continue;
            $found[realpath($f) ?: $f] = true;
        }
    }
    return array_keys($found);
}

/** The site a log file belongs to, read off its path: .../www/<site>/logs/<file>. */
function crawler_site_of(string $file): string {
    return preg_match('~[/\\\\]www[/\\\\]([^/\\\\]+)[/\\\\]logs~', $file, $m) ? $m[1] : '';
}

/**
 * What is actually on disk where the logs ought to be. Guessing a second path is no better than
 * guessing the first, so when nothing is found this says what it looked at and what it saw, and
 * the right path can be read off it.
 */
function crawler_where_we_looked(?string $home = null): array {
    $home = $home ?? (string)(getenv('HOME') ?: ($_SERVER['HOME'] ?? ''));
    $out = ['home' => $home, 'places' => []];
    $look = [$home, $home . '/logs', $home . '/www', '/home/customer/logs', '/var/log/apache2',
             dirname(__DIR__, 2), dirname(__DIR__, 3) . '/logs'];
    foreach (glob($home . '/www/*') ?: [] as $site) {        // one logs folder per domain
        $look[] = $site;
        $look[] = $site . '/logs';
    }
    foreach (array_unique($look) as $dir) {
        $row = ['path' => $dir, 'exists' => is_dir($dir), 'readable' => is_dir($dir) && is_readable($dir), 'entries' => []];
        if ($row['readable']) {
            foreach (array_slice(array_diff(scandir($dir) ?: [], ['.', '..']), 0, 40) as $e) {
                $full = $dir . '/' . $e;
                $row['entries'][] = ['name' => $e, 'dir' => is_dir($full),
                                     'size' => is_file($full) ? (int)@filesize($full) : null];
            }
        }
        $out['places'][] = $row;
    }
    return $out;
}

/** Whether a path is a page somebody could be shown, rather than a file the page needed. */
function crawler_is_page(string $path): bool {
    if (preg_match('/\.(webp|png|jpe?g|svg|gif|ico|css|js|mjs|woff2?|ttf|map|json|xml|txt)$/i', $path)) return false;
    return !preg_match('~^/(assets|images|content|fonts)/~i', $path);
}

/** One line of a combined-format log, or null if it is not one. */
function crawler_parse_line(string $line): ?array {
    // host - - [10/Nov/2026:04:12:33 +0000] "GET /path HTTP/1.1" 200 1234 "ref" "user agent"
    if (!preg_match('~^(\S+).*?\[([^\]]+)\]\s+"(\S+)\s+(\S+)[^"]*"\s+(\d{3})\s+(\S+)\s+"[^"]*"\s+"([^"]*)"~', $line, $m)) {
        return null;
    }
    $when = DateTimeImmutable::createFromFormat('d/M/Y:H:i:s P', $m[2]);
    if (!$when) return null;
    return [
        'ip' => $m[1],
        'at' => $when,
        'method' => $m[3],
        'path' => $m[4],
        'status' => (int)$m[5],
        'ua' => $m[7],
    ];
}

/** A log file read line by line, gzipped or not. Yields raw lines. */
function crawler_lines(string $file): Generator {
    $gz = str_ends_with(strtolower($file), '.gz');
    $h = $gz ? @gzopen($file, 'rb') : @fopen($file, 'rb');
    if (!$h) return;
    try {
        while (($line = $gz ? gzgets($h) : fgets($h)) !== false) yield $line;
    } finally {
        $gz ? gzclose($h) : fclose($h);
    }
}

/**
 * Count what the bots did. Returns months, totals per bot, the pages they went to, and a count of
 * the lines that were not one of ours so the numbers can be read in proportion.
 */
function crawler_report(array $files, int $maxLines = 4000000): array {
    $r = [
        'files' => [], 'lines' => 0, 'parsed' => 0, 'bot_hits' => 0,
        'by_bot' => [], 'by_month' => [], 'by_bot_month' => [], 'by_path' => [], 'by_missing' => [],
        'first' => null, 'last' => null, 'truncated' => false,
    ];
    foreach ($files as $file) {
        $before = $r['lines'];
        foreach (crawler_lines($file) as $line) {
            if ($r['lines'] >= $maxLines) { $r['truncated'] = true; break 2; }
            $r['lines']++;
            $row = crawler_parse_line($line);
            if (!$row) continue;
            $r['parsed']++;
            $day = $row['at']->format('Y-m-d');
            if ($r['first'] === null || $day < $r['first']) $r['first'] = $day;
            if ($r['last'] === null || $day > $r['last']) $r['last'] = $day;

            $bot = crawler_match($row['ua']);
            if (!$bot) continue;
            $r['bot_hits']++;
            $key = $bot['key'];
            $month = $row['at']->format('Y-m');
            $r['by_bot'][$key] = ($r['by_bot'][$key] ?? 0) + 1;
            $r['by_month'][$month][$bot['kind']] = ($r['by_month'][$month][$bot['kind']] ?? 0) + 1;
            $r['by_bot_month'][$key][$month] = ($r['by_bot_month'][$key][$month] ?? 0) + 1;
            if ($bot['kind'] !== 'search') {
                $path = strtok($row['path'], '?');
                if (crawler_is_page($path)) {
                    // A page an AI reader asked for and did not get is a wasted appearance: it was
                    // interested enough to come, and we answered with nothing.
                    if ($row['status'] >= 400) $r['by_missing'][$path] = ($r['by_missing'][$path] ?? 0) + 1;
                    else $r['by_path'][$path] = ($r['by_path'][$path] ?? 0) + 1;
                }
            }
        }
        $r['files'][] = ['file' => $file, 'lines' => $r['lines'] - $before];
    }
    arsort($r['by_bot']);
    arsort($r['by_path']);
    arsort($r['by_missing']);
    ksort($r['by_month']);
    return $r;
}

/** The months in the report, oldest first, each with its three totals. */
function crawler_months(array $report): array {
    $out = [];
    foreach ($report['by_month'] as $month => $kinds) {
        $out[] = [
            'month' => $month,
            'fetch' => (int)($kinds['fetch'] ?? 0),
            'crawler' => (int)($kinds['crawler'] ?? 0),
            'search' => (int)($kinds['search'] ?? 0),
        ];
    }
    return $out;
}
