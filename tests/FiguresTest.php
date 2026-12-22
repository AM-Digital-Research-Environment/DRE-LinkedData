<?php
declare(strict_types=1);

use DRELinkedData\View\Figures;

test('sizes use the largest unit that keeps them above one, in the reader\'s locale', function (): void {
    $figures = new Figures('en', static fn (string $unit): string => $unit);
    assertSameValue('0 B', $figures->size(0));
    assertSameValue('1,023 B', $figures->size(1023));
    assertSameValue('1 KB', $figures->size(1024));
    assertSameValue('4.2 MB', $figures->size(4_404_019));
    assertSameValue('2,048 GB', $figures->size(2 * 1024 ** 4), 'the last unit takes everything above it');
    assertSameValue('12,345', $figures->number(12345));

    if (class_exists(\NumberFormatter::class)) {
        $french = new Figures('fr', static fn (string $unit): string => ['MB' => 'Mo'][$unit] ?? $unit);
        assertSameValue('4,2 Mo', $french->size(4_404_019));
    }
});
