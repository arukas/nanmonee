<?php

namespace App\Http\Controllers;

use App\Services\HorizonRetries;
use Laravel\Horizon\Http\Controllers\RetryController;

class HorizonRetryController extends RetryController
{
    public function store($id): void
    {
        app(HorizonRetries::class)->job(request()->user(), $id);
    }
}
