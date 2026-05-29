<?php
/**
 * BrikPanel i18n audit — guards against untranslatable strings leaking into JS.
 *
 * The plugin localizes JS strings through wp_localize_script() + __(). A common
 * regression is hardcoding a user-facing literal directly inside a .js file, so
 * it never reaches the .pot and can never be translated. This script scans every
 * shipped .js file for such leaks and (optionally) checks .pot freshness.
 *
 * Usage:
 *   php tools/i18n-audit.php            Scan JS for hardcoded user-facing strings
 *   php tools/i18n-audit.php --pot      Also verify brikpanel.pot is up to date
 *
 * Exit code 0 = clean, 1 = leaks found (used by the blocking Stop hook).
 *
 * Suppress a false positive by putting `i18n-ignore` in a comment on the same
 * line or the line immediately above. Keep these rare and justified.
 */

declare(strict_types=1);

const PLUGIN_DIR = __DIR__ . '/..';

// Directories never scanned (third-party / build / generated). assets/js holds
// bundled libraries (chart.js, flatpickr, cobe, confetti) — not our copy.
const SKIP_DIR_RE = '#[\\\\/](node_modules|vendor|\.git|tools|languages|assets[\\\\/](js|lib|vendor))[\\\\/]#';

// Filenames never scanned.
function is_scannable(string $path): bool {
    if (!preg_match('/\.js$/', $path)) {
        return false;
    }
    if (preg_match('/\.min\.js$/', $path)) {
        return false;
    }
    if (preg_match(SKIP_DIR_RE, $path)) {
        return false;
    }
    return true;
}

/**
 * Decide whether a captured literal is something a human end-user would read
 * (and therefore must be translatable), vs. a technical token (selector, key,
 * class name, url, format mask without words, etc.).
 */
function is_user_facing(string $raw, bool $strong_context): bool {
    $t = trim($raw);

    // Strip a leading/trailing HTML tag wrapper so ">Save<" -> "Save".
    $t = trim((string) preg_replace(['/^<[^>]+>/', '/<[^>]+>$/'], '', $t));

    if ($t === '') {
        return false;
    }
    // Must contain a real word (2+ letters).
    if (!preg_match('/[A-Za-z]{2,}/', $t)) {
        return false;
    }

    // --- Code / markup, not a literal: reject ------------------------------
    // String concatenation fragments: ' + x + ' , `${...}` , function calls.
    if (preg_match('/[\'"`]\s*\+|\+\s*[\'"`]|\$\{|=>|===|!==|\|\||&&/', $t)) {
        return false;
    }
    if (preg_match('/[A-Za-z_]\w*\([^)]*\)/', $t)) {
        return false; // contains a function call -> built string, not literal
    }
    if (preg_match('#[<>]|</#', $t)) {
        return false; // HTML markup fragment, not pure copy
    }
    if (preg_match('/\b(?:class|style|id|type|href|src|rel|role|width|height|colspan|rowspan|placeholder|value|name|for|title|alt|aria-[\w-]+|data-[\w-]+)\s*=/', $t)) {
        return false; // attribute list fragment (matched across concatenation)
    }
    // Inline CSS: "prop: val; prop: val" or shorthand values like "0 auto",
    // "1px solid #ccc". Real copy almost never contains "rem;"/"px;" runs.
    if (preg_match('/[a-z-]+\s*:\s*[^;:]+;\s*[a-z-]+\s*:/i', $t)
        || preg_match('/\b(?:px|em|rem|vh|vw|ms)\s*;/', $t)
        || preg_match('/\b\d*\.?\d+(?:px|em|rem|vh|vw|%|ms|s)\b\s*(?:ease|linear|cubic-bezier|infinite|alternate|,|$)/', $t)
        || preg_match('/\b\d*\.?\d+(?:px|em|rem|vh|vw)\b/', $t)
        || preg_match('/^[\d.]+\s+(?:auto|solid|dashed|dotted|none)\b/i', $t)) {
        return false;
    }

    // --- CSS / JS-engine noise, not user copy: reject ----------------------
    if (preg_match('/^use (?:strict|asm)$/', $t) || $t === '[object Object]') {
        return false;
    }
    // CSS selector: starts with .#/[ or carries selector grammar.
    if (preg_match('/^[.#\[]/', $t) || preg_match('/[a-z]\[[\w-]+[=\]]|::?[a-z-]+\(|\s[>~]\s|option\[|input\[/i', $t)) {
        return false;
    }
    // DOM event-name string(s) for addEventListener/jQuery.on: all tokens are
    // known event names, e.g. "dragleave drop", "input change", "click".
    static $events = [
        'click','dblclick','mousedown','mouseup','mousemove','mouseover','mouseout',
        'mouseenter','mouseleave','contextmenu','keydown','keyup','keypress','input',
        'change','focus','blur','focusin','focusout','submit','reset','scroll',
        'resize','load','unload','error','drag','dragstart','dragend','dragover',
        'dragenter','dragleave','drop','touchstart','touchend','touchmove','wheel',
        'paste','copy','cut','animationend','transitionend','readystatechange',
    ];
    $evt_tokens = preg_split('/\s+/', strtolower($t), -1, PREG_SPLIT_NO_EMPTY);
    if ($evt_tokens && !array_diff($evt_tokens, $events)) {
        return false;
    }
    if (preg_match('/(?:prefers-[a-z-]+|min-width|max-width|sans-serif|monospace|-apple-system|BlinkMacSystemFont|Segoe UI|orientation\s*:|pointer\s*:|hover\s*:)/i', $t)) {
        return false; // media query / font stack / CSS value
    }
    if (preg_match('#^(?:application|text|multipart|image|audio|video)/[\w.+-]#i', $t)
        || str_contains($t, 'charset=')) {
        return false; // MIME type / HTTP header value
    }
    // Date / time format mask (no real words).
    if (preg_match('/^[YMDHhms][YMDHhms\s\W]+$/u', $t)) {
        return false;
    }
    // HTML rel/sandbox/policy attribute values — safe technical tokens.
    static $rel_safe = [
        'noopener','noreferrer','nofollow','noopener noreferrer','noopener nofollow',
        'noreferrer nofollow','noopener noreferrer nofollow','external','prev','next',
        'allow-scripts','allow-same-origin','allow-forms','allow-popups',
    ];
    if (in_array(strtolower($t), $rel_safe, true)) {
        return false;
    }
    // SVG / image-fragment attribute remnants from concatenation.
    if (preg_match('/^[\s"\'`]*(?:rx|ry|cx|cy|cz|fill|stroke|stroke-width|d|viewBox|x|y|points)\s*=/', $t)) {
        return false;
    }
    if (preg_match('#/[gimsuy]{1,6}\s*[,)]|&(?:quot|amp|lt|gt|nbsp);#', $t)) {
        return false; // regex-literal flags / HTML-entity replace fragment
    }
    // CSS class list or selector group: 2+ identifier-ish tokens (split on
    // whitespace/commas) where at least one is hyphenated or a .#/selector.
    $has_comma = str_contains($t, ',');
    $tokens = preg_split('/[\s,]+/', $t, -1, PREG_SPLIT_NO_EMPTY);
    if (count($tokens) >= 2) {
        $all_ident   = true;
        $all_lower   = true;
        $css_signal  = false;
        foreach ($tokens as $tok) {
            if (!preg_match('/^[.#]?[A-Za-z][A-Za-z0-9_-]*$/', $tok)) {
                $all_ident = false;
                break;
            }
            if ($tok !== strtolower($tok)) {
                $all_lower = false;
            }
            if ($tok[0] === '.' || $tok[0] === '#' || str_contains($tok, '-')) {
                $css_signal = true;
            }
        }
        // Class list / hyphenated selector, or a lowercase comma-separated
        // selector group like "a, button", "div, span".
        if ($all_ident && ($css_signal || ($has_comma && $all_lower))) {
            return false;
        }
    }

    // --- Technical tokens: reject -----------------------------------------
    if (preg_match('~^[#.]?[\w-]+$~', $t) && !preg_match('/\s/', $t) && strtolower($t) === $t) {
        return false; // single lowercase token e.g. "active", "is-open", "wrap"
    }
    if (str_contains($t, '://')) {
        return false; // URL
    }
    if (preg_match('~^[a-z]+(?:[_-][a-z0-9]+)+$~', $t)) {
        return false; // snake_case / kebab-case key
    }
    if (preg_match('~^#[0-9A-Fa-f]{3,8}$~', $t)) {
        return false; // hex color
    }
    if (preg_match('#^[\d\s.,:;/+%$£€₺()\[\]_-]+$#', $t)) {
        return false; // number / format mask, no letters
    }

    $has_space     = (bool) preg_match('/\S\s+\S/', $t);
    $starts_upper  = (bool) preg_match('/^[A-Z]/', $t);

    // Multi-word text is almost always user-facing copy.
    if ($has_space) {
        return true;
    }
    // Single word: only flag in a strong context (alert/confirm/textContent/
    // placeholder/title) AND when it looks like a label (Capitalized),
    // to avoid CSS state tokens like "Active"/"Hidden" used as class names.
    return $strong_context && $starts_upper && mb_strlen($t) >= 4;
}

/**
 * Tokenize every single/double/backtick string literal on a line, honoring
 * backslash escapes. Returns the raw inner contents. Skips // line comments.
 */
function string_literals(string $line): array {
    $out = [];
    $n = strlen($line);
    for ($i = 0; $i < $n; $i++) {
        $c = $line[$i];
        if ($c === '/' && $i + 1 < $n && $line[$i + 1] === '/') {
            break; // rest of line is a comment
        }
        if ($c === '"' || $c === "'" || $c === '`') {
            $q = $c;
            $buf = '';
            $i++;
            while ($i < $n) {
                $d = $line[$i];
                if ($d === '\\' && $i + 1 < $n) {
                    $buf .= $line[$i + 1];
                    $i += 2;
                    continue;
                }
                if ($d === $q) {
                    break;
                }
                $buf .= $d;
                $i++;
            }
            $out[] = $buf;
        }
    }
    return $out;
}

/**
 * Patterns. Each entry: regex with the literal in group 'v', and whether the
 * context is "strong" (high confidence the literal is shown to a user).
 */
// Strong-context patterns: the captured value is almost certainly shown to a
// user, so even a single capitalized word counts.
const PATTERNS = [
    // alert('...') / confirm("...") / prompt(`...`)
    ['#\b(?:alert|confirm|prompt)\s*\(\s*([\'"`])(?<v>(?:\\\\.|(?!\1).)*)\1#'],
    // el.textContent = '...'  /  el.innerText = "..."
    ['#\.(?:textContent|innerText)\s*=\s*([\'"`])(?<v>(?:\\\\.|(?!\1).)*)\1#'],
    // HTML attributes carrying visible text, embedded inside a JS string
    ['#\b(?:placeholder|title|aria-label|alt)\s*=\s*\\\\?["\']\s*(?<v>[^"\'<>]*[A-Za-z]{2,}[^"\'<>]*?)\s*\\\\?["\']#'],
    // .attr('placeholder','...') / .prop('title','...')
    ['#\.(?:attr|prop)\(\s*[\'"](?:placeholder|title|aria-label|alt)[\'"]\s*,\s*([\'"`])(?<v>(?:\\\\.|(?!\1).)*)\1#'],
];

/**
 * Walk every PHP file under the plugin and harvest the set of i18n keys
 * declared in any `wp_localize_script()` call. A defensive fallback
 *   `i18n.foo || 'English'`
 * is harmless when 'foo' exists here — the localized value is what users
 * actually see, the literal only runs if the localize call never executed.
 * When 'foo' is missing, the literal IS the only string a user can ever see
 * and that's a real leak hiding behind a fake fallback.
 */
function collect_localized_keys(string $root): array {
    static $cache = null;
    if ($cache !== null) {
        return $cache;
    }
    $cache = [];
    $rii = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($rii as $f) {
        $p = $f->getPathname();
        if (!preg_match('/\.php$/', $p)) continue;
        if (preg_match('#[\\\\/](node_modules|vendor|tools)[\\\\/]#', $p)) continue;
        $src = (string) file_get_contents($p);
        // Match keys inside any  '<key>' => __('...')  /  '<key>' => _x(...)
        // /  '<key>' => esc_html__(...) , wp_json_encode( __(...) ).
        if (preg_match_all(
            '/[\'"](\w+)[\'"]\s*=>\s*(?:wp_json_encode\(\s*)?(?:esc_html__|esc_attr__|_x|_n|__|_e)\s*\(/',
            $src,
            $m
        )) {
            foreach ($m[1] as $k) {
                $cache[$k] = true;
            }
        }
        // Also catch shorthand inline-printed forms used in some files (the
        // pattern is `foo: <PHPTAG echo wp_json_encode( __('...', 'brikpanel') ); ENDTAG`).
        if (preg_match_all(
            '/(\w+)\s*:\s*<\?php\s+echo\s+wp_json_encode\(\s*(?:esc_html__|esc_attr__|_x|_n|__|_e)\s*\(/',
            $src,
            $m
        )) {
            foreach ($m[1] as $k) {
                $cache[$k] = true;
            }
        }
    }
    return $cache;
}

function scan_file(string $path, array $known_keys = []): array {
    $hits = [];
    $lines = preg_split('/\r\n|\r|\n/', (string) file_get_contents($path));
    $prev = '';
    $in_block = false;
    // A literal sitting on the right-hand side of  i18n.key || '...' or
    // ?: with an i18n lookup is a "defensive fallback" — the localized value
    // is already wired up, the English copy only shows if localize failed to
    // run. Still violates the no-hardcoded-copy rule but is lower-severity
    // than a true leak (string never localized at all).
    // Any quoted literal used as the right-hand side of `||` (or as the false
    // branch of `?:` after a lookup) is a defensive fallback — the policy
    // says no hardcoded English copy, even as a fallback, but a fallback is
    // strictly less harmful than a literal that is never localized at all.
    $defensive_re = '/(?:\|\||\?\s*[\w.()\[\]\'"]+\s*:)\s*[\'"`]/i';
    // Defensive fallbacks often wrap onto the next line:
    //   var x = (i18n.foo
    //           || 'English');
    // So we test the current line concatenated with the previous one or two,
    // and also detect a leading "|| 'literal'" continuation.
    $prev_lines = ['', ''];
    foreach ($lines as $i => $line) {
        $lineno = $i + 1;
        $combined = $prev_lines[0] . ' ' . $prev_lines[1] . ' ' . $line;
        $is_defensive = (bool) preg_match($defensive_re, $combined);
        // Push current line into the history *after* we use it for the check
        // (block-comment stripping happens below, so push later).

        // Strip /* ... */ block comments, tracking state across lines.
        if ($in_block) {
            $end = strpos($line, '*/');
            if ($end === false) {
                $prev = $line;
                continue;
            }
            $line = substr($line, $end + 2);
            $in_block = false;
        }
        $line = preg_replace('#/\*.*?\*/#', '', $line);
        if (($open = strpos($line, '/*')) !== false) {
            $line = substr($line, 0, $open);
            $in_block = true;
        }

        // An `i18n-ignore` comment suppresses the current line and the
        // following three lines so a single suppression can cover a wrapped
        // ternary/expression that spans a few lines.
        $ignore = (stripos($line, 'i18n-ignore') !== false)
            || (stripos($prev, 'i18n-ignore') !== false)
            || (stripos($prev2 ?? '', 'i18n-ignore') !== false)
            || (stripos($prev3 ?? '', 'i18n-ignore') !== false);
        $prev3 = $prev2 ?? '';
        $prev2 = $prev;
        $prev  = $line;
        if ($ignore) {
            continue;
        }
        // Skip comment-only lines.
        $trimmed = ltrim($line);
        if ($trimmed === '' || str_starts_with($trimmed, '//') || str_starts_with($trimmed, '*')) {
            continue;
        }
        // Dev-only output sinks (browser devtools console / window.onerror)
        // plus jQuery-style class APIs that never accept user copy.
        $line_for_scan = preg_replace(
            [
                '/\bconsole\.(?:log|error|warn|info|debug|trace|assert|group(?:Collapsed|End)?)\s*\([^)]*\)/',
                '/\.(?:add|remove|toggle|has)Class\s*\([^)]*\)/',
                '/\bclassList\.(?:add|remove|toggle|contains|replace)\s*\([^)]*\)/',
                '/\.match(?:All)?\s*\(\s*\/[^\/]*\/[gimsuy]*\s*\)/',
            ],
            '',
            $line
        );
        // For defensive lines, pair every fallback literal with the lookup
        // key sitting on the left of `||`. If the key is verifiably defined
        // in a PHP wp_localize_script() i18n array, the English literal is
        // never reached at runtime — drop those silently. Anything left tags
        // as [L] (defensive fallback whose key isn't actually wired up — a
        // real bug since the literal IS the only user-visible string).
        // Map each `|| 'literal'` (or `|| "literal"`) on the line to the key
        // chain immediately to its left. If any of the candidate keys exists
        // in PHP, that literal is safe — the localized value is what runs.
        // Pair every fallback literal — both `|| 'literal'` and ternary
        // `cond ? key.path : 'literal'` — with the key chain to its left
        // (within ~120 chars). If any candidate key exists in PHP, that
        // literal is safe; the localized value is what actually runs.
        $safe_literals = [];
        if ($is_defensive && $known_keys) {
            if (preg_match_all(
                '/(?:\|\||:)\s*([\'"`])((?:\\\\.|(?!\1).)*)\1/',
                $combined,
                $rhs,
                PREG_OFFSET_CAPTURE
            )) {
                foreach ($rhs[0] as $i => $whole) {
                    // Normalize escapes so the regex capture matches what
                    // string_literals() yields (e.g. "hasn\'t" -> "hasn't").
                    $literal = trim(stripcslashes($rhs[2][$i][0]));
                    if ($literal === '') continue;
                    $prefix = substr($combined, max(0, $whole[1] - 120), 120);
                    if (preg_match_all('/(?:\.|\[[\'"])(\w+)/', $prefix, $km)) {
                        foreach ($km[1] as $k) {
                            if (isset($known_keys[$k])) {
                                $safe_literals[$literal] = true;
                                break;
                            }
                        }
                    }
                }
            }
        }
        $effective_kind = $is_defensive ? 'D' : 'L';
        $seen = [];
        // 1) Strong-context patterns (single words count too).
        foreach (PATTERNS as [$re]) {
            if (preg_match_all($re, $line_for_scan, $ms, PREG_SET_ORDER)) {
                foreach ($ms as $m) {
                    $val = trim($m['v'] ?? '');
                    if ($val === '' || isset($seen[$val])) continue;
                    if (isset($safe_literals[$val])) {
                        $seen[$val] = true;
                        continue; // key is wired up in PHP — fallback never runs
                    }
                    if (is_user_facing($val, true)) {
                        $seen[$val] = true;
                        // A defensive line whose key isn't wired up = real leak.
                        $kind = ($is_defensive && !$safe_literals) ? 'L' : $effective_kind;
                        $hits[] = [$lineno, $val, $kind];
                    }
                }
            }
        }
        // 2) General literal scan (multi-word copy / English fallbacks).
        foreach (string_literals($line_for_scan) as $val) {
            $val = trim($val);
            if ($val === '' || isset($seen[$val])) continue;
            if (isset($safe_literals[$val])) {
                $seen[$val] = true;
                continue;
            }
            if (is_user_facing($val, false)) {
                $seen[$val] = true;
                $kind = ($is_defensive && !$safe_literals) ? 'L' : $effective_kind;
                $hits[] = [$lineno, $val, $kind];
            }
        }
        // Slide the 2-line history forward (used by the defensive-fallback
        // detector to span multi-line patterns like `(i18n.foo\n  || 'x')`).
        $prev_lines[0] = $prev_lines[1];
        $prev_lines[1] = $line;
    }
    return $hits;
}

function iterate_js(string $dir): Generator {
    $rii = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($rii as $file) {
        $p = $file->getPathname();
        if (is_scannable($p)) {
            yield $p;
        }
    }
}

// ---- JS leak scan ----------------------------------------------------------
$root = realpath(PLUGIN_DIR);
$known_keys = collect_localized_keys($root);
$total = 0;
$report = [];
foreach (iterate_js($root) as $file) {
    $hits = scan_file($file, $known_keys);
    if ($hits) {
        $rel = ltrim(str_replace($root, '', $file), '\\/');
        $report[$rel] = $hits;
        $total += count($hits);
    }
}

$leak_count = 0;
$def_count  = 0;
foreach ($report as $hits) {
    foreach ($hits as [, , $kind]) {
        if ($kind === 'L') { $leak_count++; } else { $def_count++; }
    }
}

// Build the human-readable report once; reused for both stderr and --hook JSON.
$human_report = '';
if ($total > 0) {
    $human_report .= "\n  i18n AUDIT FAILED — $total hardcoded user-facing string(s) in JS.\n";
    $human_report .= "    [L] $leak_count true leak(s) — no localized lookup, never reach .pot\n";
    $human_report .= "    [D] $def_count defensive fallback(s) — i18n.X || 'English' style\n";
    $human_report .= "  Fix [L]: add __('...', 'brikpanel') key to the matching wp_localize_script()\n";
    $human_report .= "           i18n array, then read it from the localized JS object.\n";
    $human_report .= "  Fix [D]: drop the English fallback (the localized key already exists).\n";
    $human_report .= "  Suppress a false positive with `// i18n-ignore: <reason>` on the line.\n\n";
    foreach ($report as $rel => $hits) {
        foreach ($hits as [$ln, $val, $kind]) {
            $short = mb_strimwidth($val, 0, 80, '…');
            $human_report .= sprintf("  [%s] %s:%d  \"%s\"\n", $kind, str_replace('\\', '/', $rel), $ln, $short);
        }
    }
    $human_report .= "\n";
    fwrite(STDERR, $human_report);
}

// ---- Optional .pot freshness check -----------------------------------------
$pot_problem = false;
if (in_array('--pot', $argv, true)) {
    $php = getenv('BRIKPANEL_PHP') ?: 'php';
    $wp  = getenv('BRIKPANEL_WP')  ?: '/c/laragon/bin/wp-cli.phar';
    if (is_file($wp)) {
        $tmp = tempnam(sys_get_temp_dir(), 'pot') . '.pot';
        $cmd = escapeshellarg($php) . ' ' . escapeshellarg($wp)
             . ' i18n make-pot ' . escapeshellarg($root) . ' ' . escapeshellarg($tmp)
             . ' --slug=brikpanel 2>&1';
        @exec($cmd, $o, $rc);
        if ($rc === 0 && is_file($tmp)) {
            $cur = file_get_contents($root . '/languages/brikpanel.pot');
            $new = file_get_contents($tmp);
            preg_match_all('/^msgid "(.+)"$/m', (string) $new, $a);
            preg_match_all('/^msgid "(.+)"$/m', (string) $cur, $b);
            $missing = array_diff(array_unique($a[1]), array_unique($b[1]));
            if ($missing) {
                $pot_problem = true;
                fwrite(STDERR, '  POT STALE — ' . count($missing)
                    . " translatable string(s) in source are missing from brikpanel.pot.\n");
                fwrite(STDERR, "  Run: wp i18n make-pot . languages/brikpanel.pot --slug=brikpanel\n\n");
            }
            @unlink($tmp);
        }
    }
}

// --hook mode: Always exit 0, emit a Claude Code Stop-hook JSON document on
// stdout. When the audit is clean we stay silent (just exit). When it failed
// we set continue:false so the Stop hook blocks Claude from finishing the
// turn, and pass the report as stopReason so the model sees what to fix.
if (in_array('--hook', $argv, true)) {
    if ($total === 0 && !$pot_problem) {
        exit(0);
    }
    echo json_encode([
        'continue'   => false,
        'stopReason' => trim($human_report) !== ''
            ? $human_report
            : 'i18n audit failed: see tools/i18n-audit.php output.',
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit(0);
}

if ($total > 0 || $pot_problem) {
    exit(1);
}
fwrite(STDOUT, "i18n audit clean — no hardcoded JS strings detected.\n");
exit(0);
