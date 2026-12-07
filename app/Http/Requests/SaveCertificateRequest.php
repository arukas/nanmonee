<?php

namespace App\Http\Requests;

use App\Enums\CertificateKeyAlgorithm;
use App\Enums\CertificateSource;
use App\Models\Certificate;
use App\Services\Certificates\CertificateMaterial;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use InvalidArgumentException;

class SaveCertificateRequest extends FormRequest
{
    private ?array $uploadedMaterial = null;

    protected function prepareForValidation(): void
    {
        foreach (['name', 'source', 'key_algorithm', 'cloudflare_zone_id', 'cloudflare_token'] as $field) {
            if (is_string($this->input($field))) {
                $this->merge([$field => trim($this->input($field))]);
            }
        }
    }

    public function rules(): array
    {
        $rawSource = $this->input('source');
        $source = is_string($rawSource) ? CertificateSource::tryFrom($rawSource) : null;
        $certificate = $this->route('certificate');
        $sourceRules = ['required', Rule::enum(CertificateSource::class)];
        if ($certificate instanceof Certificate) {
            $sourceRules[] = Rule::in([$certificate->getRawOriginal('source')]);
        }

        return [
            'name' => ['required', 'string', 'max:100'],
            'source' => $sourceRules,
            'key_algorithm' => ['bail', Rule::excludeIf($source === CertificateSource::Upload), 'nullable', Rule::enum(CertificateKeyAlgorithm::class)],
            'domains' => ['bail', Rule::excludeIf($source === CertificateSource::Upload), 'nullable', 'string', 'max:4096'],
            'certificate_file' => ['bail', Rule::excludeIf($source !== CertificateSource::Upload), 'nullable', 'file', 'max:512'],
            'private_key_file' => ['bail', Rule::excludeIf($source !== CertificateSource::Upload), 'nullable', 'file', 'max:128'],
            'certificate_pem' => ['bail', Rule::excludeIf($source !== CertificateSource::Upload), 'nullable', 'string', 'max:262144'],
            'private_key_pem' => ['bail', Rule::excludeIf($source !== CertificateSource::Upload), 'nullable', 'string', 'max:65536'],
            'cloudflare_zone_id' => ['bail', Rule::excludeIf($source !== CertificateSource::Dns01), 'nullable', 'string', 'size:32', 'regex:/\A[a-f0-9]{32}\z/i'],
            'cloudflare_token' => ['bail', Rule::excludeIf($source !== CertificateSource::Dns01), 'nullable', 'string', 'max:255', 'regex:/\A[\x21-\x7e]+\z/'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $certificate = $this->route('certificate');
            $rawSource = $this->input('source');
            $source = is_string($rawSource) ? CertificateSource::tryFrom($rawSource) : null;
            if ($source === null || $validator->errors()->isNotEmpty()) {
                return;
            }

            if ($source !== CertificateSource::Upload) {
                try {
                    $domains = $this->domainList();
                    if ($domains === []) {
                        $validator->errors()->add('domains', '请至少填写一个证书域名。');
                    } elseif ($certificate instanceof Certificate && $domains !== $certificate->domains) {
                        $validator->errors()->add('domains', '证书域名创建后不能修改；需要其他域名时请新建证书。');
                    }
                } catch (InvalidArgumentException $exception) {
                    $validator->errors()->add('domains', $exception->getMessage());
                }
            }

            if ($source === CertificateSource::Dns01) {
                if (! $this->input('cloudflare_zone_id')) {
                    $validator->errors()->add('cloudflare_zone_id', '请填写 Cloudflare Zone ID。');
                }
                if (! $certificate instanceof Certificate && ! $this->input('cloudflare_token')) {
                    $validator->errors()->add('cloudflare_token', '请填写具备 Zone DNS Write 权限的 API Token。');
                }
            }

            if ($source === CertificateSource::Upload) {
                $certificatePem = $this->pemInput('certificate');
                $privateKeyPem = $this->pemInput('private_key');
                if (! $certificatePem && ! $privateKeyPem && $certificate instanceof Certificate) {
                    return;
                }
                if (! $certificatePem || ! $privateKeyPem) {
                    $validator->errors()->add('certificate_pem', '请同时提供证书链和私钥文件，或粘贴对应 PEM 内容。');

                    return;
                }
                try {
                    $this->uploadedMaterial = app(CertificateMaterial::class)->parseUploaded($certificatePem, $privateKeyPem);
                } catch (InvalidArgumentException $exception) {
                    $validator->errors()->add('certificate_pem', $exception->getMessage());
                }
            }
        });
    }

    public function certificateData(): array
    {
        return [
            ...$this->safe()->only(['name', 'source', 'cloudflare_zone_id', 'cloudflare_token']),
            'domains' => $this->domainList(),
            'key_algorithm' => $this->keyAlgorithm(),
            'update_key_algorithm' => $this->filled('key_algorithm'),
            'uploaded_material' => $this->uploadedMaterial(),
        ];
    }

    public function domainList(): array
    {
        $input = $this->input('domains');
        if (! is_string($input)) {
            return [];
        }

        return app(CertificateMaterial::class)->normalizeDomains(preg_split('/[\s,]+/', trim($input), -1, PREG_SPLIT_NO_EMPTY));
    }

    public function keyAlgorithm(): ?CertificateKeyAlgorithm
    {
        $source = CertificateSource::tryFrom((string) $this->input('source'));
        if ($source === null || $source === CertificateSource::Upload) {
            return null;
        }
        $value = $this->validated('key_algorithm');

        return is_string($value) && $value !== ''
            ? CertificateKeyAlgorithm::from($value)
            : CertificateKeyAlgorithm::default();
    }

    public function uploadedMaterial(): ?array
    {
        return $this->uploadedMaterial;
    }

    private function pemInput(string $kind): ?string
    {
        $file = $this->file($kind.'_file');
        if ($file !== null) {
            $contents = $file->get();

            return is_string($contents) && trim($contents) !== '' ? $contents : null;
        }
        $value = $this->input($kind.'_pem');

        return is_string($value) && trim($value) !== '' ? $value : null;
    }
}
