<?php

namespace App\Actions\Auth;

use App\Services\SignedInAccounts;
use Illuminate\Http\Request;

class RememberSignedInAccount
{
    public function handle(Request $request, callable $next): mixed
    {
        if ($request->user()) {
            app(SignedInAccounts::class)->remember($request->user());
        }

        return $next($request);
    }
}
