<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Services\McpApps;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class ConnectedAppsController extends Controller
{
    public function edit(Request $request, McpApps $apps): Response
    {
        return Inertia::render('settings/connected-apps', [
            'apps' => $apps->connected($request->user()),
            'server_url' => url('/mcp/mail'),
        ]);
    }

    public function update(Request $request, string $client, McpApps $apps): RedirectResponse
    {
        $data = $request->validate(['can_send' => 'required|boolean']);
        $confirmedAt = (int) $request->session()->get('auth.password_confirmed_at', 0);
        if ($data['can_send'] && time() - $confirmedAt > (int) config('auth.password_timeout', 10800)) {
            return to_route('connected-apps.edit');
        }
        $apps->setSend($request->user(), $client, $data['can_send']);
        Inertia::flash('toast', ['type' => 'success', 'message' => $data['can_send'] ? __('This app can now send email as you.') : __('This app can no longer send email.')]);

        return back();
    }

    public function destroy(Request $request, string $client, McpApps $apps): RedirectResponse
    {
        $apps->disconnect($request->user(), $client);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('App disconnected. It can no longer open your mail.')]);

        return back();
    }
}
