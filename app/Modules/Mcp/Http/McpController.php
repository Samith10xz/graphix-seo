<?php

namespace App\Modules\Mcp\Http;

use App\Http\Controllers\Controller;
use App\Modules\Mcp\McpTools;
use App\Modules\Mcp\Models\McpToken;
use App\Modules\Mcp\ToolError;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Model Context Protocol endpoint (Streamable HTTP transport, stateless, JSON responses).
 * Claude adds it as a custom connector at https://<site>/api/mcp/<secret>.
 */
class McpController extends Controller
{
    public const PROTOCOL_VERSIONS = ['2025-11-25', '2025-06-18', '2025-03-26', '2024-11-05'];

    private const PARSE_ERROR = -32700;
    private const INVALID_REQUEST = -32600;
    private const METHOD_NOT_FOUND = -32601;
    private const INVALID_PARAMS = -32602;
    private const INTERNAL_ERROR = -32603;

    public function __construct(private McpTools $tools) {}

    public function handle(Request $request, string $secret): JsonResponse|Response
    {
        $token = McpToken::findBySecret($secret);
        if (! $token || ! $token->user) {
            return response()->json(['error' => 'This connector link is not valid. Create a new one in Graphix SEO → Claude connector.'], 401);
        }

        // Only GET / DELETE reach here otherwise: no server-initiated stream and no sessions.
        if (! $request->isMethod('post')) {
            return response('', 405, ['Allow' => 'POST']);
        }

        $body = json_decode($request->getContent(), true);
        if (! is_array($body)) {
            return response()->json($this->error(null, self::PARSE_ERROR, 'Parse error'), 400);
        }

        if ($token->last_used_at === null || $token->last_used_at->lt(now()->subMinutes(5))) {
            $token->forceFill(['last_used_at' => now()])->saveQuietly();
        }

        // A batch (older protocol versions) or a single message.
        if (array_is_list($body)) {
            $out = array_values(array_filter(array_map(fn ($m) => $this->message($token, $m), $body)));

            return $out ? response()->json($out) : response('', 202);
        }

        $out = $this->message($token, $body);

        return $out ? response()->json($out) : response('', 202);
    }

    /** One JSON-RPC message. Null for notifications and responses (nothing to send back). */
    private function message(McpToken $token, mixed $msg): ?array
    {
        if (! is_array($msg) || ($msg['jsonrpc'] ?? null) !== '2.0') {
            return $this->error($msg['id'] ?? null, self::INVALID_REQUEST, 'Invalid Request');
        }
        if (! isset($msg['method'])) {
            return null; // a response to something we never send
        }

        $isNotification = ! array_key_exists('id', $msg);
        $id = $msg['id'] ?? null;
        $params = is_array($msg['params'] ?? null) ? $msg['params'] : [];

        try {
            $result = match ($msg['method']) {
                'initialize' => $this->initialize($params),
                'ping' => new \stdClass,
                'tools/list' => ['tools' => $this->tools->definitions()],
                'tools/call' => $this->callTool($token, $params),
                'resources/list' => ['resources' => []],
                'resources/templates/list' => ['resourceTemplates' => []],
                'prompts/list' => ['prompts' => []],
                default => str_starts_with((string) $msg['method'], 'notifications/') ? null : false,
            };
        } catch (Throwable $e) {
            Log::error('MCP request failed', ['method' => $msg['method'], 'error' => $e->getMessage()]);

            return $isNotification ? null : $this->error($id, self::INTERNAL_ERROR, 'Internal error');
        }

        if ($isNotification) {
            return null;
        }
        if ($result === false || $result === null) {
            return $this->error($id, self::METHOD_NOT_FOUND, 'Method not found: '.$msg['method']);
        }
        if (is_array($result) && isset($result['__error'])) {
            return $this->error($id, $result['__error'], $result['message']);
        }

        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
    }

    private function initialize(array $params): array
    {
        $asked = (string) ($params['protocolVersion'] ?? '');

        return [
            'protocolVersion' => in_array($asked, self::PROTOCOL_VERSIONS, true) ? $asked : self::PROTOCOL_VERSIONS[0],
            'capabilities' => ['tools' => ['listChanged' => false]],
            'serverInfo' => ['name' => 'graphix-seo', 'title' => 'Graphix SEO', 'version' => '1.0.0'],
            'instructions' => 'Graphix SEO is Graphix Design Agency\'s site audit and keyword placement tool. '
                .'Start with list_projects. Crawls run in the background on Hostinger, so after create_project or '
                .'start_crawl check get_crawl_status rather than waiting. Reports use the latest finished crawl.',
        ];
    }

    private function callTool(McpToken $token, array $params): array
    {
        $name = $params['name'] ?? null;
        $args = $params['arguments'] ?? [];
        if (! is_string($name) || ! is_array($args)) {
            return ['__error' => self::INVALID_PARAMS, 'message' => 'tools/call needs a tool name and an arguments object.'];
        }
        if (! in_array($name, array_column($this->tools->definitions(), 'name'), true)) {
            return ['__error' => self::INVALID_PARAMS, 'message' => "Unknown tool: {$name}"];
        }

        try {
            $data = $this->tools->call($token->user, $name, $args);
        } catch (ToolError $e) {
            return ['content' => [['type' => 'text', 'text' => $e->getMessage()]], 'isError' => true];
        }

        return [
            'content' => [['type' => 'text', 'text' => json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)]],
            'structuredContent' => $data,
            'isError' => false,
        ];
    }

    private function error(mixed $id, int $code, string $message): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]];
    }
}
