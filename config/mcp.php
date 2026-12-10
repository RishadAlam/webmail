<?php

use App\Mcp\McpClients;

return [

    /*
    |--------------------------------------------------------------------------
    | Redirect Domains
    |--------------------------------------------------------------------------
    |
    | Origins that dynamically registered OAuth clients may use for redirect
    | URIs: the hosted AI apps in App\Mcp\McpClients, loopback on any port
    | for desktop and command-line clients, and any origins listed in
    | WEBMAIL_MCP_REDIRECT_DOMAINS. "*" is ignored: any site could then
    | register a look-alike app and ask a user to approve it.
    |
    */

    'redirect_domains' => McpClients::redirectDomains((string) env('WEBMAIL_MCP_REDIRECT_DOMAINS', '')),

    /*
    |--------------------------------------------------------------------------
    | Allowed Custom Schemes
    |--------------------------------------------------------------------------
    |
    | Private-use URI schemes (RFC 8252) accepted as redirect URIs: Cursor's
    | cursor:// deeplink plus any listed in WEBMAIL_MCP_CUSTOM_SCHEMES. Any
    | program on the person's computer can claim a scheme, so add only the
    | schemes of apps people here actually use.
    |
    */

    'custom_schemes' => McpClients::customSchemes((string) env('WEBMAIL_MCP_CUSTOM_SCHEMES', '')),

    // WebMail's own registration check (App\Http\Middleware\ValidateMcpRedirectUris) also allows these.
    'extra_redirect_origins' => McpClients::origins((string) env('WEBMAIL_MCP_REDIRECT_DOMAINS', '')),
    'extra_custom_schemes' => array_values(array_diff(McpClients::customSchemes((string) env('WEBMAIL_MCP_CUSTOM_SCHEMES', '')), array_keys(McpClients::SCHEMES))),

    /*
    |--------------------------------------------------------------------------
    | Authorization Server
    |--------------------------------------------------------------------------
    |
    | The OAuth issuer identifier per RFC 8414. When null it is url('/').
    |
    */

    'authorization_server' => null,

    'tool_search' => [
        'max_tool_calls' => 10,
        'max_output_bytes' => 65_536,
    ],

    'clients' => [],

];
