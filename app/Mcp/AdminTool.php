<?php

namespace App\Mcp;

use App\Http\Middleware\AuthenticateAdminMcp;
use App\Models\AdminMcpCall;
use App\Models\AdminMcpToken;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class AdminTool extends Tool
{
    public function __construct(
        string $name,
        string $description,
        private readonly Closure $action,
        private readonly ?Closure $input = null,
        private readonly array $scopes = [],
        private readonly ?string $targetArgument = null,
    ) {
        $this->name = $name;
        $this->description = $description;
    }

    public function title(): string
    {
        return $this->name();
    }

    public function schema(JsonSchema $schema): array
    {
        return $this->input === null ? [] : ($this->input)($schema);
    }

    public function annotations(): array
    {
        return ['readOnlyHint' => ! in_array(AdminMcpToken::MANAGE, $this->scopes, true)];
    }

    public function shouldRegister(): bool
    {
        return $this->token()?->permits($this->scopes) === true;
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $token = $this->token();
        if (! $token?->permits($this->scopes)) {
            return Response::error('forbidden');
        }

        $target = $this->targetArgument === null ? null : $request->get($this->targetArgument);
        $target = is_int($target) && $target > 0 ? (string) $target : null;
        $code = 'ok';
        $data = [];
        try {
            $data = ($this->action)($request);
        } catch (ValidationException) {
            $code = 'validation_failed';
        } catch (AuthorizationException) {
            $code = 'forbidden';
        } catch (ModelNotFoundException) {
            $code = 'not_found';
        } catch (HttpExceptionInterface $exception) {
            $code = match ($exception->getStatusCode()) {
                403 => 'forbidden',
                404 => 'not_found',
                409 => 'conflict',
                422 => 'validation_failed',
                429 => 'rate_limited',
                503 => 'not_ready',
                default => 'failed',
            };
        } catch (Throwable $exception) {
            $code = 'failed';
            Log::error('Admin MCP tool failed', ['tool' => $this->name(), 'exception_type' => $exception::class]);
        }

        $call = AdminMcpCall::record($token, $this->name(), $code, $target);
        $result = ['call_id' => $call->id, ...$data];

        return $code === 'ok'
            ? Response::structured($result)
            : (new ResponseFactory(Response::error($code)))->withStructuredContent([...$result, 'code' => $code]);
    }

    private function token(): ?AdminMcpToken
    {
        return request()->attributes->get(AuthenticateAdminMcp::TOKEN_ATTRIBUTE);
    }
}
