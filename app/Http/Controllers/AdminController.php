<?php

namespace App\Http\Controllers;

use App\Concerns\AuthorizesAdministration;
use App\Concerns\PublishesRecipientDirectory;
use App\Models\Address;
use App\Models\Domain;
use App\Models\Mailbox;
use App\Models\SendIntent;
use App\Models\User;
use App\Services\AdminMailboxes;
use App\Services\ConnectionConfiguration;
use App\Services\ImportIncidents;
use App\Services\MailDomains;
use App\Services\McpApps;
use App\Services\RecipientDirectory;
use App\Services\UsageService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;

class AdminController extends Controller
{
    use AuthorizesAdministration, PublishesRecipientDirectory;

    public function index(Request $request, UsageService $usage, RecipientDirectory $directory, AdminMailboxes $administration): mixed
    {
        $this->authorizeAdmin($request);

        return Inertia::render('admin', ['people' => User::select(['id', 'name', 'email', 'role', 'active', 'two_factor_confirmed_at', 'recovery_email_verified_at'])->get(),
            'mailboxes' => Mailbox::with(['users' => fn ($query) => $query->select(['users.id', 'name', 'email', 'role', 'active'])])->get()
                ->map(fn (Mailbox $box) => [
                    ...$box->only(['id', 'name', 'email', 'quota_bytes', 'used_bytes']),
                    'members' => $box->users->map(fn (User $user) => [
                        ...$user->only(['id', 'name', 'email', 'role', 'active']),
                        'can_send' => (bool) $user->getRelation('pivot')->getAttribute('can_send'),
                    ])->values()->all(),
                ]),
            'addresses' => Address::all(), 'meters' => $usage->meters(),
            'directory' => $directory->status(), 'limits' => $administration->limits(),
            'deliveries' => SendIntent::select(['id', 'status', 'recipients', 'last_error', 'created_at'])->latest()->limit(30)->get(),
            'importIncidents' => app(ImportIncidents::class)->summary(),
            'audits' => DB::table('audit_events')->latest('id')->limit(30)->get(), 'simulation' => config('webmail.provider') === 'mock',
            'setup' => [
                'domain' => app(MailDomains::class)->primary(),
                'domains' => $this->domainStatus(),
                'receiving' => app(ConnectionConfiguration::class)->value('worker_url') !== null && app(ConnectionConfiguration::class)->value('worker_secret') !== null,
                'sending_key' => app(ConnectionConfiguration::class)->value('resend_key') !== null,
                'sending_enabled' => (bool) config('webmail.sending_enabled'),
                'organization_bytes' => (int) config('webmail.organization_bytes'),
            ],
            'returnMailbox' => $request->user()->mailboxes()->first()?->id]);
    }

    /** @return list<array{id:int|null, name:string, primary:bool, addresses:int, cloudflare:string, resend:string}> */
    private function domainStatus(): array
    {
        $domains = app(MailDomains::class);
        $ids = Domain::pluck('id', 'name');
        $counts = $domains->addressCounts();
        $checks = app(ConnectionConfiguration::class)->domainChecks();

        return array_map(fn (string $name) => [
            'id' => $name === $domains->primary() ? null : ($ids[$name] ?? null), 'name' => $name, 'primary' => $name === $domains->primary(),
            'addresses' => $counts[$name] ?? 0, 'cloudflare' => $checks[$name]['cloudflare'] ?? 'unknown', 'resend' => $checks[$name]['resend'] ?? 'unknown',
        ], $domains->all());
    }

    public function createUser(Request $request, AdminMailboxes $administration): mixed
    {
        $this->authorizeAdmin($request);
        $data = $request->validate(['name' => 'required|string|max:80', 'address' => ['required', 'regex:/^[a-z0-9][a-z0-9._-]{0,63}$/'], 'domain' => 'nullable|string|max:253', 'password' => ['required', 'string', Password::default()]]);
        $administration->createMember($request->user(), $data);

        return response()->json(['message' => 'Person added. They can sign in now.', 'directory' => $this->publishDirectory()], 201);
    }

    public function toggleUser(Request $request, User $user): mixed
    {
        $this->authorizeAdmin($request);
        $data = $request->validate(['active' => 'required|boolean']);
        abort_if($user->id === $request->user()->id || $user->role !== 'member', 422, 'Owner and administrator access cannot be suspended here.');
        DB::transaction(function () use ($user, $data, $request) {
            DB::table('quota_lock')->where('id', 1)->lockForUpdate()->first();
            $user = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            abort_if($user->id === $request->user()->id || $user->role !== 'member', 422, 'Owner and administrator access cannot be suspended here.');
            $user->forceFill(['active' => $data['active']]);
            if (! $data['active']) {
                $user->setRememberToken(Str::random(60));
                app(McpApps::class)->revokeAll($user->id);
            }
            $user->save();
            DB::connection(config('session.connection'))->table(config('session.table'))->where('user_id', $user->id)->delete();
            foreach ($user->mailboxes as $box) {
                app(AdminMailboxes::class)->refreshRecipients($box);
            }
            DB::table('audit_events')->insert(['user_id' => $request->user()->id, 'action' => $data['active'] ? 'user.reinstated' : 'user.suspended', 'target' => (string) $user->id, 'created_at' => now(), 'updated_at' => now()]);
        });

        return response()->json(['ok' => true, 'directory' => $this->publishDirectory()]);
    }

    public function syncDirectory(Request $request, RecipientDirectory $directory): mixed
    {
        $this->authorizeAdmin($request);
        $status = $directory->sync();

        return response()->json($status, $status['status'] === 'failed' ? 503 : 200);
    }

    public function revokeSessions(Request $request, User $user, AdminMailboxes $administration): mixed
    {
        $this->authorizeAdmin($request);
        $administration->revokeSessions($request->user(), $user);

        return response()->json(['ok' => true, 'message' => 'Member sessions and remembered sign-ins revoked.']);
    }

    public function resetPassword(Request $request, User $user, AdminMailboxes $administration): mixed
    {
        $this->authorizeAdmin($request);
        $data = $request->validate([
            'current_password' => 'required|string|current_password',
            'password' => ['required', 'string', Password::default(), 'confirmed'],
        ]);
        $administration->revokeSessions($request->user(), $user, $data['password']);

        return response()->json(['ok' => true, 'message' => 'Member password reset and sessions revoked. Existing mail and two-factor authentication are retained.']);
    }

    public function recoveryEmail(Request $request, User $user, AdminMailboxes $administration): mixed
    {
        $this->authorizeAdmin($request);
        $email = $request->validate(['current_password' => 'required|string|current_password', 'email' => 'nullable|email:rfc|max:254'])['email'] ?? null;
        $email = $email === null ? null : mb_strtolower(trim($email));
        abort_if($email !== null && app(MailDomains::class)->ownsAddress($email), 422, 'Use an address outside WebMail, such as their Gmail.');
        $administration->recoveryEmail($request->user(), $user, $email);

        return response()->json(['ok' => true, 'message' => $email === null ? 'Recovery email removed.' : 'Recovery email saved. They can now reset a forgotten password.']);
    }
}
