<?php

namespace App\Services;

use App\Enums\ResetMode;
use App\Models\SiteResetSetting;
use App\Models\SiteResetSettingOperation;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class SiteResetSettings
{
    public function __construct(private MemberAssignmentService $assignments)
    {
    }

    public static function modes(): array
    {
        return array_values(array_filter(ResetMode::cases(), fn (ResetMode $mode) => ! in_array($mode, [ResetMode::SiteDefault, ResetMode::WeeklyMonday], true)));
    }

    public function update(User $actor, array $data): ?int
    {
        return DB::transaction(function () use ($actor, $data): ?int {
            $setting = SiteResetSetting::lockForUpdate()->findOrFail(1);
            $before = $setting->only(['default_reset_mode', 'business_timezone']);
            $setting->fill($data);

            if ($setting->isDirty()) {
                $timezoneChanged = $setting->isDirty('business_timezone');
                $setting->save();
                $this->assignments->reschedule($setting, $timezoneChanged);
                return SiteResetSettingOperation::create([
                    'setting_id' => $setting->id,
                    'actor_id' => $actor->id,
                    'values_before' => $before,
                    'values_after' => $setting->only(['default_reset_mode', 'business_timezone']),
                ])->id;
            }

            return null;
        }, 5);
    }
}
