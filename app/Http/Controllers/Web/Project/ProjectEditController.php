<?php

namespace App\Http\Controllers\Web\Project;

use App\Actions\Project\DeleteProject;
use App\Actions\Project\UpdateProject;
use App\Actions\Team\CreateTeamInvitation;
use App\Actions\Team\RevokeTeamInvitation;
use App\Actions\Team\SaveTeamMemberAccess;
use App\Enums\AccessLevel;
use App\Enums\AccessScope;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Web\Server\Concerns\ToastsHandledErrors;
use App\Models\Project;
use App\Models\TeamInvitation;
use App\Models\User;
use App\Services\Access\AccessResolver;
use App\Services\Access\Grant;
use App\Services\Access\MemberAccess;
use App\Services\ProjectIconStorageService;
use App\Support\ProjectBreadcrumbs;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The Svelte (Inertia) version of the project settings page (Livewire\Project\Edit) with its delete dialog
 * (Livewire\Project\DeleteProject). Like Livewire, every failure (also a validation error) is an error toast.
 */
class ProjectEditController extends Controller
{
    use ToastsHandledErrors;

    /**
     * Same lookup as Livewire Edit::mount(): a project of the current team, else 404. The route middleware
     * (can.update.resource) has checked `update` on the project.
     */
    public function show(string $project_uuid): Response
    {
        $project = Project::where('team_id', currentTeam()->id)->where('uuid', $project_uuid)->firstOrFail();

        return $this->page($project);
    }

    /** Save (Livewire submit()): `update` on the project, then UpdateProject. */
    public function update(Request $request, string $project_uuid): Response
    {
        $project = $this->project($request, $project_uuid);
        $input = ['name' => $request->input('name'), 'description' => $request->input('description')];
        try {
            $this->authorize('update', $project);
            UpdateProject::run($project, $input);
        } catch (\Throwable $e) {
            return $this->respond($request, $project, ['error', $this->handledErrorText($e)], $input);
        }

        return $this->respond($request, $project->fresh(), ['success', 'Project updated.']);
    }

    /** Icon > Browse… (Livewire uploadIcon()): the browser sends the 256 px JPEG that it made. */
    public function storeIcon(Request $request, string $project_uuid, ProjectIconStorageService $iconStorage): Response
    {
        $project = $this->project($request, $project_uuid);
        try {
            $this->authorize('update', $project);
            Validator::make($request->only('icon'), [
                'icon' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120', 'dimensions:max_width=6000,max_height=6000'],
            ])->validate();
            /** @var UploadedFile $icon */
            $icon = $request->file('icon');
            $iconStorage->storeProject($project, $icon);
        } catch (\Throwable $e) {
            return $this->respond($request, $project, ['error', $this->handledErrorText($e)]);
        }

        return $this->respond($request, $project->fresh(), ['success', 'Project icon updated.']);
    }

    /** Icon > Remove (Livewire removeIcon()). */
    public function destroyIcon(Request $request, string $project_uuid, ProjectIconStorageService $iconStorage): Response
    {
        $project = $this->project($request, $project_uuid);
        try {
            $this->authorize('update', $project);
            $iconStorage->deleteProject($project);
        } catch (\Throwable $e) {
            return $this->respond($request, $project, ['error', $this->handledErrorText($e)]);
        }

        return $this->respond($request, $project->fresh(), ['success', 'Project icon removed.']);
    }

    /**
     * Delete project (Livewire DeleteProject::delete(), the ModalConfirmation contract): `delete` on the project, then
     * DeleteProject. A project with resources stays, with an error toast.
     *
     * @return JsonResponse {redirect} or {toast}
     */
    public function destroy(Request $request, string $project_uuid): JsonResponse
    {
        $project = $this->project($request, $project_uuid);
        try {
            $this->authorize('delete', $project);
            $error = DeleteProject::run($project);
        } catch (\Throwable $e) {
            return response()->json(['toast' => ['type' => 'error', 'title' => 'Error', 'description' => $this->handledErrorMessage($e)]]);
        }
        if ($error !== null) {
            return response()->json(['toast' => ['type' => 'error', 'title' => 'Error', 'description' => $error]]);
        }

        return response()->json(['redirect' => route('project.index', absolute: false)]);
    }

    /**
     * Invite to the project (Livewire\Project\Members::invite()): `manageMembers` on the project, then
     * CreateTeamInvitation with the grants of the access editor or of the preset, scoped to this project.
     */
    public function inviteMembers(Request $request, string $project_uuid): JsonResponse
    {
        $project = $this->project($request, $project_uuid);
        $sendEmail = $request->input('via') === 'email';
        try {
            $this->authorize('manageMembers', $project);
            $data = Validator::make($request->all(), [
                'email' => ['required', 'email'],
                'preset' => ['required', 'in:viewer,developer,full'],
                'access' => ['present', 'array'],
            ])->validate();
            $rows = is_array($data['access'] ?? null) ? array_values(array_filter($data['access'], 'is_array')) : [];
            $grants = $this->validatedProjectGrants($project, (string) $data['preset'], $rows);
            $error = CreateTeamInvitation::run($project->team, $request->user(), strtolower((string) $data['email']), 'member', $grants, $sendEmail, $project);
        } catch (\Throwable $e) {
            return $this->toast('error', CreateTeamInvitation::errorMessage($e));
        }
        if ($error !== null) {
            return $this->toast('error', $error);
        }

        return $this->toast('success', $sendEmail ? 'Invitation sent via email.' : 'Invitation link generated.');
    }

    /**
     * Save of the access editor of the invite form (TeamMemberController::invitationAccess(), the
     * `invitation-access-chosen` event of Livewire): checks the rows, which target this project only, and answers
     * the grants, their summary, and the rows of the editor. Stores nothing.
     */
    public function invitationAccess(Request $request, string $project_uuid): JsonResponse
    {
        $project = $this->project($request, $project_uuid);
        $this->authorize('manageMembers', $project);
        $data = Validator::make($request->all(), ['grants' => ['present', 'array']])->validate();
        $grants = SaveTeamMemberAccess::validatedGrants($project->team_id, $data['grants']);
        $this->assertProjectScoped($project, $grants);
        $access = Grant::listToArray($grants);

        return response()->json(['access' => $access, 'summary' => MemberAccess::summary($access), 'rows' => $this->editorRows($grants)]);
    }

    /**
     * Revoke a pending project invitation (Livewire\Project\Members::revokeInvitation()): the lookup is scoped to
     * this project, so an admin cannot revoke an invitation of the team or of another project from here.
     */
    public function revokeInvitation(Request $request, string $project_uuid): JsonResponse
    {
        $project = $this->project($request, $project_uuid);
        try {
            $this->authorize('manageMembers', $project);
            $data = Validator::make($request->all(), ['invitationId' => ['required', 'integer']])->validate();
            $invitation = TeamInvitation::where('team_id', $project->team_id)
                ->where('project_id', $project->id)
                ->findOrFail((int) $data['invitationId']);
            RevokeTeamInvitation::run($project->team, $invitation->id);
        } catch (\Exception $e) {
            return $this->toast('error', $e instanceof AuthorizationException ? $e->getMessage() : 'Invitation not found.');
        }

        return $this->toast('success', 'Invitation revoked.');
    }

    /**
     * Remove one member from the project (Livewire\Project\Members::removeMember()): drops the grant on this
     * project. The other grants of the member stay.
     */
    public function removeMember(Request $request, string $project_uuid): JsonResponse
    {
        $project = $this->project($request, $project_uuid);
        try {
            $this->authorize('manageMembers', $project);
            $data = Validator::make($request->all(), ['memberId' => ['required', 'integer']])->validate();
            $team = $project->team;
            $member = $team->members()->whereKey((int) $data['memberId'])->firstOrFail();
            $memberName = $member->name;
            $remaining = array_values(array_filter(
                Grant::listFrom($member->pivot->access),
                fn (Grant $grant): bool => ! ($grant->scope === AccessScope::Project && $grant->uuid === $project->uuid),
            ));
            $team->members()->updateExistingPivot($member->id, ['access' => json_encode(Grant::listToArray($remaining))]);
            app(AccessResolver::class)->flush();

            auditLog('ui.project_member.removed', [
                'team_id' => $team->id,
                'project_id' => $project->id,
                'project_uuid' => $project->uuid,
                'member_id' => $member->id,
                'member_name' => $memberName,
                'access' => Grant::listToArray($remaining),
            ]);
        } catch (\Exception $e) {
            return $this->toast('error', $e instanceof AuthorizationException ? $e->getMessage() : 'Member not found.');
        }

        return $this->toast('success', "{$memberName} no longer has access to {$project->name}.");
    }

    /**
     * The project of the page, in the teams of the user (404 for another team), not in the session team: like the
     * Livewire component, the page keeps the project that it opened after a team switch in another tab.
     */
    private function project(Request $request, string $projectUuid): Project
    {
        return Project::query()
            ->whereIn('team_id', $request->user()->teams()->pluck('teams.id'))
            ->where('uuid', $projectUuid)
            ->firstOrFail();
    }

    /**
     * @param  array<string, mixed>|null  $values  the submitted values after a failed save (the Livewire properties keep them)
     */
    /**
     * The members section of the page (Livewire\Project\Members): the members with a grant on the project, the
     * pending project invitations, and the invite form. Only the team admins and owners manage the members of a
     * project; everyone else gets `null` and the section stays hidden.
     *
     * @return array<string, mixed>|null
     */
    private function members(Project $project): ?array
    {
        if (! Gate::allows('manageMembers', $project)) {
            return null;
        }

        $team = $project->team;
        $developerGrants = $this->projectPresetGrants($project, 'developer');

        return [
            'members' => $team->members
                ->filter(fn (User $member): bool => $this->projectGrant($project, $member) !== null)
                ->map(fn (User $member): array => [
                    'id' => $member->id,
                    'name' => $member->name,
                    'email' => $member->email,
                    'avatarUrl' => $member->avatar_path ? profile_avatar_url($member) : null,
                    'initial' => Str::upper(Str::substr((string) ($member->name ?: $member->email), 0, 1)),
                    'accessSummary' => MemberAccess::summary(Grant::listToArray([$this->projectGrant($project, $member)])),
                ])->values()->all(),
            'invitations' => TeamInvitation::where('team_id', $team->id)->where('project_id', $project->id)->latest()->get()
                ->map(fn (TeamInvitation $invitation): array => [
                    'id' => $invitation->id,
                    'email' => $invitation->email,
                    'via' => $invitation->via,
                    'accessSummary' => MemberAccess::summary($invitation->access),
                    'link' => $invitation->link,
                ])->values()->all(),
            'invite' => [
                'rows' => $this->editorRows($developerGrants),
                'summary' => MemberAccess::summary(Grant::listToArray($developerGrants)),
                'emailEnabled' => is_transactional_emails_enabled(),
            ],
            'accessEditor' => $this->projectAccessEditor($project),
            'presetSummaries' => collect(['viewer', 'developer', 'full'])
                ->mapWithKeys(fn (string $preset): array => [$preset => MemberAccess::summary(Grant::listToArray($this->projectPresetGrants($project, $preset)))])
                ->all(),
            'urls' => [
                'invite' => route('project.members.invite', ['project_uuid' => $project->uuid], absolute: false),
                'access' => route('project.members.invitation-access', ['project_uuid' => $project->uuid], absolute: false),
                'revoke' => route('project.members.invitation.revoke', ['project_uuid' => $project->uuid], absolute: false),
                'remove' => route('project.members.remove', ['project_uuid' => $project->uuid], absolute: false),
            ],
        ];
    }

    /**
     * The data of the access editor of the invite form (TeamMemberController::accessEditor()), scoped to this
     * project: the presets and the scopes only offer the project itself.
     *
     * @return array<string, mixed>
     */
    private function projectAccessEditor(Project $project): array
    {
        $scopeOption = ['value' => 'project:'.$project->uuid, 'label' => $project->name];

        return [
            'isRootTeam' => $project->team_id === 0,
            'levels' => collect(AccessLevel::cases())->map(fn (AccessLevel $level): array => [
                'name' => $level->name,
                'label' => $level->label(),
                'description' => $level->description(),
                'includes' => array_map(fn (AccessLevel $included) => $included->name, $level->includes()),
            ])->all(),
            'presets' => collect(['viewer', 'developer', 'full'])->mapWithKeys(fn (string $preset): array => [
                $preset => $this->editorRows($this->projectPresetGrants($project, $preset))[0],
            ])->all(),
            'scopeOptions' => [$scopeOption],
            'projectOptions' => [$scopeOption],
        ];
    }

    /**
     * The grants of a preset of the project settings, all scoped to the project
     * (Livewire\Project\Members::presetGrants()).
     *
     * @return list<Grant>
     */
    private function projectPresetGrants(Project $project, string $preset): array
    {
        $levels = match ($preset) {
            'viewer' => [AccessLevel::Read],
            'full' => [AccessLevel::Root],
            default => [AccessLevel::Write, AccessLevel::Deploy],
        };

        return [new Grant(AccessScope::Project, $project->uuid, $levels)];
    }

    /**
     * The grant of this project on a member, or null when the member has none
     * (Livewire\Project\Members::memberProjectGrant()).
     */
    private function projectGrant(Project $project, User $member): ?Grant
    {
        foreach (Grant::listFrom($member->pivot->access) as $grant) {
            if ($grant->scope === AccessScope::Project && $grant->uuid === $project->uuid) {
                return $grant;
            }
        }

        return null;
    }

    /**
     * The grants of an invitation: the rows of the access editor, which must target this project, or the grants
     * of the preset when the editor stayed closed.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function validatedProjectGrants(Project $project, string $preset, array $rows): array
    {
        if ($rows === []) {
            return Grant::listToArray($this->projectPresetGrants($project, $preset));
        }

        $grants = SaveTeamMemberAccess::validatedGrants($project->team_id, $rows);
        $this->assertProjectScoped($project, $grants);

        return Grant::listToArray($grants);
    }

    /**
     * @param  list<Grant>  $grants
     */
    private function assertProjectScoped(Project $project, array $grants): void
    {
        foreach ($grants as $index => $grant) {
            if ($grant->scope !== AccessScope::Project || $grant->uuid !== $project->uuid) {
                throw ValidationException::withMessages(["grants.{$index}.targets" => 'The invited member gets access to this project only.']);
            }
        }
    }

    /**
     * MemberAccess::rowsFrom() without the random keys; the editor adds its own.
     *
     * @param  list<Grant>  $grants
     * @return list<array{targets: list<string>, levels: array<string, bool>}>
     */
    private function editorRows(array $grants): array
    {
        return array_map(fn (array $row): array => ['targets' => $row['targets'], 'levels' => $row['levels']], MemberAccess::rowsFrom($grants));
    }

    private function toast(string $type, string $message): JsonResponse
    {
        return response()->json(['toast' => ['type' => $type, 'title' => $type === 'success' ? 'Success' : 'Error', 'description' => e($message)]]);
    }

    private function page(Project $project, ?array $values = null): Response
    {
        return Inertia::render('Project/Edit', [
            'title' => str($project->name)->limit(10).' > Edit | Coolify',
            'project' => [
                'uuid' => $project->uuid,
                'name' => $project->name,
                'description' => $project->description,
                'iconUrl' => $project->icon_path ? project_icon_url($project) : null,
            ],
            'values' => $values,
            'urls' => [
                'update' => route('project.edit.update', ['project_uuid' => $project->uuid], absolute: false),
                'icon' => route('project.icon.store', ['project_uuid' => $project->uuid], absolute: false),
                'destroy' => route('project.destroy', ['project_uuid' => $project->uuid], absolute: false),
            ],
            'members' => $this->members($project),
            'breadcrumbs' => ProjectBreadcrumbs::forProject($project),
        ]);
    }

    /**
     * The page itself with the toast of the action, at the URL of the page that sent the form (for example ?ui=svelte).
     *
     * @param  array{0: 'success'|'error', 1: string}  $toast
     * @param  array<string, mixed>|null  $values
     */
    private function respond(Request $request, Project $project, array $toast, ?array $values = null): Response
    {
        Inertia::flash('toast', ['type' => $toast[0], 'title' => $toast[0] === 'success' ? 'Success' : 'Error', 'description' => e($toast[1])]);
        Inertia::resolveUrlUsing(fn (): string => self::pageUrl($request, route('project.edit', ['project_uuid' => $project->uuid], absolute: false)));

        return $this->page($project, $values);
    }

    /**
     * $path with the query of the page that sent the form (for example ?ui=svelte), so the browser keeps its URL.
     */
    public static function pageUrl(Request $request, string $path): string
    {
        $referer = (string) $request->headers->get('referer');
        $query = parse_url($referer, PHP_URL_HOST) === $request->getHost() ? parse_url($referer, PHP_URL_QUERY) : null;

        return $path.($query ? '?'.$query : '');
    }
}
