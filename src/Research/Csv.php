<?php
declare(strict_types=1);

namespace Hip\Research;

/** CSV for Excel: UTF-8 with BOM, CRLF, RFC 4180 quoting, and protection against spreadsheet formula injection. */
final class Csv
{
    public const BOM = "\xEF\xBB\xBF";

    /** @param list<scalar|null> $cells */
    public static function line(array $cells): string
    {
        return implode(',', array_map(self::cell(...), $cells)) . "\r\n";
    }

    private static function cell(mixed $v): string
    {
        if ($v === null) {
            return '';
        }
        if (is_bool($v)) {
            return $v ? '1' : '0';
        }
        if (is_float($v)) {
            $s = rtrim(rtrim(number_format($v, 4, '.', ''), '0'), '.');
            $v = $s === '' || $s === '-0' ? '0' : $s;
        }
        $s = (string) $v;
        // Text that a spreadsheet would run as a formula is prefixed with ' (numbers such as -1.5 are left alone).
        if ($s !== '' && !is_numeric($s) && strpbrk($s[0], "=+-@\t\r") !== false) {
            $s = "'" . $s;
        }

        return preg_match('/[",\r\n]/', $s) ? '"' . str_replace('"', '""', $s) . '"' : $s;
    }
}
