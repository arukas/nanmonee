<?php

namespace App\Mcp;

use App\Http\Middleware\AuthenticateAdminMcp;
use App\Models\AdminMcpCall;
use App\Models\AdminMcpToken;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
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
        private readonly ?Closure $authorize = null,
        private readonly int|string|null $throttle = null,
        private readonly bool $external = false,
    ) {
        $this->name = $name;
        $this->description = $description;
    }

    /** @param class-string<Model> $class */
    public static function model(string $class, string $argument, string $ability): Closure
    {
        return function (Request $request) use ($class, $argument, $ability): Model {
            $input = $request->validate([$argument => ['required', 'integer:strict', 'min:1']]);
            $model = $class::findOrFail($input[$argument]);
            Gate::authorize($ability, $model);

            return $model;
        };
    }

    public function title(): string
    {
        return $this->name();
    }

    public function schema(JsonSchema $schema): array
    {
        $fields = $this->input === null ? [] : ($this->input)($schema);
        if ($this->writes()) {
            $fields['idempotency_key'] = $schema->string()->min(1)->max(128)->required()
                ->description('为这次写入生成唯一键。超时重试时用同一个键和相同参数。');
        }

        return $fields;
    }

    public function annotations(): array
    {
        return ['readOnlyHint' => ! $this->writes()];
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
        $target = (is_int($target) && $target > 0)
            || (is_string($target) && (Str::isUuid($target) || (strlen($target) <= 19 && ctype_digit($target))))
            ? (string) $target : null;

        try {
            $subject = $this->authorize === null ? null : ($this->authorize)($request);
            if ($this->throttle !== null) {
                app(ThrottleRequests::class)->handle(request(), fn () => response()->noContent(), $this->throttle);
            }
            $action = fn (string $callId): array => ($this->action)($request, $subject, $callId);
            if ($this->writes()) {
                $key = $request->validate(['idempotency_key' => ['required', 'string', 'max:128']])['idempotency_key'];
                $call = app(AdminMcpCalls::class)->write(
                    $token,
                    $this->name(),
                    $target,
                    $key,
                    $request->all(),
                    function (string $id) use ($action): array {
                        try {
                            return ['ok', $this->external ? $action($id) : DB::transaction(fn (): array => $action($id))];
                        } catch (ValidationException | AuthorizationException | ModelNotFoundException | HttpExceptionInterface | AdminMcpOperationException $exception) {
                            return $this->failure($exception);
                        } catch (Throwable $exception) {
                            if (! $this->external) {
                                throw $exception;
                            }
                            $this->failure($exception);

                            return ['unknown', []];
                        }
                    },
                    external: $this->external,
                );

                return $this->respond($call, $call->result ?? []);
            }

            $id = (string) Str::uuid7();
            $data = $action($id);

            return $this->respond(AdminMcpCall::record($token, $this->name(), 'ok', $target, $id), $data);
        } catch (Throwable $exception) {
            [$code, $data] = $this->failure($exception);

            return $this->respond(AdminMcpCall::record($token, $this->name(), $code, $target), $data);
        }
    }

    private function writes(): bool
    {
        return in_array(AdminMcpToken::MANAGE, $this->scopes, true);
    }

    private function failure(Throwable $exception): array
    {
        if ($exception instanceof AdminMcpOperationException) {
            return [$exception->resultCode, $exception->details];
        }

        if ($exception instanceof ValidationException) {
            $fields = array_map(fn (string $key): string => Str::before($key, '.'), array_keys($exception->errors()));

            return ['validation_failed', ['fields' => array_values(array_intersect(array_keys($this->schema(new JsonSchemaTypeFactory())), $fields))]];
        }

        if ($exception instanceof AuthorizationException) {
            return ['forbidden', []];
        }

        if ($exception instanceof ModelNotFoundException) {
            return ['not_found', []];
        }

        if ($exception instanceof HttpExceptionInterface) {
            $code = match ($exception->getStatusCode()) {
                403 => 'forbidden',
                404 => 'not_found',
                409 => 'conflict',
                422 => 'validation_failed',
                429 => 'rate_limited',
                503 => 'not_ready',
                default => 'failed',
            };

            $retryAfter = $exception->getHeaders()['Retry-After'] ?? null;
            $data = $code === 'rate_limited' && is_numeric($retryAfter) ? ['retry_after_seconds' => (int) $retryAfter] : [];

            return [$code, $data];
        }

        Log::error('Admin MCP tool failed', ['tool' => $this->name(), 'exception_type' => $exception::class]);

        return ['failed', []];
    }

    private function respond(AdminMcpCall $call, array $data): ResponseFactory
    {
        $result = ['call_id' => $call->id, ...$data];

        return $call->result_code === 'ok'
            ? Response::structured($result)
            : (new ResponseFactory(Response::error($call->result_code)))->withStructuredContent([...$result, 'code' => $call->result_code]);
    }

    private function token(): ?AdminMcpToken
    {
        return request()->attributes->get(AuthenticateAdminMcp::TOKEN_ATTRIBUTE);
    }
}
