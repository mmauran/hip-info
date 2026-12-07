<?php
declare(strict_types=1);

namespace Hip\Sync;

/** The 11 reading slots from the app design. */
enum GlucoseSlot: string
{
    case Fasting = 'fasting';
    case BeforeBreakfast = 'before_breakfast';
    case AfterBreakfast1h = 'after_breakfast_1h';
    case AfterBreakfast2h = 'after_breakfast_2h';
    case BeforeLunch = 'before_lunch';
    case AfterLunch1h = 'after_lunch_1h';
    case AfterLunch2h = 'after_lunch_2h';
    case BeforeDinner = 'before_dinner';
    case AfterDinner1h = 'after_dinner_1h';
    case AfterDinner2h = 'after_dinner_2h';
    case Bedtime = 'bedtime';

    /** Which target range applies; pre-meal and bedtime slots have none (open question with the client). */
    public function targetKey(): ?string
    {
        return match ($this) {
            self::Fasting => 'fasting',
            self::AfterBreakfast1h, self::AfterLunch1h, self::AfterDinner1h => 'post_1h',
            self::AfterBreakfast2h, self::AfterLunch2h, self::AfterDinner2h => 'post_2h',
            default => null,
        };
    }
}
