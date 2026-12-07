<?php

use App\Http\Middleware\AuthenticateAdminMcp;
use App\Mcp\AdminServer;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;

Route::middleware(AuthenticateAdminMcp::class)->group(function (): void {
    Mcp::web('/mcp/admin', AdminServer::class)->name('mcp.admin');
});
