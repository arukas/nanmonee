<?php

namespace App\Mcp;

use App\Enums\CertificateKeyAlgorithm;
use App\Enums\CertificateSource;
use App\Http\Requests\SaveCertificateRequest;
use App\Models\AdminMcpToken;
use App\Models\Certificate;
use App\Models\Node;
use App\Services\Certificates\CertificateManagement;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;

class CertificateTools
{
    private const FILE_BYTES = ['certificate' => 512 * 1024, 'private_key' => 128 * 1024];

    public function __construct(private CertificateManagement $certificates)
    {
    }

    public function tools(): array
    {
        $manage = [AdminMcpToken::MANAGE];
        $id = fn (JsonSchema $schema): array => ['certificate_id' => $schema->integer()->min(1)->required()];
        $certificate = AdminTool::model(Certificate::class, 'certificate_id', 'update');

        return [
            new AdminTool(
                'certificates_list',
                '分页查看证书及节点引用数量。',
                $this->list(...),
                fn (JsonSchema $schema): array => ['page' => $schema->integer()->min(1)]
            ),
            new AdminTool('certificate_options', '查询证书来源、密钥算法和上传格式。', $this->options(...)),
            new AdminTool(
                'certificate_get',
                '按 ID 查询证书链、使用节点、签发状态和 revision。',
                $this->show(...),
                fn (JsonSchema $schema): array => [...$id($schema), 'after_revision' => $schema->integer()->min(0)],
                targetArgument: 'certificate_id',
                authorize: $certificate
            ),
            new AdminTool('certificate_create', '上传证书与私钥、自签或提交 DNS-01 签发。', $this->create(...), $this->fields(...), $manage),
            new AdminTool(
                'certificate_update',
                '更新证书设置或替换上传的证书链与私钥。',
                $this->update(...),
                fn (JsonSchema $schema): array => [...$id($schema), ...$this->fields($schema)],
                $manage,
                'certificate_id',
                $certificate
            ),
            new AdminTool(
                'certificate_renew',
                '加入续期队列，随后用原 revision 查询签发结果。',
                $this->renew(...),
                $id,
                $manage,
                'certificate_id',
                $certificate
            ),
            new AdminTool(
                'certificate_delete',
                '删除未被节点引用的证书。',
                $this->delete(...),
                $id,
                $manage,
                'certificate_id',
                $this->deletionTarget(...)
            ),
        ];
    }

    private function fields(JsonSchema $schema): array
    {
        $fields = [
            'name' => $schema->string()->max(100)->required(),
            'source' => $schema->string()->enum(array_column(CertificateSource::cases(), 'value'))->required(),
            'key_algorithm' => $schema->string()->enum(array_column(CertificateKeyAlgorithm::cases(), 'value')),
            'domains' => $schema->string()->max(4096)->description('自签与 DNS-01 的证书域名，用空格或逗号分隔。'),
            'cloudflare_zone_id' => $schema->string()->min(32)->max(32),
            'cloudflare_token' => $schema->string()->max(255),
            'certificate_pem' => $schema->string()->max(262144),
            'private_key_pem' => $schema->string()->max(65536),
        ];
        foreach (self::FILE_BYTES as $kind => $maxBytes) {
            $fields[$kind.'_base64'] = $schema->string()->max(4 * (int) ceil($maxBytes / 3))
                ->description('Base64 文件内容，解码后的大小限制同网页上传。');
        }

        return $fields;
    }

    private function options(): array
    {
        Gate::authorize('create', Certificate::class);

        return [
            'sources' => array_map(fn (CertificateSource $source): array => ['value' => $source->value, 'label' => $source->label()], CertificateSource::cases()),
            'key_algorithms' => array_map(fn (CertificateKeyAlgorithm $algorithm): array => ['value' => $algorithm->value, 'label' => $algorithm->label()], CertificateKeyAlgorithm::cases()),
            'default_key_algorithm' => CertificateKeyAlgorithm::default()->value,
            'file_size_limits_bytes' => self::FILE_BYTES,
        ];
    }

    private function list(Request $request): array
    {
        Gate::authorize('viewAny', Certificate::class);
        $data = $request->validate(['page' => ['sometimes', 'integer:strict', 'min:1', 'max:100000']]);
        $page = Certificate::withCount('nodes')->latest('id')->simplePaginate(15, ['*'], 'page', $data['page'] ?? 1);

        return [
            'rows' => $page->map(fn (Certificate $certificate): array => [...$this->summary($certificate), 'nodes_count' => $certificate->nodes_count])->all(),
            'next_page' => $page->hasMorePages() ? $page->currentPage() + 1 : null,
        ];
    }

    private function summary(Certificate $certificate): array
    {
        return [
            ...$certificate->only(['id', 'name', 'domains', 'status', 'revision']),
            'source' => $certificate->source->value,
            'key_algorithm' => $certificate->key_algorithm?->value,
            'expires_at' => $certificate->expires_at?->toIso8601String(),
            'has_error' => $certificate->last_error !== null,
        ];
    }

    private function show(Request $request, Certificate $certificate): array
    {
        $data = $request->validate(['after_revision' => ['sometimes', 'integer:strict', 'min:0']]);
        $nodes = $certificate->nodes()->orderBy('id')->get(['id', 'name', 'server_name', 'vps_id']);

        return [
            ...$this->summary($certificate),
            'cloudflare_zone_id' => $certificate->cloudflare_zone_id,
            'has_cloudflare_token' => $certificate->cloudflare_token !== null,
            'nodes' => $nodes->map(fn (Node $node): array => $node->only(['id', 'name', 'server_name', 'vps_id']))->all(),
            'chain' => $certificate->inspection()['chain'] ?? [],
            'renewal_observed' => isset($data['after_revision']) ? $certificate->revision > $data['after_revision'] : null,
        ];
    }

    private function create(Request $request): array
    {
        Gate::authorize('create', Certificate::class);
        $certificate = $this->certificates->create($request->user(), $this->validated($request));

        return ['certificate_id' => $certificate->id, 'status' => $certificate->status, 'revision' => $certificate->revision];
    }

    private function update(Request $request, Certificate $certificate): array
    {
        $this->certificates->update($request->user(), $certificate, $this->validated($request, $certificate));

        return ['certificate_id' => $certificate->id, 'status' => $certificate->status, 'revision' => $certificate->revision];
    }

    private function renew(Request $request, Certificate $certificate): array
    {
        return ['certificate_id' => $certificate->id, 'status' => 'queued', ...$this->certificates->queueRenewal($request->user(), $certificate)];
    }

    private function deletionTarget(Request $request): ?Certificate
    {
        $data = $request->validate(['certificate_id' => ['required', 'integer:strict', 'min:1']]);
        $certificate = Certificate::find($data['certificate_id']);
        if ($certificate !== null) {
            Gate::authorize('delete', $certificate);
        }

        return $certificate;
    }

    private function delete(Request $request, ?Certificate $certificate): array
    {
        abort_if($certificate === null, 404);
        try {
            $this->certificates->remove($request->user(), $certificate);
        } catch (ValidationException $exception) {
            abort_if(isset($exception->errors()['certificate']), 409);

            throw $exception;
        }

        return ['certificate_id' => $certificate->id];
    }

    private function validated(Request $request, ?Certificate $certificate = null): array
    {
        abort_unless(request()->isSecure(), 403);
        $fields = $request->all();
        $files = [];
        $handles = [];
        try {
            foreach (self::FILE_BYTES as $kind => $maxBytes) {
                $key = $kind.'_base64';
                if (($fields[$key] ?? null) === null) {
                    continue;
                }

                $encoded = $fields[$key];
                $decoded = is_string($encoded) && strlen($encoded) <= 4 * (int) ceil($maxBytes / 3)
                    ? base64_decode($encoded, true) : false;
                if ($decoded === false || $decoded === '' || strlen($decoded) > $maxBytes) {
                    throw ValidationException::withMessages([$key => '文件内容无效或超出网页上传大小限制。']);
                }
                $handle = tmpfile();
                abort_if($handle === false, 503);
                $handles[] = $handle;
                abort_unless(fwrite($handle, $decoded) === strlen($decoded), 503);
                $files[$kind.'_file'] = new UploadedFile(stream_get_meta_data($handle)['uri'], $kind.'.pem', test: true);
            }

            return FormRequestValidator::resolve(
                SaveCertificateRequest::class,
                $fields,
                models: $certificate === null ? [] : ['certificate' => $certificate],
                files: $files,
            )->certificateData();
        } finally {
            foreach ($handles as $handle) {
                fclose($handle);
            }
        }
    }
}
