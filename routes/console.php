<?php

use App\Services\AutoSender;
use App\Services\ImportService;
use App\Services\SenderPhotos;
use Illuminate\Support\Facades\Artisan;

Artisan::command('webmail:sync', function () {
    $result = app(ImportService::class)->sync();
    $this->info(json_encode($result, JSON_THROW_ON_ERROR));
})->purpose('Import a bounded batch of durable ingress and reconcile stale dispatch status');

Artisan::command('webmail:send-due', function () {
    $result = [...app(AutoSender::class)->run(), 'sender_photos' => app(SenderPhotos::class)->prefetch()];
    if (array_sum($result) > 0) {
        $this->info(json_encode($result, JSON_THROW_ON_ERROR));
    }
})->purpose('Send due scheduled messages and vacation replies, and look up sender photos for new mail');
