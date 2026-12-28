<?php

namespace App\Modules\Mcp\Tools\Concerns;

use App\Models\User;
use App\Modules\Mcp\Tools\ToolError;
use App\Modules\Projects\Models\Project;
use App\Modules\Projects\Services\ProjectService;

/** Shared by the connector's tool classes: tool definitions, project lookup and argument checks. */
trait ToolHelpers
{
    private function tool(string $name, string $title, string $description, array $properties, array $required, array $annotations): array
    {
        $schema = ['type' => 'object', 'properties' => (object) $properties];
        if ($required) {
            $schema['required'] = $required;
        }

        return [
            'name' => $name,
            'title' => $title,
            'description' => $description,
            'inputSchema' => $schema,
            'annotations' => ['title' => $title] + $annotations,
        ];
    }

    /** Find a project by id or domain, only within the user's workspaces. */
    private function project(User $user, array $args): Project
    {
        $ref = trim((string) ($args['project'] ?? ''));
        if ($ref === '') {
            throw new ToolError('project is required (an id or a domain). Use list_projects.');
        }
        $query = Project::whereIn('workspace_id', $user->workspaces()->pluck('workspaces.id'));
        $project = ctype_digit($ref)
            ? (clone $query)->whereKey((int) $ref)->first()
            : null;
        if (! $project) {
            $domain = ProjectService::domainOf(preg_match('#^https?://#i', $ref) ? $ref : 'https://'.$ref);
            $project = (clone $query)->where('domain', $domain)->latest('id')->first();
        }
        if (! $project) {
            throw new ToolError("No project \"{$ref}\" in your workspaces. Use list_projects.");
        }

        return $project;
    }

    /** The same rule as the screens: only owners and managers change plans, competitors and Google settings. */
    private function requireManager(User $user, Project $project): void
    {
        if (! in_array($user->roleIn($project->workspace), ['owner', 'manager'], true)) {
            throw new ToolError('Only a workspace owner or manager can do this.');
        }
    }

    private function oneOf(array $args, string $key, array $allowed): ?string
    {
        if (! isset($args[$key]) || $args[$key] === '') {
            return null;
        }
        if (! in_array($args[$key], $allowed, true)) {
            throw new ToolError("{$key} must be one of: ".implode(', ', $allowed));
        }

        return $args[$key];
    }

    private function intArg(array $args, string $key, int $default, int $min, int $max): int
    {
        if (! isset($args[$key])) {
            return $default;
        }

        return max($min, min($max, (int) $args[$key]));
    }
}
