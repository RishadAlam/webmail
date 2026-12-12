<?php

return [
    'strict_free' => true,
    // The receiver whose Received line must come first, and the authserv-id of its DMARC result; its block follows that line.
    'trusted_receivers' => ['cloudflare-email.net'],
    'trusted_authserv_ids' => ['mx.cloudflare.net'],
    'sender_photos' => (bool) env('WEBMAIL_SENDER_PHOTOS', true),
    'provider' => env('WEBMAIL_PROVIDER', 'mock'),
    'mock_outcome' => env('WEBMAIL_MOCK_OUTCOME', 'accepted'),
    'max_mime_bytes' => 262144,
    'mailbox_bytes' => 26214400,
    'database_stop_bytes' => min(786432000, (int) env('WEBMAIL_DATABASE_STOP_BYTES', 786432000)),
    'organization_bytes' => 367001600,
    'daily_limit' => min(100, (int) env('WEBMAIL_DAILY_LIMIT', 100)),
    'monthly_limit' => min(3000, (int) env('WEBMAIL_MONTHLY_LIMIT', 3000)),
    'usage_ttl' => 300,
    'resend_key' => env('RESEND_SENDING_KEY'),
    'resend_management_key' => env('RESEND_MANAGEMENT_KEY'),
    'cloudflare_token' => env('CLOUDFLARE_API_TOKEN'),
    'worker_url' => env('INGRESS_WORKER_URL'),
    'worker_secret' => env('INGRESS_SECRET'),
    'sending_enabled' => (bool) env('EXTERNAL_SENDING_ENABLED', false),
    'domain' => env('MAIL_DOMAIN', 'webmail.test'),
    'mcp_enabled' => (bool) env('WEBMAIL_MCP_ENABLED', false),
    'backup_keep' => (int) env('WEBMAIL_BACKUP_KEEP', 14),
    'backup_max_bytes' => (int) env('WEBMAIL_BACKUP_MAX_BYTES', 1073741824),
    'mysqldump' => env('WEBMAIL_MYSQLDUMP', 'mysqldump'),
];
