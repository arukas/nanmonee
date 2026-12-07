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
        $request = $form::create('/mcp/admin', 'POST', $fields);
        $request->setContainer(app())->setRedirector(app('redirect'));
        $request->setUserResolver(request()->getUserResolver());
        if ($routeName !== null) {
            $route = (new Route('POST', 'mcp/admin', []))->name($routeName);
            $request->setRouteResolver(fn (): Route => $route);
        }
        app(TrimStrings::class)->handle($request, fn () => app(ConvertEmptyStringsToNull::class)->handle(
            $request,
            fn () => $request->validateResolved(),
        ));

        return $request->validated();
    }
}
