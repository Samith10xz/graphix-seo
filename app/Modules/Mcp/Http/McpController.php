<?php

namespace App\Modules\Mcp\Http;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Mcp\Tools\SeoTools;
use App\Modules\Mcp\Tools\ToolError;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * MCP server over Streamable HTTP (stateless, JSON responses, no server-sent events).
 * One JSON-RPC message per POST; batches are answered too for older clients.
 */
class McpController extends Controller
{
    public const PROTOCOL_VERSIONS = ['2025-11-25', '2025-06-18', '2025-03-26', '2024-11-05'];

    public const SERVER_INSTRUCTIONS = 'Graphix SEO: site audits, crawl reports, issues and keyword placement for the user\'s client websites. '
        .'Start with list_projects, then get_project_report. To fix problems: list_issues, then get_issue for the fix steps and the affected pages '
        .'(their current titles, descriptions and H1s), make the changes on the website itself (e.g. with a WordPress connector), '
        .'then start_crawl and check crawl_status to confirm. get_page shows everything found on one page.';

    public function __construct(private SeoTools $tools) {}

    public function handle(Request $request): JsonResponse|Response
    {
        $payload = json_decode($request->getContent(), true);
        if (! is_array($payload)) {
            return $this->rpcError(null, -32700, 'Parse error: send one JSON-RPC message as the request body.');
        }

        $user = $request->user();
        $isBatch = array_is_list($payload) && $payload !== [];
        $messages = $isBatch ? $payload : [$payload];

        $responses = [];
        foreach ($messages as $message) {
            $response = is_array($message) ? $this->dispatch($user, $message) : $this->errorBody(null, -32600, 'Invalid request');
            if ($response !== null) {
                $responses[] = $response;
            }
        }

        if ($responses === []) { // only notifications or responses
            return response('', 202);
        }

        return response()->json($isBatch ? $responses : $responses[0], 200, [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /** Streamable HTTP lets clients open a GET stream; this server does not offer one. */
    public function stream(): Response
    {
        return response('', 405, ['Allow' => 'POST']);
    }

    /** Stateless server: nothing to end. */
    public function end(): Response
    {
        return response('', 405, ['Allow' => 'POST']);
    }

    private function dispatch(User $user, array $message): ?array
    {
        $id = $message['id'] ?? null;
        $method = $message['method'] ?? null;
        $isNotification = ! array_key_exists('id', $message);

        if (! is_string($method)) {
            // A response from the client (we never send requests) or garbage.
            return $isNotification ? null : $this->errorBody($id, -32600, 'Invalid request');
        }
        if ($isNotification) {
            return null; // notifications/initialized, notifications/cancelled, …
        }

        $params = is_array($message['params'] ?? null) ? $message['params'] : [];

        return match ($method) {
            'initialize' => $this->result($id, $this->initialize($params)),
            'ping' => $this->result($id, (object) []),
            'tools/list' => $this->result($id, ['tools' => $this->tools->definitions()]),
            'tools/call' => $this->callTool($user, $id, $params),
            'resources/list' => $this->result($id, ['resources' => []]),
            'resources/templates/list' => $this->result($id, ['resourceTemplates' => []]),
            'prompts/list' => $this->result($id, ['prompts' => []]),
            default => $this->errorBody($id, -32601, "Method not found: {$method}"),
        };
    }

    private function initialize(array $params): array
    {
        $requested = $params['protocolVersion'] ?? null;

        return [
            'protocolVersion' => in_array($requested, self::PROTOCOL_VERSIONS, true) ? $requested : self::PROTOCOL_VERSIONS[1],
            'capabilities' => ['tools' => ['listChanged' => false]],
            'serverInfo' => ['name' => 'graphix-seo', 'title' => 'Graphix SEO', 'version' => '1.0.0'],
            'instructions' => self::SERVER_INSTRUCTIONS,
        ];
    }

    private function callTool(User $user, mixed $id, array $params): array
    {
        $name = (string) ($params['name'] ?? '');
        $args = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];
        if (! $this->tools->has($name)) {
            return $this->errorBody($id, -32602, "Unknown tool: {$name}");
        }

        try {
            $data = $this->tools->call($user, $name, $args);

            return $this->result($id, [
                'content' => [['type' => 'text', 'text' => json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)]],
                'structuredContent' => (object) $data,
                'isError' => false,
            ]);
        } catch (ToolError $e) {
            return $this->result($id, ['content' => [['type' => 'text', 'text' => $e->getMessage()]], 'isError' => true]);
        } catch (Throwable $e) {
            Log::error('MCP tool failed', ['tool' => $name, 'user' => $user->id, 'error' => $e->getMessage()]);

            return $this->result($id, ['content' => [['type' => 'text', 'text' => 'The tool failed on the server. Try again; if it keeps failing, check the app log.']], 'isError' => true]);
        }
    }

    private function result(mixed $id, mixed $result): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
    }

    private function errorBody(mixed $id, int $code, string $message): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]];
    }

    private function rpcError(mixed $id, int $code, string $message): JsonResponse
    {
        return response()->json($this->errorBody($id, $code, $message), 400);
    }
}
