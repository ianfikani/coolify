<?php

namespace App\Mcp\Tools;

use App\Enums\AccessScope;
use App\Mcp\Concerns\BuildsResponse;
use App\Mcp\Concerns\ResolvesTeam;
use App\Models\Project;
use App\Models\User;
use App\Services\Access\AccessResolver;
use App\Services\Access\Grant;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class ListProjectMembers extends Tool
{
    protected string $name = 'list_project_members';

    protected string $description = 'List the members that have a grant on a project, with the levels of that grant.';

    use BuildsResponse;
    use ResolvesTeam;

    public function handle(Request $request): Response
    {
        if ($error = $this->ensureAbility($request, 'read', $this->name)) {
            return $error;
        }

        $teamId = $this->resolveTeamId($request);
        if (is_null($teamId)) {
            return $this->mcpError($request, 'Invalid token.');
        }

        $uuid = $request->get('uuid');
        if (! is_string($uuid) || $uuid === '') {
            return $this->mcpError($request, 'uuid argument is required.');
        }

        $project = Project::where('team_id', $teamId)->where('uuid', $uuid)->first();
        if (! $project) {
            return $this->mcpError($request, "Project [{$uuid}] not found.", ['resource_uuid' => $uuid]);
        }

        // Same rule as the REST endpoint: a token limited to other projects does not list the members.
        if (! app(AccessResolver::class)->canOpen($request->user(), $project)) {
            return $this->mcpError($request, "Project [{$uuid}] not found.", ['resource_uuid' => $uuid]);
        }

        $args = $this->paginationArgs($request);
        $members = collect($project->team->members)
            ->map(fn (User $member): ?array => ($levels = $this->projectAccessLevels($member, $project)) === null ? null : [
                'name' => $member->name,
                'email' => $member->email,
                'role' => $member->pivot->role ?? null,
                'project_access' => $levels,
            ])
            ->filter()
            ->values();
        $total = $members->count();

        $page = $members
            ->slice($args['offset'], $args['per_page'])
            ->map(fn (array $member) => $this->scrubSensitive($member))
            ->values()
            ->all();

        return $this->mcpSuccess($request, $this->respond(
            $page,
            [],
            $this->paginationMeta('list_project_members', $args, $total),
        ), ['resource_uuid' => $uuid]);
    }

    /**
     * The levels of the grant of this project on a member, or null when the member has none.
     *
     * @return list<string>|null
     */
    private function projectAccessLevels(User $member, Project $project): ?array
    {
        foreach (Grant::listFrom($member->pivot->access) as $grant) {
            if ($grant->scope === AccessScope::Project && $grant->uuid === $project->uuid) {
                return array_map(fn ($level) => $level->value, $grant->levels);
            }
        }

        return null;
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'uuid' => $schema->string()->description('Project UUID.')->required(),
            'page' => $schema->integer()->description('Page number (default 1).'),
            'per_page' => $schema->integer()->description('Items per page (default 50, max 100).'),
        ];
    }
}
