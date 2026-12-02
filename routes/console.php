<?php

use App\Services\AutoSender;
use App\Services\ImportService;
use Illuminate\Support\Facades\Artisan;

Artisan::command('webmail:sync', function () {
    $result = app(ImportService::class)->sync();
    app(AutoSender::class)->runQuietly();
    $this->info(json_encode($result, JSON_THROW_ON_ERROR));
})->purpose('Import a bounded batch of durable ingress and reconcile stale dispatch status');

Artisan::command('webmail:send-due', function () {
    $result = app(AutoSender::class)->run();
    if (array_sum($result) > 0) {
        $this->info(json_encode($result, JSON_THROW_ON_ERROR));
    }
})->purpose('Send due scheduled messages and pending vacation replies');
