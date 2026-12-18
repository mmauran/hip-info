<?php
declare(strict_types=1);

namespace Hip\Tests;

use Hip\Research\Csv;
use Hip\Research\Metrics;
use PHPUnit\Framework\TestCase;

/** Pure functions: no database needed. */
final class MetricsTest extends TestCase
{
    private const T = [
        'fasting' => ['mg_dl' => [70.0, 95.0], 'mmol_l' => [3.9, 5.3]],
        'post_1h' => ['mg_dl' => [110.0, 140.0], 'mmol_l' => [6.1, 7.8]],
        'post_2h' => ['mg_dl' => [100.0, 120.0], 'mmol_l' => [5.6, 6.7]],
    ];

    public function testGlucoseStatusIsInclusiveAtTheBounds(): void
    {
        $this->assertSame('within', Metrics::glucoseStatus('fasting', 95.0, 'mg/dL', self::T));
        $this->assertSame('within', Metrics::glucoseStatus('fasting', 70.0, 'mg/dL', self::T));
        $this->assertSame('above', Metrics::glucoseStatus('fasting', 95.1, 'mg/dL', self::T));
        $this->assertSame('below', Metrics::glucoseStatus('fasting', 69.9, 'mg/dL', self::T));
    }

    public function testNeverConvertsUnitsToCompare(): void
    {
        // 7.8 mmol/L is 140.5 mg/dL, yet each is judged against its own published range.
        $this->assertSame('within', Metrics::glucoseStatus('after_lunch_1h', 7.8, 'mmol/L', self::T));
        $this->assertSame('above', Metrics::glucoseStatus('after_lunch_1h', 140.5, 'mg/dL', self::T));
    }

    public function testSlotsMapToTheirTargetAndSomeHaveNone(): void
    {
        $this->assertSame('within', Metrics::glucoseStatus('after_dinner_2h', 6.7, 'mmol/L', self::T));
        $this->assertSame('above', Metrics::glucoseStatus('after_breakfast_2h', 6.8, 'mmol/L', self::T));
        foreach (['before_breakfast', 'before_lunch', 'before_dinner', 'bedtime', 'unknown_slot'] as $slot) {
            $this->assertSame('', Metrics::glucoseStatus($slot, 5.0, 'mmol/L', self::T), $slot);
        }
        $this->assertSame('', Metrics::glucoseStatus('fasting', 5.0, 'mmol/L', []), 'missing target config');
    }

    public function testBmiRoundsToOneDecimalAndCategorises(): void
    {
        $this->assertSame(24.0, Metrics::bmi(160.0, 61.5));
        $this->assertNull(Metrics::bmi(null, 60.0));
        $this->assertNull(Metrics::bmi(160.0, 0.0));
        foreach ([[18.4, 'underweight'], [18.5, 'normal'], [22.9, 'normal'], [23.0, 'overweight'], [27.4, 'overweight'], [27.5, 'obese']] as [$b, $c]) {
            $this->assertSame($c, Metrics::bmiCategory($b), (string) $b);
        }
        $this->assertSame('', Metrics::bmiCategory(null));
    }

    public function testWeightGainIsCurrentMinusPre(): void
    {
        $this->assertSame(2.5, Metrics::weightGain(61.5, 64.0));
        $this->assertSame(-1.0, Metrics::weightGain(61.5, 60.5));
        $this->assertNull(Metrics::weightGain(null, 64.0));
    }

    public function testLocalTimeUsesTheDeviceOffset(): void
    {
        $this->assertSame('2026-11-14 06:00:00', Metrics::localTime('2026-11-14 00:30:00', 330));
        $this->assertSame('2026-11-13 19:30:00', Metrics::localTime('2026-11-14 00:30:00', -300));
        $this->assertSame('', Metrics::localTime('2026-11-14 00:30:00', null));
        $this->assertSame('2026-11-14T00:30:00Z', Metrics::iso('2026-11-14 00:30:00'));
    }

    public function testCsvQuotingBomAndNulls(): void
    {
        $this->assertSame("a,\"b,c\",\"d\"\"e\",,1.5\r\n", Csv::line(['a', 'b,c', 'd"e', null, 1.5]));
        $this->assertSame("\"line1\nline2\"\r\n", Csv::line(["line1\nline2"]));
        $this->assertSame("\xEF\xBB\xBF", Csv::BOM);
    }

    public function testCsvNumbersAndBooleans(): void
    {
        $this->assertSame("64,64.2,-1.5,0,1\r\n", Csv::line([64.0, 64.2, -1.5, 0.0, true]));
        $this->assertSame("0\r\n", Csv::line([false]));
    }

    public function testCsvBlocksSpreadsheetFormulas(): void
    {
        $this->assertSame("'=1+1,'@SUM(A1),'+cmd,'-x,-3\r\n", Csv::line(['=1+1', '@SUM(A1)', '+cmd', '-x', '-3']));
    }
}
