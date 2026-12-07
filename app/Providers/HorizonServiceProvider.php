<?php

namespace App\Providers;

use App\Http\Controllers\HorizonBatchController;
use App\Http\Controllers\HorizonRetryController;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Laravel\Horizon\Horizon;
use Laravel\Horizon\HorizonApplicationServiceProvider;
use Laravel\Horizon\Http\Controllers\BatchesController;
use Laravel\Horizon\Http\Controllers\RetryController;

class HorizonServiceProvider extends HorizonApplicationServiceProvider
{
    public function register(): void
    {
        parent::register();
        $this->app->bind(RetryController::class, HorizonRetryController::class);
        $this->app->bind(BatchesController::class, HorizonBatchController::class);
    }

    protected function authorization(): void
    {
        $this->gate();

        Horizon::auth(fn (Request $request): bool => Gate::allows('viewHorizon'));
    }

    protected function gate(): void
    {
        Gate::define('viewHorizon', fn (User $user): bool => $user->is_admin && $user->is_active);
    }
}
