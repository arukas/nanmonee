<?php

namespace App\NodeApi;

use Closure;
use Illuminate\Foundation\Http\FormRequest;

class TrafficReportRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        abort_if(strlen($this->getContent()) > 262144, 413);
    }

    public function rules(): array
    {
        $seconds = static function (string $attribute, mixed $value, Closure $fail): void {
            if (!is_int($value) || $value < 0 || $value > 253402300799) {
                $fail('Invalid sampling time.');
            }
        };

        return [
            'protocol' => ['required', 'in:nanmonee-traffic-v1'],
            'batch_id' => ['required', 'string', 'regex:/\A[0-9a-f]{32}\z/'],
            'sampled_from' => ['required', $seconds],
            'sampled_to' => ['required', $seconds, 'gte:sampled_from'],
            'traffic' => [
                'required',
                'array',
                'min:1',
                'max:1000',
                function (string $attribute, mixed $value, Closure $fail): void {
                    $raw = json_decode($this->getContent());
                    if (!is_object($raw?->traffic)) {
                        $fail('Traffic must be an object.');

                        return;
                    }
                    $nonzero = false;
                    foreach (get_object_vars($raw->traffic) as $id => $pair) {
                        if (
                            !preg_match('/\A[1-9][0-9]{0,18}\z/', (string)$id)
                            || (string)(int)$id !== (string)$id
                            || !is_array($pair)
                            || count($pair) !== 2
                            || !is_int($pair[0])
                            || !is_int($pair[1])
                            || min($pair) < 0
                        ) {
                            $fail('Invalid member byte counters.');

                            return;
                        }
                        $nonzero = $nonzero || $pair[0] > 0 || $pair[1] > 0;
                    }
                    if (!$nonzero) {
                        $fail('Traffic must contain measured bytes.');
                    }
                }
            ],
        ];
    }

    public function report(): array
    {
        $data = $this->validated();
        $entries = [];
        foreach ($data['traffic'] as $id => $pair) {
            $entries[] = ['user_id' => (int)$id, 'upload_bytes' => $pair[0], 'download_bytes' => $pair[1]];
        }
        usort($entries, fn (array $one, array $two) => $one['user_id'] <=> $two['user_id']);

        return [
            'batch_id' => $data['batch_id'],
            'sampled_from' => $data['sampled_from'],
            'sampled_to' => $data['sampled_to'],
            'entries' => $entries
        ];
    }
}
