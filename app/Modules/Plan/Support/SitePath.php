<?php

namespace App\Modules\Plan\Support;

use App\Modules\Keywords\Services\KeywordSitemap;
use App\Modules\Projects\Models\Project;
use Illuminate\Validation\ValidationException;

/** An address the team typed, as a path on the client's own site. */
final class SitePath
{
    /** @throws ValidationException */
    public static function clean(Project $project, string $input): string
    {
        $input = trim($input);
        $host = parse_url($input, PHP_URL_HOST);
        $bare = fn ($h) => preg_replace('/^www\./', '', mb_strtolower((string) $h));
        if ($host && $bare($host) !== $bare($project->domain)) {
            throw ValidationException::withMessages(['path' => "Use an address on {$project->domain}."]);
        }
        $path = KeywordSitemap::path($input);
        if (preg_match('/[\s<>"\'\\\\]/', $path)) {
            throw ValidationException::withMessages(['path' => 'Use letters, numbers and hyphens in the address, for example /collections/baby-blankets.']);
        }

        return $path;
    }
}
