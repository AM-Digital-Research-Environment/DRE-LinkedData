<?php
declare(strict_types=1);

namespace DRELinkedData\View;

/**
 * Counts and file sizes as the reader's locale writes them, for the page
 * block and the admin status panel. Without the intl extension, numbers are
 * grouped the English way.
 */
final class Figures
{
    private const UNITS = [
        'B', // @translate
        'KB', // @translate
        'MB', // @translate
        'GB', // @translate
    ];

    private readonly ?\NumberFormatter $formatter;

    /** @param callable(string):string $translate the view's translate helper */
    public function __construct(string $locale, private $translate)
    {
        $this->formatter = class_exists(\NumberFormatter::class)
            ? new \NumberFormatter($locale !== '' ? $locale : 'en', \NumberFormatter::DECIMAL)
            : null;
    }

    public function number(int $value): string
    {
        return $this->formatter !== null ? (string) $this->formatter->format($value) : number_format($value);
    }

    /** "812 B", "4.2 MB": one decimal above the byte. */
    public function size(int $bytes): string
    {
        $size = (float) $bytes;
        $unit = 0;
        while ($size >= 1024 && $unit < count(self::UNITS) - 1) {
            $size /= 1024;
            $unit++;
        }
        $rounded = round($size, $unit === 0 ? 0 : 1);
        $formatted = $this->formatter !== null
            ? (string) $this->formatter->format($rounded)
            : number_format($rounded, floor($rounded) === $rounded ? 0 : 1);
        return $formatted . ' ' . ($this->translate)(self::UNITS[$unit]);
    }
}
