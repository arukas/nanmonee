<?php

namespace Tests\Feature;

use App\Enums\ResetMode;
use App\Models\MemberAssignment;
use App\Models\Plan;
use App\Models\SiteResetSetting;
use App\Services\ResetCalendar;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ResetCalendarTest extends TestCase
{
    #[DataProvider('calendarBoundaries')]
    public function test_calendar_boundaries_use_local_dates_and_keep_the_original_anchor(string $mode, string $anchor, string $at, string $timezone, string $latest, string $next): void
    {
        $assignment = new MemberAssignment(['assigned_at' => $anchor]);
        $assignment->setRelation('plan', new Plan(['reset_mode' => $mode]));
        $setting = new SiteResetSetting(['default_reset_mode' => 'monthly_first_day', 'business_timezone' => $timezone]);
        $calendar = new ResetCalendar();
        $now = CarbonImmutable::parse($at);
        $this->assertSame($latest, $calendar->latest($assignment, $setting, $now)->toIso8601String());
        $this->assertSame($next, $calendar->next($assignment, $setting, $now)->toIso8601String());
        $this->assertSame(CarbonImmutable::parse($anchor)->toIso8601String(), $assignment->assigned_at->toIso8601String());
    }

    public static function calendarBoundaries(): array
    {
        return [
            'weekly before Monday' => ['weekly_monday', '2026-01-15T12:34:56Z', '2026-12-13T15:59:59Z', 'Asia/Singapore', '2026-12-06T16:00:00+00:00', '2026-12-13T16:00:00+00:00'],
            'weekly at Monday' => ['weekly_monday', '2026-01-15T12:34:56Z', '2026-12-13T16:00:00Z', 'Asia/Singapore', '2026-12-13T16:00:00+00:00', '2026-12-20T16:00:00+00:00'],
            'weekly across DST' => ['weekly_monday', '2026-01-15T12:34:56Z', '2026-03-08T12:00:00Z', 'America/New_York', '2026-03-02T05:00:00+00:00', '2026-03-09T04:00:00+00:00'],
            'before month start' => ['monthly_first_day', '2024-01-15T12:34:56Z', '2026-01-31T15:59:59Z', 'Asia/Singapore', '2025-12-31T16:00:00+00:00', '2026-01-31T16:00:00+00:00'],
            'at month start' => ['monthly_first_day', '2024-01-15T12:34:56Z', '2026-01-31T16:00:00Z', 'Asia/Singapore', '2026-01-31T16:00:00+00:00', '2026-02-28T16:00:00+00:00'],
            '31 clamps to February' => ['monthly_assignment_day', '2024-01-31T12:34:56Z', '2026-01-31T18:00:00Z', 'UTC', '2026-01-31T00:00:00+00:00', '2026-02-28T00:00:00+00:00'],
            'March restores 31' => ['monthly_assignment_day', '2024-01-31T12:34:56Z', '2026-02-28T00:00:00Z', 'UTC', '2026-02-28T00:00:00+00:00', '2026-03-31T00:00:00+00:00'],
            'month before anchor day' => ['monthly_assignment_day', '2024-01-31T12:34:56Z', '2026-03-15T12:00:00Z', 'UTC', '2026-02-28T00:00:00+00:00', '2026-03-31T00:00:00+00:00'],
            'leap February' => ['monthly_assignment_day', '2024-01-31T12:34:56Z', '2028-01-31T18:00:00Z', 'UTC', '2028-01-31T00:00:00+00:00', '2028-02-29T00:00:00+00:00'],
            'anchor uses local day' => ['monthly_assignment_day', '2024-01-31T20:00:00Z', '2026-02-01T00:00:00Z', 'Asia/Singapore', '2026-01-31T16:00:00+00:00', '2026-02-28T16:00:00+00:00'],
            'before new year' => ['yearly_first_day', '2024-02-29T12:34:56Z', '2026-12-31T15:59:59Z', 'Asia/Singapore', '2025-12-31T16:00:00+00:00', '2026-12-31T16:00:00+00:00'],
            'at new year' => ['yearly_first_day', '2024-02-29T12:34:56Z', '2026-12-31T16:00:00Z', 'Asia/Singapore', '2026-12-31T16:00:00+00:00', '2027-12-31T16:00:00+00:00'],
            'leap anchor clamps' => ['yearly_assignment_day', '2024-02-29T12:34:56Z', '2024-02-29T18:00:00Z', 'UTC', '2024-02-29T00:00:00+00:00', '2025-02-28T00:00:00+00:00'],
            'leap anchor returns' => ['yearly_assignment_day', '2024-02-29T12:34:56Z', '2027-02-28T00:00:00Z', 'UTC', '2027-02-28T00:00:00+00:00', '2028-02-29T00:00:00+00:00'],
            'before yearly anchor' => ['yearly_assignment_day', '2024-02-29T12:34:56Z', '2027-01-15T00:00:00Z', 'UTC', '2026-02-28T00:00:00+00:00', '2027-02-28T00:00:00+00:00'],
            'spring DST' => ['monthly_assignment_day', '2024-01-10T12:00:00Z', '2026-02-15T12:00:00Z', 'America/New_York', '2026-02-10T05:00:00+00:00', '2026-03-10T04:00:00+00:00'],
            'autumn DST' => ['monthly_first_day', '2024-01-10T12:00:00Z', '2026-11-01T04:00:00Z', 'America/New_York', '2026-11-01T04:00:00+00:00', '2026-12-01T05:00:00+00:00'],
            'missing midnight' => ['monthly_assignment_day', '2024-01-08T12:00:00Z', '2026-03-01T12:00:00Z', 'America/Havana', '2026-02-08T05:00:00+00:00', '2026-03-08T05:00:00+00:00'],
        ];
    }

    public function test_site_default_never_revocation_and_processed_dates_are_respected(): void
    {
        $calendar = new ResetCalendar();
        $assignment = new MemberAssignment(['assigned_at' => '2024-01-31 12:34:56']);
        $assignment->setRelation('plan', new Plan(['reset_mode' => ResetMode::SiteDefault]));
        $setting = new SiteResetSetting(['default_reset_mode' => ResetMode::Never, 'business_timezone' => 'UTC']);
        $at = CarbonImmutable::parse('2026-01-01T01:00:00Z');
        $this->assertNull($calendar->next($assignment, $setting, $at));
        $this->assertNull($calendar->latest($assignment, $setting, $at));
        $setting->default_reset_mode = ResetMode::MonthlyFirstDay;
        $assignment->forceFill(['last_reset_period' => '2026-01-01']);
        $setting->business_timezone = 'America/New_York';
        $this->assertSame('2026-02-01T05:00:00+00:00', $calendar->next($assignment, $setting, $at)->toIso8601String());
        $assignment->revoked_at = $at;
        $this->assertNull($calendar->next($assignment, $setting, $at));
        $this->assertNull($calendar->latest($assignment, $setting, $at));
    }
}
