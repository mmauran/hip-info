<?php
declare(strict_types=1);

namespace Hip;

/** Splits db/schema.sql into statements; strips "--" comments first so a ";" inside a comment cannot break it. */
final class Schema
{
    /** @return list<string> */
    public static function statements(string $file): array
    {
        $sql = preg_replace('/--[^\n]*/', '', file_get_contents($file));

        return array_values(array_filter(array_map('trim', explode(';', $sql))));
    }
}
