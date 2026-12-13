<?php

namespace App\Enums;

enum ResetMode: string
{
    case WeeklyMonday = 'weekly_monday';
    case SiteDefault = 'site_default';
    case MonthlyFirstDay = 'monthly_first_day';
    case MonthlyAssignmentDay = 'monthly_assignment_day';
    case Never = 'never';
    case YearlyFirstDay = 'yearly_first_day';
    case YearlyAssignmentDay = 'yearly_assignment_day';

    public function label(): string
    {
        return match ($this) {
            self::WeeklyMonday => '每周一 00:00',
            self::SiteDefault => '跟随站点默认',
            self::MonthlyFirstDay => '每月 1 日',
            self::MonthlyAssignmentDay => '按分配日期每月',
            self::Never => '不重置',
            self::YearlyFirstDay => '每年 1 月 1 日',
            self::YearlyAssignmentDay => '按分配日期每年',
        };
    }
}
