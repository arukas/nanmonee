<?php

namespace App\Mcp;

use App\Models\AdminMcpCall;
use App\Models\AdminMcpToken;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Contracts\HasUriTemplate;
use Laravel\Mcp\Server\Resource;
use Laravel\Mcp\Support\UriTemplate;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;

class AdminAttachmentResource extends Resource implements HasUriTemplate
{
    protected string $description = '凭签发附件时使用的 Token 领取短期敏感附件。';

    public function uriTemplate(): UriTemplate
    {
        return new UriTemplate(AdminMcpAttachments::URI_PREFIX.'{id}');
    }

    public function shouldRegister(): bool
    {
        return AdminMcpAttachments::token()?->permits([AdminMcpToken::SENSITIVE]) === true;
    }

    public function handle(Request $request, AdminMcpAttachments $attachments): Response
    {
        $token = AdminMcpAttachments::token();
        $id = $request->get('id');

        try {
            $attachment = $attachments->read($request->uri());
        } catch (AuthorizationException | HttpExceptionInterface | ModelNotFoundException) {
            AdminMcpCall::record($token, 'attachment_read', 'not_found', Str::isUuid($id) ? $id : null);

            return Response::error('attachment_unavailable');
        }

        AdminMcpCall::record($token, 'attachment_read', 'ok', $id);
        $this->mimeType = $attachment['mime_type'];

        return Response::text($attachment['contents']);
    }
}
