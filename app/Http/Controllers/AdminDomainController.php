<?php

namespace App\Http\Controllers;

use App\Concerns\AuthorizesAdministration;
use App\Concerns\PublishesRecipientDirectory;
use App\Models\Domain;
use App\Services\MailDomains;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminDomainController extends Controller
{
    use AuthorizesAdministration, PublishesRecipientDirectory;

    public function store(Request $request, MailDomains $domains): JsonResponse
    {
        $this->authorizeAdmin($request);
        $data = $request->validate(['name' => 'required|string|max:253']);
        $domain = $domains->add($request->user(), $data['name']);

        return response()->json(['id' => $domain->id, 'name' => $domain->name, 'domains' => $domains->all(),
            'message' => 'Domain added. Finish its Cloudflare and Resend setup before using it.', 'directory' => $this->publishDirectory()], 201);
    }

    public function destroy(Request $request, Domain $domain, MailDomains $domains): JsonResponse
    {
        $this->authorizeAdmin($request);
        $domains->remove($request->user(), $domain);

        return response()->json(['ok' => true, 'domains' => $domains->all(), 'message' => 'Domain removed.', 'directory' => $this->publishDirectory()]);
    }
}
