<?php

use App\Actions\Team\CreateTeamInvitation;
use App\Enums\AccessLevel;
use App\Enums\AccessScope;
use App\Livewire\Project\Members;
use App\Livewire\Project\Service\StackForm;
use App\Models\Environment;
use App\Models\InstanceSettings;
use App\Models\PrivateKey;
use App\Models\Project;
use App\Models\Server;
use App\Models\Service;
use App\Models\StandaloneDocker;
use App\Models\Team;
use App\Models\TeamInvitation;
use App\Models\User;
use App\Services\Access\AccessResolver;
use App\Services\Access\Grant;
use App\Services\Access\ProjectScopeGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

uses(RefreshDatabase::class);

/**
 * Project-specific members: a team member whose grants stop at one project. The invitation joins
 * the team with the `member` role and stores its grants in `team_user.access`, scoped to the project,
 * so the invited user opens that project and nothing else of the team.
 */
beforeEach(function () {
    Cache::flush();
    config()->set('app.maintenance.store', 'array');
    Server::flushIdentityMap();
    Bus::fake();
    Queue::fake();
    Process::fake(['*' => Process::result(output: '')]);
    InstanceSettings::forceCreate(['id' => 0, 'is_api_enabled' => true, 'is_mcp_server_enabled' => true]);

    $this->team = Team::factory()->create();
    $this->shop = Project::factory()->create(['team_id' => $this->team->id]);
    $this->blog = Project::factory()->create(['team_id' => $this->team->id]);
    $this->owner = projectMembersUser($this->team, 'owner', null);
});

function projectMembersUser(Team $team, string $role, ?array $access): User
{
    $user = User::factory()->create();
    $team->members()->attach($user->id, ['role' => $role, 'access' => $access === null ? null : json_encode($access)]);

    return $user;
}

function projectMembersActAs(User $user, Team $team): void
{
    test()->actingAs($user);
    session(['currentTeam' => $team]);
}

/**
 * @param  list<Project>  $projects
 * @param  list<string>  $levels
 * @return list<array{scope: string, uuid: string|null, levels: list<string>}>
 */
function projectMembersProjectAccess(array $projects, array $levels): array
{
    return array_map(fn (Project $project): array => ['scope' => 'project', 'uuid' => $project->uuid, 'levels' => $levels], $projects);
}

function projectMembersExpire(TeamInvitation $invitation): void
{
    DB::table('team_invitations')->where('id', $invitation->id)->update(['created_at' => now()->subDays(365)]);
}

function projectMembersCompose(string $serviceBody): string
{
    return "services:\n  app:\n    image: nginx\n".$serviceBody;
}

function projectMembersService(Project $project): Service
{
    $server = Server::factory()->create([
        'team_id' => $project->team_id,
        'private_key_id' => PrivateKey::factory()->create(['team_id' => $project->team_id])->id,
    ]);
    $destination = StandaloneDocker::where('server_id', $server->id)->firstOrFail();

    return Service::factory()->create([
        'environment_id' => Environment::factory()->create(['project_id' => $project->id])->id,
        'destination_id' => $destination->id,
        'server_id' => $server->id,
        'connect_to_docker_network' => false,
    ]);
}

function projectMembersMcpPost(array $payload, ?string $token = null)
{
    $headers = [
        'Content-Type' => 'application/json',
        'Accept' => 'application/json, text/event-stream',
    ];
    if ($token) {
        $headers['Authorization'] = 'Bearer '.$token;
    }

    return test()->withHeaders($headers)->postJson('/mcp', $payload);
}

// ---------------------------------------------------------------------------
// Authorization: only team admins and owners manage the members of a project.
// ---------------------------------------------------------------------------

it('only lets team admins and owners manage the members of a project', function (string $actor, bool $expected) {
    $user = match ($actor) {
        'owner' => $this->owner,
        'admin' => projectMembersUser($this->team, 'admin', null),
        'project-grant' => projectMembersUser($this->team, 'member', projectMembersProjectAccess([$this->shop], ['write'])),
        'plain-member' => projectMembersUser($this->team, 'member', null),
        'other-team-owner' => projectMembersUser(Team::factory()->create(), 'owner', null),
    };

    expect(Gate::forUser($user)->allows('manageMembers', $this->shop))->toBe($expected);
})->with([
    'owner' => ['owner', true],
    'admin' => ['admin', true],
    'member with a project grant' => ['project-grant', false],
    'member without grants' => ['plain-member', false],
    'owner of another team' => ['other-team-owner', false],
]);

it('opens only the project the member has a grant on', function () {
    $member = projectMembersUser($this->team, 'member', projectMembersProjectAccess([$this->shop], ['write', 'deploy']));

    expect(Gate::forUser($member)->allows('view', $this->shop))->toBeTrue();
    expect(Gate::forUser($member)->allows('view', $this->blog))->toBeFalse();
});

// ---------------------------------------------------------------------------
// The invitation lifecycle.
// ---------------------------------------------------------------------------

it('creates a project invitation with the grants of the preset', function () {
    projectMembersActAs($this->owner, $this->team);

    Livewire::test(Members::class, ['project_uuid' => $this->shop->uuid])
        ->set('email', 'Invitee@Example.com')
        ->set('preset', 'developer')
        ->call('inviteViaLink');

    $invitation = TeamInvitation::whereEmail('invitee@example.com')->sole();

    expect($invitation->project_id)->toBe($this->shop->id);
    expect($invitation->role)->toBe('member');
    expect($invitation->via)->toBe('link');

    $grants = Grant::listFrom($invitation->access);
    expect($grants)->toHaveCount(1);
    expect($grants[0]->scope)->toBe(AccessScope::Project);
    expect($grants[0]->uuid)->toBe($this->shop->uuid);
    expect(array_map(fn (AccessLevel $level) => $level->value, $grants[0]->levels))->toBe(['write', 'deploy']);
});

it('scopes the invitation grants to the selected preset', function (string $preset, array $levels) {
    projectMembersActAs($this->owner, $this->team);

    Livewire::test(Members::class, ['project_uuid' => $this->shop->uuid])
        ->set('email', 'invitee@example.com')
        ->set('preset', $preset)
        ->call('inviteViaLink');

    $grants = Grant::listFrom(TeamInvitation::whereEmail('invitee@example.com')->sole()->access);

    expect($grants)->toHaveCount(1);
    expect($grants[0]->scope)->toBe(AccessScope::Project);
    expect(array_map(fn (AccessLevel $level) => $level->value, $grants[0]->levels))->toBe($levels);
})->with([
    'viewer' => ['viewer', ['read']],
    'developer' => ['developer', ['write', 'deploy']],
    'full' => ['full', ['root']],
]);

it('stores the grants of the access editor', function () {
    projectMembersActAs($this->owner, $this->team);

    Livewire::test(Members::class, ['project_uuid' => $this->shop->uuid])
        ->set('email', 'invitee@example.com')
        ->call('setGrants', [['scope' => 'project', 'uuid' => $this->shop->uuid, 'levels' => ['read']]])
        ->call('inviteViaLink');

    $invitation = TeamInvitation::whereEmail('invitee@example.com')->sole();
    $grants = Grant::listFrom($invitation->access);

    expect($grants)->toHaveCount(1);
    expect($grants[0]->uuid)->toBe($this->shop->uuid);
    expect($grants[0]->levels)->toBe([AccessLevel::Read]);
});

it('replaces an expired team invitation with a project invitation', function () {
    projectMembersActAs($this->owner, $this->team);
    CreateTeamInvitation::run($this->team, $this->owner, 'invitee@example.com', 'member', [], false);
    projectMembersExpire(TeamInvitation::sole());

    Livewire::test(Members::class, ['project_uuid' => $this->shop->uuid])
        ->set('email', 'invitee@example.com')
        ->call('inviteViaLink');

    expect(TeamInvitation::whereEmail('invitee@example.com')->count())->toBe(1);
    expect(TeamInvitation::whereEmail('invitee@example.com')->value('project_id'))->toBe($this->shop->id);
});

it('replaces an expired project invitation with a team invitation', function () {
    projectMembersActAs($this->owner, $this->team);
    CreateTeamInvitation::run($this->team, $this->owner, 'invitee@example.com', 'member', [
        ['scope' => 'project', 'uuid' => $this->shop->uuid, 'levels' => ['write']],
    ], false, $this->shop);
    projectMembersExpire(TeamInvitation::sole());

    CreateTeamInvitation::run($this->team, $this->owner, 'invitee@example.com', 'member', [], false);

    expect(TeamInvitation::whereEmail('invitee@example.com')->count())->toBe(1);
    expect(TeamInvitation::whereEmail('invitee@example.com')->value('project_id'))->toBeNull();
});

it('refuses a second pending invitation for the same email', function () {
    projectMembersActAs($this->owner, $this->team);

    Livewire::test(Members::class, ['project_uuid' => $this->shop->uuid])
        ->set('email', 'invitee@example.com')
        ->call('inviteViaLink');

    Livewire::test(Members::class, ['project_uuid' => $this->shop->uuid])
        ->set('email', 'invitee@example.com')
        ->call('inviteViaLink')
        ->assertDispatched('error');

    expect(TeamInvitation::whereEmail('invitee@example.com')->count())->toBe(1);
});

it('refuses to invite an existing team member to a project', function () {
    $member = projectMembersUser($this->team, 'member', null);
    projectMembersActAs($this->owner, $this->team);

    Livewire::test(Members::class, ['project_uuid' => $this->shop->uuid])
        ->set('email', $member->email)
        ->call('inviteViaLink')
        ->assertDispatched('error');

    expect(TeamInvitation::count())->toBe(0);
});

it('joins the team with grants on the invited project when the invitee accepts', function () {
    $invitee = User::factory()->create(['email' => 'invitee@example.com']);
    // The observer-created personal team of the invitee turns the onboarding on; the invitation page
    // would redirect to /onboarding before the invitee ever sees it.
    Team::query()->update(['show_boarding' => false]);
    projectMembersActAs($this->owner, $this->team);

    Livewire::test(Members::class, ['project_uuid' => $this->shop->uuid])
        ->set('email', 'invitee@example.com')
        ->call('inviteViaLink');
    $invitation = TeamInvitation::whereEmail('invitee@example.com')->sole();

    // The invitation landing page runs behind the team middleware, so the inviter's session must not leak into it.
    session()->flush();
    $this->actingAs($invitee);
    $this->get("/invitations/{$invitation->uuid}")->assertOk();
    $this->post("/invitations/{$invitation->uuid}");

    expect($invitee->teams()->where('team_id', $this->team->id)->exists())->toBeTrue();
    expect($invitee->teams()->where('team_id', $this->team->id)->first()?->pivot->role)->toBe('member');

    $stored = DB::table('team_user')->where('team_id', $this->team->id)->where('user_id', $invitee->id)->value('access');
    $grants = Grant::listFrom($stored);
    expect($grants)->toHaveCount(1);
    expect($grants[0]->uuid)->toBe($this->shop->uuid);

    expect(TeamInvitation::whereUuid($invitation->uuid)->exists())->toBeFalse();

    // The invitation requests loaded the `teams` relation of this instance before the accept ran;
    // a fresh model lets the resolver read the grants through the database.
    $joined = $invitee->fresh();
    expect(app(AccessResolver::class)->canOpen($joined, $this->shop))->toBeTrue();
    expect(app(AccessResolver::class)->canOpen($joined, $this->blog))->toBeFalse();
});

it('refuses to accept a project invitation whose project is gone', function () {
    // The invitations of a deleted project cascade away with it; a leftover row of an installation
    // whose foreign keys were dropped must not accept either. RefreshDatabase wraps every test in a
    // transaction and SQLite ignores PRAGMA foreign_keys inside one, so the foreign keys are deferred
    // instead: the dangling project_id is only checked at commit, and the teardown rolls back.
    DB::statement('PRAGMA defer_foreign_keys = ON');
    $invitation = TeamInvitation::create([
        'team_id' => $this->team->id,
        'project_id' => 999999,
        'uuid' => 'pmgoneproject000000000000001',
        'email' => 'invitee@example.com',
        'role' => 'member',
        'link' => 'https://coolify.example.com/invitations/pmgoneproject000000000000001',
        'via' => 'link',
        'access' => [['scope' => 'project', 'uuid' => 'pmgoneproject000000000000001', 'levels' => ['write']]],
    ]);

    // The observer-created personal team of the invitee turns the onboarding on; the invitation page
    // would redirect to /onboarding before the 400 could fire.
    $invitee = User::factory()->create(['email' => 'invitee@example.com']);
    Team::query()->update(['show_boarding' => false]);
    $this->actingAs($invitee);

    $this->post("/invitations/{$invitation->uuid}")->assertStatus(400);
});

it('revokes a pending project invitation', function () {
    projectMembersActAs($this->owner, $this->team);

    Livewire::test(Members::class, ['project_uuid' => $this->shop->uuid])
        ->set('email', 'invitee@example.com')
        ->call('inviteViaLink');
    $invitation = TeamInvitation::sole();

    Livewire::test(Members::class, ['project_uuid' => $this->shop->uuid])
        ->call('revokeInvitation', $invitation->id)
        ->assertDispatched('success');

    expect(TeamInvitation::count())->toBe(0);
});

it('removes the grant on one project and keeps the grants on the others', function () {
    $member = projectMembersUser($this->team, 'member', [
        ...projectMembersProjectAccess([$this->shop], ['write', 'deploy']),
        ...projectMembersProjectAccess([$this->blog], ['read']),
    ]);
    projectMembersActAs($this->owner, $this->team);

    Livewire::test(Members::class, ['project_uuid' => $this->shop->uuid])
        ->call('removeMember', $member->id)
        ->assertDispatched('success');

    $stored = DB::table('team_user')->where('team_id', $this->team->id)->where('user_id', $member->id)->value('access');
    $grants = Grant::listFrom($stored);

    expect($grants)->toHaveCount(1);
    expect($grants[0]->uuid)->toBe($this->blog->uuid);
});

it('deletes the project invitations with the project', function () {
    projectMembersActAs($this->owner, $this->team);

    Livewire::test(Members::class, ['project_uuid' => $this->shop->uuid])
        ->set('email', 'invitee@example.com')
        ->call('inviteViaLink');
    expect(TeamInvitation::count())->toBe(1);

    $this->shop->delete();

    expect(TeamInvitation::count())->toBe(0);
});

// ---------------------------------------------------------------------------
// The deployment surface of a project-scoped member stays inside the Coolify directories.
// ---------------------------------------------------------------------------

it('confines the compose surface of a project-scoped member', function (string $compose, bool $blocked) {
    $member = projectMembersUser($this->team, 'member', projectMembersProjectAccess([$this->shop], ['write', 'deploy']));
    $guard = app(ProjectScopeGuard::class);

    expect($guard->restricts($this->team, $member))->toBeTrue();

    $assert = fn () => $guard->assertComposeAllowed($compose, $this->team, $member);

    if ($blocked) {
        expect($assert)->toThrow(Exception::class);
    } else {
        $assert();
    }
})->with([
    'bind mount of the docker socket' => [projectMembersCompose("    volumes:\n      - /var/run/docker.sock:/var/run/docker.sock\n"), true],
    'bind mount under the data directory' => [projectMembersCompose("    volumes:\n      - /data/coolify/applications/data:/data\n"), false],
    'bind mount under the legacy directory' => [projectMembersCompose("    volumes:\n      - /etc/coolify/backups:/backups\n"), false],
    'bind mount of a prefix lookalike directory' => [projectMembersCompose("    volumes:\n      - /data/coolifyevil/app:/app\n"), true],
    'named volume' => [projectMembersCompose("    volumes:\n      - pgdata:/var/lib/postgresql/data\n"), false],
    'long syntax volume' => [projectMembersCompose("    volumes:\n      - type: volume\n        source: pgdata\n        target: /var/lib/postgresql/data\n"), false],
    'long syntax bind' => [projectMembersCompose("    volumes:\n      - type: bind\n        source: /var/run/docker.sock\n        target: /var/run/docker.sock\n"), true],
    'privileged service' => [projectMembersCompose("    privileged: true\n"), true],
    'relative build context' => [projectMembersCompose("    build:\n      context: ./src\n"), false],
    'absolute build context outside' => [projectMembersCompose("    build:\n      context: /srv/app\n"), true],
    'build context under the data directory' => [projectMembersCompose("    build:\n      context: /data/coolify/sources/app\n"), false],
    'service without mounts' => [projectMembersCompose(''), false],
    'host file bind mount' => [projectMembersCompose("    volumes:\n      - /etc/passwd:/etc/passwd:ro\n"), true],
    'traversal out of the data directory' => [projectMembersCompose("    volumes:\n      - /data/coolify/../etc/passwd:/etc/passwd\n"), true],
]);

it('confines host paths to the Coolify directories', function (string $path, bool $blocked) {
    $member = projectMembersUser($this->team, 'member', projectMembersProjectAccess([$this->shop], ['write', 'deploy']));
    $guard = app(ProjectScopeGuard::class);

    expect($guard->restricts($this->team, $member))->toBeTrue();

    $assert = fn () => $guard->assertHostPathAllowed($path, $this->team, $member, 'test');

    if ($blocked) {
        expect($assert)->toThrow(Exception::class);
    } else {
        $assert();
    }
})->with([
    'data directory' => ['/data/coolify', false],
    'data directory with trailing slash' => ['/data/coolify/', false],
    'nested path' => ['/data/coolify/applications/data', false],
    'legacy directory' => ['/etc/coolify/backups', false],
    'prefix lookalike' => ['/data/coolifyevil/app', true],
    'docker socket' => ['/var/run/docker.sock', true],
    'host file' => ['/etc/passwd', true],
    'traversal out' => ['/data/coolify/../etc/passwd', true],
    'surrounding whitespace' => ['  /data/coolify/app  ', false],
]);

it('lets a team admin mount the docker socket', function () {
    $admin = projectMembersUser($this->team, 'admin', null);
    $guard = app(ProjectScopeGuard::class);

    expect($guard->restricts($this->team, $admin))->toBeFalse();
    $guard->assertComposeAllowed(projectMembersCompose("    volumes:\n      - /var/run/docker.sock:/var/run/docker.sock\n"), $this->team, $admin);
});

it('lets a member with team-wide write mount the docker socket', function () {
    $member = projectMembersUser($this->team, 'member', [['scope' => 'team', 'uuid' => null, 'levels' => ['write']]]);
    $guard = app(ProjectScopeGuard::class);

    expect($guard->restricts($this->team, $member))->toBeFalse();
    $guard->assertComposeAllowed(projectMembersCompose("    volumes:\n      - /var/run/docker.sock:/var/run/docker.sock\n"), $this->team, $member);
});

it('does not restrict a user outside the team', function () {
    $stranger = User::factory()->create();
    $guard = app(ProjectScopeGuard::class);

    expect($guard->restricts($this->team, $stranger))->toBeFalse();
    $guard->assertComposeAllowed(projectMembersCompose("    volumes:\n      - /var/run/docker.sock:/var/run/docker.sock\n"), $this->team, $stranger);
});

it('blocks a project-scoped member from bind mounting the docker socket on the service page', function () {
    $service = projectMembersService($this->shop);
    $member = projectMembersUser($this->team, 'member', projectMembersProjectAccess([$this->shop], ['write', 'deploy']));
    projectMembersActAs($member, $this->team);

    Livewire::test(StackForm::class, ['service' => $service])
        ->set('dockerComposeRaw', projectMembersCompose("    volumes:\n      - /var/run/docker.sock:/var/run/docker.sock\n"))
        ->call('submit')
        ->assertDispatched('error', fn (string $name, array $params): bool => str_contains((string) ($params[0] ?? ''), 'outside the Coolify directories'));

    expect($service->refresh()->docker_compose_raw)->not->toContain('docker.sock');
});

it('saves a compose file that stays under the Coolify directories for the same member', function () {
    $service = projectMembersService($this->shop);
    $member = projectMembersUser($this->team, 'member', projectMembersProjectAccess([$this->shop], ['write', 'deploy']));
    projectMembersActAs($member, $this->team);

    Livewire::test(StackForm::class, ['service' => $service])
        ->set('dockerComposeRaw', projectMembersCompose("    volumes:\n      - /data/coolify/applications/data:/data\n"))
        ->call('submit')
        ->assertDispatched('success');

    expect($service->refresh()->docker_compose_raw)->toContain('/data/coolify/applications/data');
});

// ---------------------------------------------------------------------------
// The REST API and the MCP server.
// ---------------------------------------------------------------------------

it('lists the members that have a grant on the project', function () {
    $member = projectMembersUser($this->team, 'member', projectMembersProjectAccess([$this->shop], ['read', 'deploy']));
    projectMembersUser($this->team, 'member', projectMembersProjectAccess([$this->blog], ['read']));
    $token = $this->owner->createToken('project-members-api', ['read'], null, $this->team->id)->plainTextToken;

    $this->withToken($token)->getJson("/api/v1/projects/{$this->shop->uuid}/members")
        ->assertOk()
        ->assertJsonCount(1)
        ->assertJsonPath('0.email', $member->email)
        ->assertJsonPath('0.role', 'member')
        ->assertJsonPath('0.project_access', ['read', 'deploy']);
});

it('refuses the project members list without a token', function () {
    $this->getJson("/api/v1/projects/{$this->shop->uuid}/members")->assertStatus(401);
});

it('refuses a token without the read ability', function (array $abilities) {
    $token = $this->owner->createToken('project-members-api-ability', $abilities, null, $this->team->id)->plainTextToken;

    $this->withToken($token)->getJson("/api/v1/projects/{$this->shop->uuid}/members")->assertForbidden();
})->with([
    'deploy' => [['deploy']],
    'read sensitive' => [['read:sensitive']],
]);

it('refuses the project members of another team', function () {
    $other = Team::factory()->create();
    $otherOwner = projectMembersUser($other, 'owner', null);
    $token = $otherOwner->createToken('project-members-other-team', ['read'], null, $other->id)->plainTextToken;

    $this->withToken($token)->getJson("/api/v1/projects/{$this->shop->uuid}/members")->assertNotFound();
});

it('registers the list_project_members tool for a token with read access', function () {
    session(['currentTeam' => $this->team]);
    $token = $this->owner->createToken('project-members-mcp-list', ['read'], null, $this->team->id)->plainTextToken;

    $response = projectMembersMcpPost([
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/list',
        'params' => (object) [],
    ], $token);

    expect(collect($response->json('result.tools'))->pluck('name'))->toContain('list_project_members');
});

it('lists the project members through the MCP server', function () {
    session(['currentTeam' => $this->team]);
    $member = projectMembersUser($this->team, 'member', projectMembersProjectAccess([$this->shop], ['read', 'deploy']));
    $token = $this->owner->createToken('project-members-mcp-call', ['read'], null, $this->team->id)->plainTextToken;

    $response = projectMembersMcpPost([
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => [
            'name' => 'list_project_members',
            'arguments' => (object) ['uuid' => $this->shop->uuid],
        ],
    ], $token);

    $payload = json_decode($response->json('result.content.0.text'), true);

    expect($payload['data'])->toHaveCount(1);
    expect($payload['data'][0]['email'])->toBe($member->email);
    expect($payload['data'][0]['project_access'])->toBe(['read', 'deploy']);
});

it('refuses the project members tool for a token without the read ability', function () {
    session(['currentTeam' => $this->team]);
    $token = $this->owner->createToken('project-members-mcp-deploy', ['deploy'], null, $this->team->id)->plainTextToken;

    $response = projectMembersMcpPost([
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => [
            'name' => 'list_project_members',
            'arguments' => (object) ['uuid' => $this->shop->uuid],
        ],
    ], $token);

    $response->assertJsonPath('result.isError', true);
    expect($response->json('result.content.0.text'))->toContain('Missing required permissions: read');
});

// ---------------------------------------------------------------------------
// The project edit page.
// ---------------------------------------------------------------------------

it('shows the members section on the project edit page for team admins', function () {
    projectMembersActAs($this->owner, $this->team);

    $this->get("/project/{$this->shop->uuid}/edit")
        ->assertOk()
        ->assertSee('Invite to this project');
});

it('hides the members section from a member with only a project grant', function () {
    $member = projectMembersUser($this->team, 'member', projectMembersProjectAccess([$this->shop], ['write', 'deploy']));
    projectMembersActAs($member, $this->team);

    $this->get("/project/{$this->shop->uuid}/edit")
        ->assertOk()
        ->assertDontSee('Invite to this project');
});

// ---------------------------------------------------------------------------
// The Svelte endpoints of the same section (ProjectEditController).
// ---------------------------------------------------------------------------

it('the svelte invite endpoint creates the project invitation with the grants of the preset', function () {
    projectMembersActAs($this->owner, $this->team);

    $this->postJson("/project/{$this->shop->uuid}/members/invite", [
        'email' => 'Invitee@Example.com',
        'preset' => 'developer',
        'access' => [],
    ])->assertOk()->assertJsonPath('toast.type', 'success');

    $invitation = TeamInvitation::whereEmail('invitee@example.com')->sole();

    expect($invitation->project_id)->toBe($this->shop->id);
    expect($invitation->role)->toBe('member');
    expect($invitation->via)->toBe('link');

    $grants = Grant::listFrom($invitation->access);
    expect($grants)->toHaveCount(1);
    expect($grants[0]->scope)->toBe(AccessScope::Project);
    expect($grants[0]->uuid)->toBe($this->shop->uuid);
    expect(array_map(fn (AccessLevel $level) => $level->value, $grants[0]->levels))->toBe(['write', 'deploy']);
});

it('the svelte invite endpoint stores the grants of the access editor', function () {
    projectMembersActAs($this->owner, $this->team);

    $this->postJson("/project/{$this->shop->uuid}/members/invite", [
        'email' => 'invitee@example.com',
        'preset' => 'full',
        'access' => [['targets' => ["project:{$this->shop->uuid}"], 'levels' => ['Read' => true]]],
    ])->assertOk()->assertJsonPath('toast.type', 'success');

    $grants = Grant::listFrom(TeamInvitation::whereEmail('invitee@example.com')->sole()->access);
    expect($grants)->toHaveCount(1);
    expect($grants[0]->uuid)->toBe($this->shop->uuid);
    expect($grants[0]->levels)->toBe([AccessLevel::Read]);
});

it('the svelte invite endpoint refuses a member with a project grant', function () {
    $member = projectMembersUser($this->team, 'member', projectMembersProjectAccess([$this->shop], ['write', 'deploy']));
    projectMembersActAs($member, $this->team);

    $this->postJson("/project/{$this->shop->uuid}/members/invite", [
        'email' => 'invitee@example.com',
        'preset' => 'developer',
        'access' => [],
    ])->assertOk()->assertJsonPath('toast.type', 'error');

    expect(TeamInvitation::count())->toBe(0);
});

it('the svelte invite endpoint refuses the owner of another team', function () {
    $otherTeam = Team::factory()->create();
    $otherOwner = projectMembersUser($otherTeam, 'owner', null);
    projectMembersActAs($otherOwner, $otherTeam);

    $this->postJson("/project/{$this->shop->uuid}/members/invite", [
        'email' => 'invitee@example.com',
        'preset' => 'developer',
        'access' => [],
    ])->assertNotFound();

    expect(TeamInvitation::count())->toBe(0);
});

it('the svelte access endpoint answers the grants of the rows of the editor', function () {
    projectMembersActAs($this->owner, $this->team);

    $response = $this->postJson("/project/{$this->shop->uuid}/members/invitation-access", [
        'grants' => [['targets' => ["project:{$this->shop->uuid}"], 'levels' => ['Write' => true, 'Deploy' => true]]],
    ])->assertOk();

    expect($response->json('access.0.scope'))->toBe('project');
    expect($response->json('access.0.uuid'))->toBe($this->shop->uuid);
    expect($response->json('access.0.levels'))->toEqualCanonicalizing(['write', 'deploy']);
});

it('the svelte access endpoint refuses a row that targets the team', function () {
    projectMembersActAs($this->owner, $this->team);

    $this->postJson("/project/{$this->shop->uuid}/members/invitation-access", [
        'grants' => [['targets' => ['team'], 'levels' => ['Root' => true]]],
    ])->assertStatus(422)->assertJsonValidationErrors('grants.0.targets');
});

it('the svelte revoke endpoint revokes the project invitation', function () {
    CreateTeamInvitation::run($this->team, $this->owner, 'invitee@example.com', 'member', [
        ['scope' => 'project', 'uuid' => $this->shop->uuid, 'levels' => ['write']],
    ], false, $this->shop);
    $invitation = TeamInvitation::sole();
    projectMembersActAs($this->owner, $this->team);

    $this->postJson("/project/{$this->shop->uuid}/members/invitations/revoke", ['invitationId' => $invitation->id])
        ->assertOk()
        ->assertJsonPath('toast.type', 'success');

    expect(TeamInvitation::count())->toBe(0);
});

it('the svelte revoke endpoint cannot revoke an invitation of the team', function () {
    CreateTeamInvitation::run($this->team, $this->owner, 'invitee@example.com', 'member', [], false);
    $invitation = TeamInvitation::sole();
    projectMembersActAs($this->owner, $this->team);

    $this->postJson("/project/{$this->shop->uuid}/members/invitations/revoke", ['invitationId' => $invitation->id])
        ->assertOk()
        ->assertJsonPath('toast.type', 'error');

    expect(TeamInvitation::count())->toBe(1);
});

it('the svelte revoke endpoint cannot revoke an invitation of another project', function () {
    CreateTeamInvitation::run($this->team, $this->owner, 'invitee@example.com', 'member', [
        ['scope' => 'project', 'uuid' => $this->blog->uuid, 'levels' => ['write']],
    ], false, $this->blog);
    $invitation = TeamInvitation::sole();
    projectMembersActAs($this->owner, $this->team);

    $this->postJson("/project/{$this->shop->uuid}/members/invitations/revoke", ['invitationId' => $invitation->id])
        ->assertOk()
        ->assertJsonPath('toast.type', 'error');

    expect(TeamInvitation::count())->toBe(1);
});

it('the svelte remove endpoint drops the grant on the project and keeps the grants on the others', function () {
    $member = projectMembersUser($this->team, 'member', projectMembersProjectAccess([$this->shop, $this->blog], ['write']));
    projectMembersActAs($this->owner, $this->team);

    $this->postJson("/project/{$this->shop->uuid}/members/remove", ['memberId' => $member->id])
        ->assertOk()
        ->assertJsonPath('toast.type', 'success');

    $grants = Grant::listFrom($this->team->members()->whereKey($member->id)->firstOrFail()->pivot->access);
    expect($grants)->toHaveCount(1);
    expect($grants[0]->uuid)->toBe($this->blog->uuid);
});

it('the svelte remove endpoint refuses a member with a project grant', function () {
    $member = projectMembersUser($this->team, 'member', projectMembersProjectAccess([$this->shop], ['write']));
    projectMembersActAs($member, $this->team);

    $this->postJson("/project/{$this->shop->uuid}/members/remove", ['memberId' => $member->id])
        ->assertOk()
        ->assertJsonPath('toast.type', 'error');

    $grants = Grant::listFrom($this->team->members()->whereKey($member->id)->firstOrFail()->pivot->access);
    expect($grants)->toHaveCount(1);
    expect($grants[0]->uuid)->toBe($this->shop->uuid);
});

it('passes the members section to the svelte edit page', function () {
    projectMembersActAs($this->owner, $this->team);

    $response = $this->withoutVite()->get("/project/{$this->shop->uuid}/edit?ui=svelte")->assertOk();
    $members = $response->viewData('page')['props']['members'];

    expect($members)->not->toBeNull();
    expect($members['members'])->toHaveCount(0);
    expect($members['invitations'])->toHaveCount(0);
    expect($members['urls']['invite'])->toBe(route('project.members.invite', ['project_uuid' => $this->shop->uuid], absolute: false));
});

it('hides the members section from a member on the svelte edit page', function () {
    $member = projectMembersUser($this->team, 'member', projectMembersProjectAccess([$this->shop], ['write', 'deploy']));
    projectMembersActAs($member, $this->team);

    $response = $this->withoutVite()->get("/project/{$this->shop->uuid}/edit?ui=svelte")->assertOk();

    expect($response->viewData('page')['props']['members'])->toBeNull();
});
