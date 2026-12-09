<?php
declare(strict_types=1);

namespace Hip\Research;

/**
 * Server-rendered SVG charts. The admin panel's CSP forbids inline script and third-party code, so charts are plain
 * SVG: hover text comes from <title>, colours from CSS classes in admin.css (light and dark), and every chart has an
 * accessible name. Every piece of text is escaped here; the result is safe to print unescaped.
 */
final class ChartSvg
{
    /** Axis top for four equal steps of 1, 2 or 5 × 10^k, so every tick is a whole, clean number (4, 8, 20, 40, 100 ...). */
    public static function niceMax(int $max): int
    {
        $raw = max(1, (int) ceil($max / 4));
        $pow = 10 ** (int) floor(log10($raw));
        foreach ([1, 2, 5, 10] as $m) {
            if ($m * $pow >= $raw) {
                return (int) (4 * $m * $pow);
            }
        }

        return (int) (40 * $pow);
    }

    /** A bar with a 4px rounded top and a square bottom (grows from the baseline). */
    private static function column(float $x, float $baseY, float $w, float $h): string
    {
        $r = min(4.0, $h, $w / 2);
        if ($r <= 0) {
            return '';
        }

        return sprintf('M%.1f,%.1f v-%.1f a%.1f,%.1f 0 0 1 %.1f,-%.1f h%.1f a%.1f,%.1f 0 0 1 %.1f,%.1f v%.1f z',
            $x, $baseY, $h - $r, $r, $r, $r, $r, $w - 2 * $r, $r, $r, $r, $r, $h - $r);
    }

    private static function e(string|int|float $s): string
    {
        return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * One series of columns over time. Labels: y ticks, a few dates, and the maximum.
     * @param list<array{label:string,count:int}> $days
     */
    public static function columns(array $days, string $name, string $unit): string
    {
        $w = 640; $h = 220; $l = 34; $r = 6; $t = 18; $b = 26;
        $plotW = $w - $l - $r; $plotH = $h - $t - $b;
        $n = max(1, count($days));
        $max = max(array_column($days, 'count') ?: [0]);
        $top = self::niceMax($max);
        $slot = $plotW / $n;
        $bw = min(24.0, $slot - 6);
        $y = fn (float $v) => $t + $plotH - $plotH * $v / $top;

        $out = sprintf('<svg class="viz" viewBox="0 0 %d %d" role="img" aria-label="%s" xmlns="http://www.w3.org/2000/svg">', $w, $h, self::e("$name: " . array_sum(array_column($days, 'count')) . " $unit in the last $n days"));
        foreach ([0, 1, 2, 3, 4] as $i) {
            $v = $top * $i / 4;
            $out .= sprintf('<line class="viz-grid" x1="%d" x2="%d" y1="%.1f" y2="%.1f"/><text class="viz-tick" x="%d" y="%.1f" text-anchor="end">%s</text>', $l, $w - $r, $y($v), $y($v), $l - 6, $y($v) + 4, self::e(number_format($v)));
        }
        $peak = $max > 0 ? array_search($max, array_column($days, 'count'), true) : false;
        foreach ($days as $i => $d) {
            $cx = $l + $slot * $i + ($slot - $bw) / 2;
            if ($d['count'] > 0) {
                $bh = $plotH * $d['count'] / $top;
                $out .= sprintf('<path class="viz-bar" d="%s"><title>%s</title></path>', self::column($cx, $t + $plotH, $bw, $bh), self::e($d['label'] . ': ' . $d['count'] . " $unit"));
            }
            if ($i % 7 === 0 || $i === $n - 1 && $i % 7 > 3) {
                $out .= sprintf('<text class="viz-tick" x="%.1f" y="%d" text-anchor="middle">%s</text>', $cx + $bw / 2, $h - 8, self::e($d['label']));
            }
        }
        if ($peak !== false) { // the one extreme is labelled; the axis, tooltip and table carry the rest
            $out .= sprintf('<text class="viz-value" x="%.1f" y="%.1f" text-anchor="middle">%d</text>', $l + $slot * $peak + $slot / 2, $y((float) $max) - 5, $max);
        }

        return $out . '</svg>';
    }

    /**
     * Horizontal 100% stacked bars (one row per group, three segments) with a 2px gap between segments.
     * @param list<array{label:string,within:int,above:int,below:int}> $rows
     */
    public static function status(array $rows): string
    {
        $rowH = 44; $labelW = 190; $barX = $labelW + 8; $w = 640; $barW = $w - $barX - 8; $barH = 24;
        $h = count($rows) * $rowH + 8;
        $aria = [];
        foreach ($rows as $r) {
            $n = $r['within'] + $r['above'] + $r['below'];
            $aria[] = $r['label'] . ': ' . ($n ? round(100 * $r['within'] / $n) . '% within target' : 'no readings');
        }
        $out = sprintf('<svg class="viz" viewBox="0 0 %d %d" role="img" aria-label="%s" xmlns="http://www.w3.org/2000/svg">', $w, $h, self::e('Share of readings within, above and below target. ' . implode('; ', $aria)));
        $glyph = ['within' => '✓ Within target', 'above' => '▲ Above target', 'below' => '▼ Below target'];
        foreach ($rows as $i => $r) {
            $n = $r['within'] + $r['above'] + $r['below'];
            $cy = 4 + $i * $rowH + $rowH / 2;
            $out .= sprintf('<text class="viz-label" x="0" y="%.1f">%s</text><text class="viz-sub" x="0" y="%.1f">%s</text>', $cy - 2, self::e($r['label']), $cy + 14, self::e('n = ' . number_format($n)));
            if ($n === 0) {
                $out .= sprintf('<text class="viz-sub" x="%d" y="%.1f">No readings yet</text>', $barX, $cy + 4);
                continue;
            }
            $x = $barX;
            foreach (['within', 'above', 'below'] as $k) {
                if ($r[$k] === 0) {
                    continue;
                }
                $sw = $barW * $r[$k] / $n;
                $pct = round(100 * $r[$k] / $n);
                $out .= sprintf('<g><title>%s</title><rect class="viz-%s" x="%.1f" y="%.1f" width="%.1f" height="%d" rx="3"/>', self::e($r['label'] . ': ' . $glyph[$k] . ' – ' . $r[$k] . ' of ' . $n . " ($pct%)"), $k, $x, $cy - $barH / 2, max(0.0, $sw - 2), $barH);
                if ($sw >= 46) { // only when the text fits with padding; otherwise the legend and tooltip carry it
                    $out .= sprintf('<text class="viz-on-%s" x="%.1f" y="%.1f" text-anchor="middle">%d%%</text>', $k, $x + ($sw - 2) / 2, $cy + 4, $pct);
                }
                $out .= '</g>';
                $x += $sw;
            }
        }

        return $out . '</svg>';
    }

    /**
     * Horizontal bars, one series, the count at the tip.
     * @param list<array{label:string,value:int}> $rows
     */
    public static function bars(array $rows, string $name): string
    {
        $rowH = 38; $labelW = 170; $barX = $labelW + 8; $w = 640; $barH = 22;
        $max = max(array_column($rows, 'value') ?: [0]);
        $barMax = $w - $barX - 44;
        $h = count($rows) * $rowH + 6;
        $aria = implode('; ', array_map(fn ($r) => $r['label'] . ': ' . $r['value'], $rows));
        $out = sprintf('<svg class="viz" viewBox="0 0 %d %d" role="img" aria-label="%s" xmlns="http://www.w3.org/2000/svg">', $w, $h, self::e("$name. $aria"));
        foreach ($rows as $i => $r) {
            $cy = 3 + $i * $rowH + $rowH / 2;
            $bw = $max > 0 ? $barMax * $r['value'] / $max : 0;
            $out .= sprintf('<text class="viz-label" x="0" y="%.1f">%s</text>', $cy + 4, self::e($r['label']));
            if ($bw > 0) {
                $rr = min(4.0, $bw);
                $out .= sprintf('<path class="viz-bar" d="M%d,%.1f h%.1f a%.1f,%.1f 0 0 1 %.1f,%.1f v%.1f a%.1f,%.1f 0 0 1 -%.1f,%.1f h-%.1f z"><title>%s</title></path>',
                    $barX, $cy - $barH / 2, $bw - $rr, $rr, $rr, $rr, $rr, $barH - 2 * $rr, $rr, $rr, $rr, $rr, $bw - $rr, self::e($r['label'] . ': ' . $r['value']));
            }
            $out .= sprintf('<text class="viz-value" x="%.1f" y="%.1f">%d</text>', $barX + $bw + 6, $cy + 4, $r['value']);
        }

        return $out . '</svg>';
    }
}
