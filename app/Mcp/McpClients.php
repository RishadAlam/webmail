<?php

namespace App\Mcp;

final class McpClients
{
    // Origins each client's OAuth callback uses, from the vendors' MCP connector docs (see docs/MCP.md).
    public const HOSTED = [
        'https://claude.ai' => 'Claude',
        'https://claude.com' => 'Claude',
        'https://chatgpt.com' => 'ChatGPT',
        'https://oauth-redirect.googleusercontent.com' => 'Gemini',
        'https://oauth-redirect-sandbox.googleusercontent.com' => 'Gemini',
        'https://oauth-redirect-test.googleusercontent.com' => 'Gemini',
        'https://vscode.dev' => 'VS Code',
        'https://insiders.vscode.dev' => 'VS Code',
        'https://www.cursor.com' => 'Cursor',
    ];

    public const SCHEMES = ['cursor' => 'Cursor'];

    public const LOOPBACK = ['http://localhost', 'http://127.0.0.1'];

    /** @return list<string> */
    public static function redirectDomains(string $extra = ''): array
    {
        return array_values(array_unique([...array_keys(self::HOSTED), ...self::LOOPBACK, ...self::list($extra)]));
    }

    /** @return list<string> */
    public static function customSchemes(string $extra = ''): array
    {
        return array_values(array_unique([...array_keys(self::SCHEMES), ...array_map('strtolower', self::list($extra))]));
    }

    /** Where an authorization code goes, named by WebMail rather than by the app's self-chosen name. */
    public static function destination(?string $uri): ?string
    {
        $parts = $uri !== null ? parse_url($uri) : false;
        if (! is_array($parts) || empty($parts['scheme'])) {
            return null;
        }
        $scheme = strtolower($parts['scheme']);
        $host = strtolower($parts['host'] ?? '');
        if (! in_array($scheme, ['http', 'https'], true)) {
            return isset(self::SCHEMES[$scheme]) ? self::SCHEMES[$scheme].' on this computer' : 'an app on this computer ('.$scheme.':)';
        }
        if ($scheme === 'http' && in_array($host, ['localhost', '127.0.0.1', '[::1]'], true)) {
            return 'an app on this computer';
        }
        $product = self::HOSTED[$scheme.'://'.$host] ?? null;

        return $product !== null ? $product.' ('.$host.')' : $host;
    }

    /** @return list<string> */
    private static function list(string $values): array
    {
        $values = array_map('trim', explode(',', $values));

        return array_values(array_filter($values, fn (string $value): bool => $value !== '' && $value !== '*'));
    }
}
