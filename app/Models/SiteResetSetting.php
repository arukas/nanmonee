<?php

namespace App\Models;

use App\Enums\ResetMode;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property ResetMode $default_reset_mode
 * @property string $business_timezone
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property array<array-key, mixed>|null $subscription_domains
 * @property bool $prefer_subscription_domain
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SiteResetSetting newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SiteResetSetting newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SiteResetSetting query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SiteResetSetting whereBusinessTimezone($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SiteResetSetting whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SiteResetSetting whereDefaultResetMode($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SiteResetSetting whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SiteResetSetting wherePreferSubscriptionDomain($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SiteResetSetting whereSubscriptionDomains($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SiteResetSetting whereUpdatedAt($value)
 * @mixin \Eloquent
 */
#[Fillable(['default_reset_mode', 'business_timezone'])]
class SiteResetSetting extends Model
{
    protected function casts(): array
    {
        return [
            'default_reset_mode' => ResetMode::class,
            'subscription_domains' => 'array',
            'prefer_subscription_domain' => 'boolean',
        ];
    }
}
