<?php

namespace App\Services;

use App\Models\AccessGroup;
use Illuminate\Validation\ValidationException;

class AccessGroupSelection
{
    public function validate(array $ids, array $retained): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        sort($ids, SORT_NUMERIC);

        $available = AccessGroup::whereIn('id', $ids)
            ->where(fn ($query) => $query->where('is_active', true)->orWhereIn('id', $retained))
            ->orderBy('id')->sharedLock()->get(['id'])->count();
        if ($available !== count($ids)) {
            throw ValidationException::withMessages(['access_group_ids' => '访问组已停用或不存在，请刷新后重新选择；停用组只能保留已有绑定。']);
        }

        return $ids;
    }
}
