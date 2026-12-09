<?php
declare(strict_types=1);

namespace Hip\Tests;

use Hip\Research\ChartSvg;
use PHPUnit\Framework\TestCase;

/** Pure: no database. */
final class ChartSvgTest extends TestCase
{
    public function testAxisTopGivesFourWholeCleanSteps(): void
    {
        foreach ([[0, 4], [3, 4], [4, 4], [5, 8], [8, 8], [9, 12], [17, 20], [21, 40], [37, 40], [90, 100], [101, 120], [999, 1000]] as [$max, $top]) {
            $this->assertSame($top, ChartSvg::niceMax($max), "max $max");
            $this->assertSame(0, ChartSvg::niceMax($max) % 4, 'ticks are whole numbers');
        }
    }

    private function days(array $counts): array
    {
        return array_map(fn ($c, $i) => ['label' => ($i + 1) . ' Nov', 'count' => $c], $counts, array_keys($counts));
    }

    public function testColumnsDrawOneBarPerNonZeroDayWithTooltipAndName(): void
    {
        $svg = ChartSvg::columns($this->days([0, 3, 0, 5]), 'Readings per day', 'readings');

        $this->assertSame(2, substr_count($svg, '<path class="viz-bar"'));
        $this->assertStringContainsString('<title>2 Nov: 3 readings</title>', $svg);
        $this->assertStringContainsString('role="img"', $svg);
        $this->assertStringContainsString('aria-label="Readings per day: 8 readings in the last 4 days"', $svg);
        $this->assertStringNotContainsString('<script', $svg);
    }

    public function testEmptyColumnsStillRender(): void
    {
        $svg = ChartSvg::columns($this->days(array_fill(0, 30, 0)), 'Readings per day', 'readings');
        $this->assertStringNotContainsString('<path class="viz-bar"', $svg);
        $this->assertStringContainsString('<svg', $svg);
    }

    public function testTextIsEscaped(): void
    {
        $svg = ChartSvg::bars([['label' => '<script>alert(1)</script>', 'value' => 2]], 'x" onload="evil');
        $this->assertStringNotContainsString('<script>', $svg);
        $this->assertStringNotContainsString('onload="evil', $svg);
        $this->assertStringContainsString('&lt;script&gt;', $svg);
    }

    public function testStatusBarsSkipZeroSegmentsAndHandleNoData(): void
    {
        $svg = ChartSvg::status([
            ['label' => 'Fasting', 'within' => 6, 'above' => 3, 'below' => 0],
            ['label' => '1 hour after meals', 'within' => 0, 'above' => 0, 'below' => 0],
        ]);

        $this->assertSame(1, substr_count($svg, 'class="viz-within"'));
        $this->assertSame(1, substr_count($svg, 'class="viz-above"'));
        $this->assertSame(0, substr_count($svg, 'class="viz-below"'), 'no zero-width segment');
        $this->assertStringContainsString('67% within target', $svg);
        $this->assertStringContainsString('No readings yet', $svg);
        $this->assertStringContainsString('✓ Within target', $svg); // the tooltip carries icon + label, never colour alone
    }

    public function testNarrowSegmentsGetNoInlineLabel(): void
    {
        $svg = ChartSvg::status([['label' => 'Fasting', 'within' => 99, 'above' => 1, 'below' => 0]]);
        $this->assertStringContainsString('class="viz-on-within"', $svg);
        $this->assertStringNotContainsString('class="viz-on-above"', $svg); // 1% of the bar is too thin for text
    }

    public function testBarsHandleAllZero(): void
    {
        $svg = ChartSvg::bars([['label' => 'Normal', 'value' => 0], ['label' => 'Obese', 'value' => 0]], 'BMI');
        $this->assertStringNotContainsString('<path', $svg);
        $this->assertSame(2, substr_count($svg, 'class="viz-value"'));
    }
}
