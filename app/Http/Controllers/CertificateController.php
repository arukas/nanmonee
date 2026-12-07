<?php

namespace App\Http\Controllers;

use App\Enums\CertificateSource;
use App\Http\Requests\SaveCertificateRequest;
use App\Models\Certificate;
use App\Services\Certificates\CertificateManagement;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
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

    public function store(SaveCertificateRequest $request, CertificateManagement $certificates): RedirectResponse
    {
        $certificate = $certificates->create($request->user(), $request->certificateData());

        return redirect()->route('certificates.edit', $certificate)->with('status', $certificate->source === CertificateSource::Dns01 ? '证书已创建，正在通过 DNS-01 申请。' : '证书已创建，可在节点配置中选择。');
    }

    public function edit(Certificate $certificate): View
    {
        return view('certificates.form', ['certificate' => $certificate->load('nodes.vps')]);
    }

    public function update(SaveCertificateRequest $request, Certificate $certificate, CertificateManagement $certificates): RedirectResponse
    {
        $certificates->update($request->user(), $certificate, $request->certificateData());

        return redirect()->route('certificates.edit', $certificate)->with('status', '证书配置已保存。');
    }

    public function renew(Request $request, Certificate $certificate, CertificateManagement $certificates): RedirectResponse
    {
        $certificates->queueRenewal($request->user(), $certificate);

        return redirect()->route('certificates.edit', $certificate)->with('status', '已加入续期队列；成功后节点会在下次配置同步时收到新证书。');
    }

    public function destroy(Request $request, Certificate $certificate, CertificateManagement $certificates): RedirectResponse
    {
        $certificates->remove($request->user(), $certificate);

        return redirect()->route('certificates.index')->with('status', '证书已删除，操作记录已保留。');
    }
}
