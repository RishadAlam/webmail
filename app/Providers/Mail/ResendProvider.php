<?php

namespace App\Providers\Mail;

use App\Services\ConnectionConfiguration;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

class ResendProvider implements OutboundMailProvider, UsageProvider
{
    /**  @param array<string, mixed> $payload
     * @return array<array-key, mixed> */
    public function send(array $payload, string $idempotencyKey): array
    {
        $key = app(ConnectionConfiguration::class)->value('resend_key');
        if (! config('webmail.sending_enabled') || ! $key) {
            return ['status' => 'failed', 'id' => null, 'error' => 'External sending is disabled. Ask the owner to complete provider verification.'];
        }
        try {
            $response = Http::withToken($key)->acceptJson()->timeout(15)->withoutRedirecting()
                ->withHeaders(['Idempotency-Key' => $idempotencyKey])->post('https://api.resend.com/emails', $payload);
            if ($response->successful() && is_string($response->json('id'))) {
                return ['status' => 'accepted', 'id' => $response->json('id'), 'error' => null];
            }
            $uncertain = $response->serverError() || $response->successful() || $response->status() === 409;

            return ['status' => $uncertain ? 'uncertain' : 'failed', 'id' => null,
                'error' => $uncertain ? 'Provider result is uncertain. Reconcile before another send.' : 'Provider rejected the request (HTTP '.$response->status().'). Draft retained.'];
        } catch (ConnectionException) {
            return ['status' => 'uncertain', 'id' => null, 'error' => 'Provider connection timed out. Delivery may have occurred; do not resend.'];
        }
    }

    /**  @return array<array-key, mixed> */
    public function usage(?string $managementKey = null): array
    {
        $key = $managementKey ?? app(ConnectionConfiguration::class)->value('resend_management_key');
        if (! $key) {
            throw new \RuntimeException('A full-access Resend management key is required for usage.');
        }
        $response = Http::withToken($key)->acceptJson()->timeout(10)->withoutRedirecting()->get('https://api.resend.com/usage');
        if (! $response->successful()) {
            throw new \RuntimeException('Usage unavailable (HTTP '.$response->status().').');
        }
        $data = $response->json('emails');
        foreach (['daily', 'monthly'] as $window) {
            if (! is_numeric($data[$window]['used'] ?? null) || ! is_numeric($data[$window]['limit'] ?? null) || empty($data[$window]['resets_at'])) {
                throw new \RuntimeException('Provider usage response is incomplete.');
            }
        }

        return $data;
    }

    /**
     * Read-only: the verification status Resend reports for the account's domains (first 100).
     *
     * @return array{statuses: array<string, string>, complete: bool}
     */
    public function domains(string $managementKey): array
    {
        $response = Http::withToken($managementKey)->acceptJson()->timeout(10)->withoutRedirecting()->get('https://api.resend.com/domains', ['limit' => 100]);
        $rows = $response->json('data');
        if (! $response->successful() || ! is_array($rows)) {
            throw new \RuntimeException('Domains unavailable (HTTP '.$response->status().').');
        }
        $statuses = [];
        foreach ($rows as $row) {
            if (is_array($row) && is_string($row['name'] ?? null) && is_string($row['status'] ?? null)
                && preg_match('/^[a-z_]{1,40}$/D', $row['status']) === 1) {
                $statuses[strtolower($row['name'])] = $row['status'];
            }
        }

        return ['statuses' => $statuses, 'complete' => $response->json('has_more') !== true];
    }
}
