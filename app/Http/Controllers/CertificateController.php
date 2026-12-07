<?php

namespace App\Http\Controllers;

use App\Enums\CertificateSource;
use App\Http\Requests\SaveCertificateRequest;
use App\Jobs\RenewCertificate;
use App\Models\Certificate;
use App\Models\CertificateOperation;
use App\Models\User;
use App\Services\Certificates\CertificateMaterial;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class CertificateController extends Controller
{
    public function index(): View
    {
        return view('certificates.index', [
            'certificates' => Certificate::withCount('nodes')->latest('id')->paginate(15),
        ]);
    }

    public function create(): View
    {
        return view('certificates.form', ['certificate' => new Certificate()]);
    }

    public function store(SaveCertificateRequest $request, CertificateMaterial $material): RedirectResponse
    {
        $source = CertificateSource::from($request->validated('source'));
        $keyAlgorithm = $request->keyAlgorithm();
        $contents = match ($source) {
            CertificateSource::Upload => $request->uploadedMaterial(),
            CertificateSource::SelfSigned => $material->generateSelfSigned($request->domainList(), $keyAlgorithm),
            CertificateSource::Dns01 => [],
        };
        $certificate = DB::transaction(function () use ($request, $source, $keyAlgorithm, $contents): Certificate {
            $certificate = Certificate::forceCreate([
                'name' => $request->validated('name'),
                'source' => $source,
                'key_algorithm' => $keyAlgorithm,
                'domains' => $contents['domains'] ?? $request->domainList(),
                'status' => $source === CertificateSource::Dns01 ? 'pending' : 'active',
                'revision' => 1,
                'cloudflare_zone_id' => $source === CertificateSource::Dns01 ? $request->validated('cloudflare_zone_id') : null,
                'cloudflare_token' => $source === CertificateSource::Dns01 ? $request->validated('cloudflare_token') : null,
                ...$contents,
            ]);
            $this->recordOperation($request->user(), $certificate, 'created');

            return $certificate;
        }, 5);
        if ($source === CertificateSource::Dns01) {
            RenewCertificate::dispatch($certificate->id);
        }

        return redirect()->route('certificates.edit', $certificate)->with('status', $source === CertificateSource::Dns01 ? '证书已创建，正在通过 DNS-01 申请。' : '证书已创建，可在节点配置中选择。');
    }

    public function edit(Certificate $certificate): View
    {
        return view('certificates.form', ['certificate' => $certificate->load('nodes.vps')]);
    }

    public function update(SaveCertificateRequest $request, Certificate $certificate): RedirectResponse
    {
        $contents = $request->uploadedMaterial();
        DB::transaction(function () use ($request, $certificate, $contents): void {
            DB::table('certificates')->where('id', $certificate->id)->update(['id' => DB::raw('id')]);
            $certificate->refresh();
            if ($contents !== null) {
                $replacement = new Certificate(['domains' => $contents['domains']]);
                foreach ($certificate->nodes as $node) {
                    if (! $replacement->covers($node->server_name)) {
                        throw ValidationException::withMessages(['certificate_pem' => '新证书不再覆盖节点 '.$node->name.' 的 SNI，请先调整节点或保留原域名。']);
                    }
                }
            }

            $before = $this->snapshot($certificate);
            $certificate->name = $request->validated('name');
            if ($certificate->source->autoRenews() && $request->filled('key_algorithm')) {
                $certificate->key_algorithm = $request->keyAlgorithm();
            }
            if ($certificate->source === CertificateSource::Dns01) {
                $certificate->cloudflare_zone_id = $request->validated('cloudflare_zone_id');
                if ($request->validated('cloudflare_token') !== null && $request->validated('cloudflare_token') !== '') {
                    $certificate->cloudflare_token = $request->validated('cloudflare_token');
                }
            }
            if ($contents !== null) {
                $certificate->forceFill([
                    ...$contents,
                    'status' => 'active',
                    'last_error' => null,
                    'revision' => $certificate->revision + 1,
                ]);
            }
            if ($certificate->isDirty()) {
                $certificate->save();
                $this->recordOperation($request->user(), $certificate, 'updated', $before);
            }
        }, 5);

        return redirect()->route('certificates.edit', $certificate)->with('status', '证书配置已保存。');
    }

    public function renew(Certificate $certificate): RedirectResponse
    {
        if (! $certificate->source->autoRenews()) {
            throw ValidationException::withMessages(['certificate' => '上传证书不自动续期，请在编辑页上传新证书。']);
        }
        DB::transaction(fn () => $this->recordOperation(request()->user(), $certificate, 'renewal_queued'), 5);
        RenewCertificate::dispatch($certificate->id);

        return redirect()->route('certificates.edit', $certificate)->with('status', '已加入续期队列；成功后节点会在下次配置同步时收到新证书。');
    }

    public function destroy(Certificate $certificate): RedirectResponse
    {
        DB::transaction(function () use ($certificate): void {
            $certificate->refresh();
            if ($certificate->nodes()->exists()) {
                throw ValidationException::withMessages(['certificate' => '仍有节点使用此证书，请先更改节点证书。']);
            }
            $this->recordOperation(request()->user(), $certificate, 'deleted');
            $certificate->delete();
        }, 5);

        return redirect()->route('certificates.index')->with('status', '证书已删除，操作记录已保留。');
    }

    private function snapshot(Certificate $certificate): array
    {
        return [
            'name' => $certificate->name,
            'source' => $certificate->source->value,
            'key_algorithm' => $certificate->key_algorithm?->value,
            'domains' => $certificate->domains,
            'status' => $certificate->status,
            'expires_at' => $certificate->expires_at?->toIso8601String(),
            'revision' => $certificate->revision,
            'cloudflare_zone_id' => $certificate->cloudflare_zone_id,
        ];
    }

    private function recordOperation(User $actor, Certificate $certificate, string $action, ?array $before = null): void
    {
        CertificateOperation::create([
            'certificate_id' => $certificate->id,
            'actor_id' => $actor->id,
            'action' => $action,
            'values_before' => $before,
            'values_after' => $this->snapshot($certificate),
        ]);
    }
}
