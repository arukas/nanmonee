<?php

namespace App\Http\Controllers;

use App\Services\HorizonRetries;
use Laravel\Horizon\Http\Controllers\BatchesController;

class HorizonBatchController extends BatchesController
{
    public function retry($id): void
    {
        app(HorizonRetries::class)->batch(request()->user(), $id);
    }
}
