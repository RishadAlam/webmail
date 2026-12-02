<?php

namespace App\Http\Controllers;

use App\Models\Mailbox;
use App\Models\Message;
use App\Services\SenderPhotos;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

class SenderPhotoController extends Controller
{
    public function show(Message $message, SenderPhotos $photos): Response
    {
        Gate::authorize('view', Mailbox::findOrFail($message->mailbox_id));
        $photo = $photos->forMessage($message);
        // Misses are cached by the browser too, so a list of initials does not re-ask on every visit.
        $headers = ['Cache-Control' => 'private, max-age='.($photo ? 86400 : 21600), 'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; sandbox"];

        return $photo
            ? response($photo['data'], 200, [...$headers, 'Content-Type' => $photo['mime'], 'Content-Disposition' => 'inline; filename="sender"'])
            : response('', 404, $headers);
    }
}
