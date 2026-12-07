<?php

namespace App\Http\Requests;

use App\Services\OperationHistory;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class OperationHistoryRequest extends FormRequest
{
    protected $stopOnFirstFailure = true;

    public function rules(): array
    {
        $failures = $this->routeIs('operations.failures');

        return [
            'type' => ['nullable', 'string', Rule::in($failures ? ['queue', 'schedule'] : array_keys(OperationHistory::SOURCES))],
            'object_id' => [Rule::prohibitedIf($failures), 'nullable', 'integer', 'between:1,2147483647'],
            'action' => [Rule::prohibitedIf($failures), 'nullable', 'string', Rule::in(array_keys(OperationHistory::ACTIONS))],
            'start' => ['nullable', 'required_with:end', 'date_format:Y-m-d'],
            'end' => ['nullable', 'required_with:start', 'date_format:Y-m-d', 'after_or_equal:start'],
            'page' => ['nullable', 'integer', 'between:1,2147483647'],
        ];
    }

    public function getRedirectUrl(): string
    {
        return route($this->routeIs('operations.failures') ? 'operations.failures' : 'operations.index');
    }

    public function messages(): array
    {
        return [
            'type.*' => '请选择有效的对象或任务类型。',
            'object_id.*' => '请填写有效对象编号；任务失败不使用对象编号。',
            'action.*' => '请选择有效操作；任务失败不使用操作筛选。',
            'start.*' => '请填写有效的开始和结束日期，格式为 YYYY-MM-DD。',
            'end.*' => '请填写不早于开始日期的结束日期，格式为 YYYY-MM-DD。',
            'page.*' => '请选择有效页码。',
        ];
    }
}
