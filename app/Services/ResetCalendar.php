<?php

namespace App\Services;

use App\Enums\ResetMode;
use App\Models\MemberAssignment;
use App\Models\SiteResetSetting;
use Carbon\CarbonImmutable;

class ResetCalendar
{
    public function mode(MemberAssignment $assignment, SiteResetSetting $setting): ResetMode
    {
        $assignment->loadMissing('plan');

        return $assignment->resetMode() === ResetMode::SiteDefault ? $setting->default_reset_mode : $assignment->resetMode();
    }

    public function next(MemberAssignment $assignment, SiteResetSetting $setting, CarbonImmutable $after): ?CarbonImmutable
    {
        $mode = $this->mode($assignment, $setting);
        if ($assignment->revoked_at || $mode === ResetMode::Never) {
            return null;
        }
        if ($assignment->last_reset_period) {
            $after = $after->max(CarbonImmutable::parse($assignment->last_reset_period->toDateString(), $setting->business_timezone)->endOfDay());
        }
        $reference = $after->setTimezone($setting->business_timezone);
        $boundary = $this->boundary($assignment, $mode, $reference);
        if ($boundary->lte($after)) {
            if ($mode === ResetMode::WeeklyMonday) {
                return $boundary->addWeek()->startOfDay()->utc();
            }
            $reference = $this->monthly($mode) ? $reference->addMonthNoOverflow() : $reference->addYearNoOverflow();
            $boundary = $this->boundary($assignment, $mode, $reference);
        }

        return $boundary->utc();
    }

    public function latest(MemberAssignment $assignment, SiteResetSetting $setting, CarbonImmutable $at): ?CarbonImmutable
    {
        $mode = $this->mode($assignment, $setting);
        if ($assignment->revoked_at || $mode === ResetMode::Never) {
            return null;
        }
        $reference = $at->setTimezone($setting->business_timezone);
        $boundary = $this->boundary($assignment, $mode, $reference);
        if ($boundary->gt($at)) {
            $reference = $this->monthly($mode) ? $reference->subMonthNoOverflow() : $reference->subYearNoOverflow();
            $boundary = $this->boundary($assignment, $mode, $reference);
        }

        return $boundary->utc();
    }

    private function monthly(ResetMode $mode): bool
    {
        return $mode === ResetMode::MonthlyFirstDay || $mode === ResetMode::MonthlyAssignmentDay;
    }

    private function boundary(MemberAssignment $assignment, ResetMode $mode, CarbonImmutable $reference): CarbonImmutable
    {
        if ($mode === ResetMode::WeeklyMonday) {
            return $reference->startOfWeek(CarbonImmutable::MONDAY);
        }

        $anchor = $assignment->assigned_at->setTimezone($reference->timezone);
        $month = $this->monthly($mode) ? $reference->month : ($mode === ResetMode::YearlyAssignmentDay ? $anchor->month : 1);
        $day = $mode === ResetMode::MonthlyAssignmentDay || $mode === ResetMode::YearlyAssignmentDay ? $anchor->day : 1;
        $daysInMonth = CarbonImmutable::create($reference->year, $month, 1, 12, 0, 0, 'UTC')->daysInMonth;

        return CarbonImmutable::create($reference->year, $month, min($day, $daysInMonth), 0, 0, 0, $reference->timezone);
    }
}
