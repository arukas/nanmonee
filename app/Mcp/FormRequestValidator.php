<?php

namespace App\Mcp;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull;
use Illuminate\Foundation\Http\Middleware\TrimStrings;
use Illuminate\Routing\Route;

class FormRequestValidator
{
    /** @param class-string<FormRequest> $form */
    public static function validate(string $form, array $fields, ?string $routeName = null): array
    {
        return self::resolve($form, $fields, $routeName)->validated();
    }

    /**
     * @template T of FormRequest
     * @param class-string<T> $form
     * @return T
     */
    public static function resolve(string $form, array $fields, ?string $routeName = null, array $models = [], array $files = []): FormRequest
    {
        $request = $form::create('/mcp/admin', 'POST', $fields, [], $files);
        $request->setContainer(app())->setRedirector(app('redirect'));
        $request->setUserResolver(request()->getUserResolver());
        if ($routeName !== null || $models !== []) {
            $route = (new Route('POST', 'mcp/admin', []))->bind($request);
            if ($routeName !== null) {
                $route->name($routeName);
            }
            foreach ($models as $parameter => $model) {
                $route->setParameter($parameter, $model);
            }
            $request->setRouteResolver(fn (): Route => $route);
        }
        app(TrimStrings::class)->handle($request, fn () => app(ConvertEmptyStringsToNull::class)->handle(
            $request,
            fn () => $request->validateResolved(),
        ));

        return $request;
    }
}
