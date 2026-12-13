<?php

namespace App\Modules\Mcp\Support;

use Illuminate\Http\Request;

/**
 * The public base address used in OAuth metadata and the MCP resource URL.
 *
 * MCP_BASE_URL wins when set. Otherwise the address is taken from the request host, always
 * https outside local/testing (the site sits behind Hostinger's CDN, which may hand PHP plain http).
 */
class McpUrls
{
    public static function base(Request $request): string
    {
        $configured = (string) config('services.mcp.base_url', '');
        if ($configured !== '') {
            return rtrim($configured, '/');
        }

        return app()->environment(['local', 'testing'])
            ? rtrim($request->getSchemeAndHttpHost(), '/')
            : 'https://'.$request->getHttpHost();
    }
}
