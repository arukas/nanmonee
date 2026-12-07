<?php

namespace App\Mcp;

use Illuminate\Foundation\Http\FormRequest;

class FormRequestValidator
{
    /** @param class-string<FormRequest> $form */
    public static function validate(string $form, array $fields): array
    {
        $request = $form::create('/mcp/admin', 'POST', $fields);
        $request->setContainer(app())->setRedirector(app('redirect'));
        $request->setUserResolver(request()->getUserResolver());
        $request->validateResolved();

        return $request->validated();
    }
}
