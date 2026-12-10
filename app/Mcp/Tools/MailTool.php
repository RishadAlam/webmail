<?php

namespace App\Mcp\Tools;

use App\Models\Draft;
use App\Models\Mailbox;
use App\Models\Message;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Gate;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use Laravel\Passport\AccessToken;
use Symfony\Component\HttpFoundation\Response as HttpResponse;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

abstract class MailTool extends Tool
{
    public const NOT_FOUND = 'Not found, or not available to this account.';

    abstract protected function perform(Request $request, User $user): Response|ResponseFactory;

    // The package hides exception messages outside debug mode; WebMail's abort() messages are written for people and safe to show.
    public function handle(Request $request): Response|ResponseFactory
    {
        $user = $request->user();
        if (! $user instanceof User || ! $user->active) {
            return Response::error('This account cannot use WebMail now. Contact your administrator.');
        }
        try {
            return $this->perform($request, $user);
        } catch (ModelNotFoundException) {
            return Response::error(self::NOT_FOUND);
        } catch (AuthorizationException) {
            return Response::error('This account is not allowed to do that.');
        } catch (HttpExceptionInterface $error) {
            return Response::error($error->getMessage() !== '' ? $error->getMessage() : (HttpResponse::$statusTexts[$error->getStatusCode()] ?? 'The request failed.'));
        }
    }

    protected function mailbox(User $user, mixed $id, string $ability = 'view'): Mailbox
    {
        $mailbox = $user->mailboxes()->whereKey((int) $id)->first();
        if (! $mailbox || Gate::forUser($user)->denies($ability, $mailbox)) {
            throw new ModelNotFoundException;
        }

        return $mailbox;
    }

    protected function message(User $user, mixed $id): Message
    {
        $message = Message::whereKey((int) $id)->firstOrFail();
        $this->mailbox($user, $message->mailbox_id);

        return $message;
    }

    protected function draft(User $user, mixed $id): Draft
    {
        return Draft::whereKey((string) $id)->where('user_id', $user->id)->where('kind', 'message')->firstOrFail();
    }

    protected function clientId(User $user): ?string
    {
        $token = $user->token();

        return $token instanceof AccessToken && $token->oauth_client_id !== '' ? $token->oauth_client_id : null;
    }
}
