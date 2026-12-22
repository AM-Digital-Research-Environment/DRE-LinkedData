<?php
declare(strict_types=1);

test('Omeka is told where the catalogues are, and the French one loads', function (): void {
    $config = require dirname(__DIR__) . '/config/module.config.php';
    $pattern = $config['translator']['translation_file_patterns'][0];
    assertSameValue('gettext', $pattern['type']);
    $file = $pattern['base_dir'] . '/' . sprintf($pattern['pattern'], 'fr');
    assertTrue(is_file($file), 'fr.mo is where the pattern looks');

    // Read it as a reader without the hash table does: by its two string tables.
    $mo = (string) file_get_contents($file);
    ['magic' => $magic, 'n' => $count, 'o' => $ids, 't' => $strings] = unpack('Vmagic/Vrevision/Vn/Vo/Vt', $mo);
    assertSameValue(0x950412de, $magic);
    $messages = [];
    for ($i = 0; $i < $count; $i++) {
        ['l' => $length, 'p' => $at] = unpack('Vl/Vp', $mo, $ids + 8 * $i);
        ['l' => $textLength, 'p' => $textAt] = unpack('Vl/Vp', $mo, $strings + 8 * $i);
        $messages[substr($mo, $at, $length)] = substr($mo, $textAt, $textLength);
    }
    assertSameValue('Données ouvertes liées', $messages['Linked open data']);
    // Core's French has three plural forms; a header with two breaks every page.
    assertTrue(!str_contains($messages[''], 'Plural-Forms'), 'no plural rule of its own');
});
