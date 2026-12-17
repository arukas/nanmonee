<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use RuntimeException;

class MihomoRuleSetSync
{
    public const string ZSTD_MAGIC = "\x28\xb5\x2f\xfd";

    /**
     * @return array<string, string>
     */
    public function sets(): array
    {
        $sets = config('mihomo-rules.sets', []);

        return is_array($sets) ? $sets : [];
    }

    public function path(string $name): ?string
    {
        if (! array_key_exists($name, $this->sets())) {
            return null;
        }

        return rtrim((string) config('mihomo-rules.storage_path', storage_path('app/mihomo-rules')), '/').'/'.$name.'.mrs';
    }

    /**
     * @return array<string, array{status: string, bytes?: int, sha256?: string, error?: string}>
     */
    public function sync(?string $only = null): array
    {
        $sets = $this->sets();
        if ($only !== null) {
            if (! array_key_exists($only, $sets)) {
                throw new InvalidArgumentException("Unknown Mihomo rule set: {$only}");
            }
            $sets = [$only => $sets[$only]];
        }

        $results = [];
        foreach ($sets as $name => $url) {
            try {
                $results[$name] = $this->syncOne($name, $url);
            } catch (RuntimeException $exception) {
                $results[$name] = [
                    'status' => 'failed',
                    'error' => $exception->getMessage(),
                ];
            }
        }

        return $results;
    }

    /**
     * @return array{status: string, bytes: int, sha256: string}
     */
    private function syncOne(string $name, string $url): array
    {
        try {
            $response = Http::withUserAgent('nanmonee-rules-sync')
                ->connectTimeout(10)
                ->timeout(30)
                ->get($url);
        } catch (ConnectionException $exception) {
            throw new RuntimeException('连接上游规则集失败: '.$exception->getMessage(), 0, $exception);
        }

        if (! $response->successful()) {
            throw new RuntimeException('上游返回异常状态码: HTTP '.$response->status());
        }

        $body = $response->body();
        $bytes = strlen($body);
        $minBytes = (int) config('mihomo-rules.min_bytes', 1024);
        $maxBytes = (int) config('mihomo-rules.max_bytes', 4 * 1024 * 1024);

        if ($bytes < $minBytes || $bytes > $maxBytes) {
            throw new RuntimeException("规则集大小超出合理范围 ({$bytes} bytes)");
        }

        if (! str_starts_with($body, self::ZSTD_MAGIC)) {
            throw new RuntimeException('规则集内容不是有效的 .mrs (Zstandard) 二进制格式');
        }

        $target = $this->path($name);
        if ($target === null) {
            throw new RuntimeException("未知的规则集名称: {$name}");
        }

        $dir = dirname($target);
        if (! is_dir($dir) && ! mkdir($dir, 0755, true) && ! is_dir($dir)) {
            throw new RuntimeException("无法创建规则集目录: {$dir}");
        }

        $sha256 = hash('sha256', $body);
        if (is_file($target) && hash_file('sha256', $target) === $sha256) {
            return ['status' => 'unchanged', 'bytes' => $bytes, 'sha256' => $sha256];
        }

        $tmp = $target.'.tmp.'.bin2hex(random_bytes(4));
        if (file_put_contents($tmp, $body, LOCK_EX) !== $bytes) {
            @unlink($tmp);
            throw new RuntimeException("写入临时规则集失败: {$tmp}");
        }

        @chmod($tmp, 0644);
        if (! rename($tmp, $target)) {
            @unlink($tmp);
            throw new RuntimeException("原子替换规则集失败: {$target}");
        }

        return ['status' => 'updated', 'bytes' => $bytes, 'sha256' => $sha256];
    }
}
