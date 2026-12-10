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

    // Whole origins like googleusercontent.com or vscode.dev host other tenants' callbacks, so only each app's own callback path is accepted.
    public const CALLBACKS = [
        '#\Ahttps://claude\.(ai|com)/api/mcp/auth_callback\z#',
        '#\Ahttps://chatgpt\.com/connector_platform_oauth_redirect\z#',
        '#\Ahttps://chatgpt\.com/connector/oauth/[A-Za-z0-9_-]{1,128}\z#',
        '#\Ahttps://oauth-redirect(-sandbox|-test)?\.googleusercontent\.com/[ra]/user_bound_[A-Za-z0-9_.-]{1,128}\z#',
        '#\Ahttps://(insiders\.)?vscode\.dev/redirect\z#',
        '#\Ahttps://www\.cursor\.com/agents/mcp/oauth/callback\z#',
        '#\Acursor://anysphere\.cursor-mcp/oauth/callback\z#',
    ];

    public const SCHEMES = ['cursor' => 'Cursor'];

    public const LOOPBACK = ['http://localhost', 'http://127.0.0.1'];

    private const RESERVED_SCHEMES = ['http', 'https', 'javascript', 'data', 'file', 'vbscript', 'blob', 'about', 'ftp', 'ws', 'wss'];

    /** @return list<string> */
    public static function redirectDomains(string $extra = ''): array
    {
        return array_values(array_unique([...array_keys(self::HOSTED), ...self::LOOPBACK, ...self::origins($extra)]));
    }

    /** @return list<string> */
    public static function customSchemes(string $extra = ''): array
    {
        $extra = array_filter(array_map('strtolower', self::list($extra)),
            fn (string $scheme): bool => preg_match('/\A[a-z][a-z0-9+.-]*\z/', $scheme) === 1 && ! in_array($scheme, self::RESERVED_SCHEMES, true));

        return array_values(array_unique([...array_keys(self::SCHEMES), ...$extra]));
    }

    /**
     * @param  list<string>  $extraOrigins
     * @param  list<string>  $extraSchemes
     */
    public static function allows(string $uri, array $extraOrigins, array $extraSchemes): bool
    {
        foreach (self::CALLBACKS as $pattern) {
            if (preg_match($pattern, $uri) === 1) {
                return true;
            }
        }
        $parts = parse_url($uri);
        if (! is_array($parts) || isset($parts['user']) || isset($parts['pass']) || empty($parts['scheme'])) {
            return false;
        }
        $scheme = strtolower($parts['scheme']);
        if ($scheme === 'http' && in_array(strtolower($parts['host'] ?? ''), ['localhost', '127.0.0.1'], true)) {
            return true;
        }
        if (in_array($scheme, $extraSchemes, true) && ! isset(self::SCHEMES[$scheme])) {
            return ! empty($parts['host']);
        }
        foreach ($extraOrigins as $origin) {
            if (str_starts_with($uri, rtrim($origin, '/').'/')) {
                return true;
            }
        }

        return false;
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
    public static function origins(string $values): array
    {
        return array_values(array_filter(self::list($values), fn (string $origin): bool => preg_match('#\Ahttps://[^/?\#@\s]+\z#i', rtrim($origin, '/')) === 1));
    }

    /** @return list<string> */
    private static function list(string $values): array
    {
        $values = array_map('trim', explode(',', $values));

        return array_values(array_filter($values, fn (string $value): bool => $value !== '' && $value !== '*'));
    }
}
