<?php
declare(strict_types=1);

/**
 * Checks language/*.po and compiles each to the .mo Omeka loads at run time.
 *
 * The same script serves DRE Linked Data and DRE Site URLs; keep them in step.
 * It needs no gettext. Excluded from the release zip; the .mo files ship.
 *
 * A catalogue must translate every string of template.pot and no other, keep
 * the placeholders, and, in French, use French spacing and apostrophes.
 *
 * Usage: php build-mo.php [--check]   (or `composer i18n` / `composer i18n:check`)
 *   --check writes nothing and also fails on a stale .mo.
 */

$root = __DIR__;
while (!is_file($root . '/Module.php')) {
    if ($root === dirname($root)) {
        fwrite(STDERR, "No module root above this script.\n");
        exit(1);
    }
    $root = dirname($root);
}
$check = in_array('--check', $argv, true);

/** @return array<string,string> msgid => msgstr, the header under '' */
$parse = static function (string $path): array {
    $entries = [];
    $id = null;
    $field = null;
    foreach (file($path, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        if (preg_match('/^(?:msgid_plural|msgstr\[)/', $line)) {
            // No string of these modules has a plural form. The rule would
            // have to be core's three for French: see the header below.
            throw new RuntimeException($path . ': plural entries are not supported.');
        }
        if (!preg_match('/^(?:(msgid|msgstr) )?"(.*)"$/', $line, $m)) {
            continue;
        }
        $text = stripcslashes($m[2]);
        if ($m[1] === 'msgid') {
            $id = $text;
            $field = 'msgid';
        } elseif ($m[1] === 'msgstr') {
            if (isset($entries[$id])) {
                throw new RuntimeException("{$path}: \"{$id}\" is there twice.");
            }
            $entries[$id] = $text;
            $field = 'msgstr';
        } elseif ($field === 'msgid') {
            $id .= $text;
        } else {
            $entries[$id] .= $text;
        }
    }
    return $entries;
};

/** @return list<string> sorted sprintf and {name} placeholders */
$placeholders = static function (string $text): array {
    preg_match_all('/%(?:\d+\$)?[sd]|\{\w+\}/', $text, $m);
    sort($m[0]);
    return $m[0];
};

/** @param array<string,string> $entries */
$compile = static function (array $entries, string $locale): string {
    // No Plural-Forms. Laminas merges every catalogue of a locale into one
    // text domain, core's first, and throws on one with another plural count.
    $entries[''] = "Content-Type: text/plain; charset=UTF-8\n"
        . "Content-Transfer-Encoding: 8bit\nLanguage: {$locale}\n";
    ksort($entries, SORT_STRING);
    $count = count($entries);
    $ids = $strings = $idTable = $stringTable = '';
    $idBase = 28 + 16 * $count;
    $stringBase = $idBase + array_sum(array_map(static fn ($id): int => strlen((string) $id) + 1, array_keys($entries)));
    foreach ($entries as $id => $string) {
        $idTable .= pack('VV', strlen((string) $id), $idBase + strlen($ids));
        $ids .= $id . "\0";
        $stringTable .= pack('VV', strlen($string), $stringBase + strlen($strings));
        $strings .= $string . "\0";
    }
    return pack('V7', 0x950412de, 0, $count, 28, 28 + 8 * $count, 0, $idBase)
        . $idTable . $stringTable . $ids . $strings;
};

$template = $parse($root . '/language/template.pot');
unset($template['']);
$problems = [];
$catalogues = glob($root . '/language/*.po') ?: [];
foreach ($catalogues as $path) {
    $locale = basename($path, '.po');
    $entries = $parse($path);
    unset($entries['']);
    foreach (array_diff_key($entries, $template) as $id => $unused) {
        $problems[] = "{$locale}: not in template.pot: {$id}";
    }
    foreach ($template as $id => $unused) {
        $text = $entries[$id] ?? '';
        if ($text === '') {
            $problems[] = "{$locale}: not translated: {$id}";
            continue;
        }
        if ($placeholders((string) $id) !== $placeholders($text)) {
            $problems[] = "{$locale}: placeholders differ: {$id}";
        }
        // U+00A0 before a colon and inside « », U+202F before ; ! ? %, and ’.
        $spacing = '/[^\x{A0}]:(?=\s|$)|«[^\x{A0}]|[^\x{A0}]»|[^\x{202F}][;!?](?=\s|$)|[ \x{A0}]%(?=\s|$)|\'/u';
        if (str_starts_with($locale, 'fr') && preg_match($spacing, $text)) {
            $problems[] = "{$locale}: French spacing or apostrophe: {$text}";
        }
    }
    $binary = $compile($entries, $locale);
    $target = $root . '/language/' . $locale . '.mo';
    if (!$check) {
        file_put_contents($target, $binary);
    } elseif (!is_file($target) || file_get_contents($target) !== $binary) {
        $problems[] = "{$locale}.mo is out of date: run composer i18n";
    }
}

if ($problems !== []) {
    fwrite(STDERR, implode("\n", $problems) . "\n");
    exit(1);
}
printf("%d catalogue(s) complete and compiled (%d strings).\n", count($catalogues), count($template));
