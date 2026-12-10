<?php

use App\Http\Middleware\ActiveUser;
use App\Http\Middleware\EnsureMcpTokenIsCurrent;
use App\Http\Middleware\PrivateResponse;
use App\Http\Middleware\ValidateMcpRedirectUris;
use App\Mcp\Servers\MailServer;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;
use Laravel\Passport\Http\Middleware\CheckToken;

if (! config('webmail.mcp_enabled')) {
    return;
}

Route::middleware(['throttle:mcp-oauth', ValidateMcpRedirectUris::class])->group(fn () => Mcp::oauthRoutes());

Mcp::web('/mcp/mail', MailServer::class)
    ->middleware([PrivateResponse::class, 'throttle:mcp-ip', 'auth:api', CheckToken::using('mcp:use'), EnsureMcpTokenIsCurrent::class, ActiveUser::class, 'throttle:mcp']);
