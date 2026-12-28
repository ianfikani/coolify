<?php

namespace App\Livewire\Project;

use App\Actions\Team\CreateTeamInvitation;
use App\Actions\Team\RevokeTeamInvitation;
use App\Enums\AccessLevel;
use App\Enums\AccessScope;
use App\Models\Project;
use App\Models\TeamInvitation;
use App\Models\User;
use App\Services\Access\AccessResolver;
use App\Services\Access\Grant;
use Illuminate\Contracts\View\View;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Support\Collection;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * The members of one project: the team members with a grant on it, the pending project
 * invitations, and the invite form.
 *
 * A project invitation joins the user to the team as a `member` and stores its grants in
 * `team_user.access`, scoped to this project only, so the invited user opens this project and
 * nothing else of the team. The invite form reuses `CreateTeamInvitation`, the same action behind
 * the team members page. Team admins and owners see this page (`manageMembers` on the project);
 * the project members themselves are confined by `ProjectScopeGuard`.
 */
class Members extends Component
{
    use AuthorizesRequests;

    public Project $project;

    public string $email = '';

    /**
     * Access preset of the invited member: `viewer`, `developer`, or `full`.
     */
    public string $preset = 'developer';

    /**
     * Grants set by the access editor. Empty means the preset grants.
     *
     * @var list<array{scope: string, uuid: string|null, levels: list<string>}>
     */
    public array $grants = [];

    public function mount(string $project_uuid)
    {
        try {
            $this->project = Project::where('team_id', currentTeam()->id)->where('uuid', $project_uuid)->firstOrFail();
            $this->authorize('manageMembers', $this->project);
        } catch (\Throwable $e) {
            return handleError($e, $this);
        }
    }

    /**
     * @param  list<array{scope: string, uuid: string|null, levels: list<string>}>  $access
     */
    #[On('invitation-access-chosen')]
    public function setGrants(array $access): void
    {
        $this->grants = Grant::listToArray(Grant::listFrom($access));
    }

    public function inviteViaEmail()
    {
        $this->invite(sendEmail: true);
    }

    public function inviteViaLink()
    {
        $this->invite(sendEmail: false);
    }

    private function invite(bool $sendEmail)
    {
        try {
            $this->authorize('manageMembers', $this->project);
            $this->validate([
                'email' => 'required|email',
                'preset' => ['required', 'in:viewer,developer,full'],
            ]);

            $this->email = strtolower($this->email);
            $error = CreateTeamInvitation::run(
                $this->project->team,
                auth()->user(),
                $this->email,
                'member',
                $this->grants !== [] ? $this->grants : Grant::listToArray($this->presetGrants()),
                $sendEmail,
                $this->project,
            );
            if ($error !== null) {
                return handleError(livewire: $this, customErrorMessage: $error);
            }

            $this->email = '';
            $this->grants = [];
            $this->dispatch('success', $sendEmail ? 'Invitation sent via email.' : 'Invitation link generated.');
        } catch (\Throwable $e) {
            return handleError(error: $e, livewire: $this, customErrorMessage: CreateTeamInvitation::errorMessage($e));
        }
    }

    /**
     * The grants of the selected preset, all scoped to this project.
     *
     * @return list<Grant>
     */
    private function presetGrants(): array
    {
        $levels = match ($this->preset) {
            'viewer' => [AccessLevel::Read],
            'full' => [AccessLevel::Root],
            default => [AccessLevel::Write, AccessLevel::Deploy],
        };

        return [new Grant(AccessScope::Project, $this->project->uuid, $levels)];
    }

    /**
     * The grants the access editor opens with: the chosen ones, or the preset of the current selection.
     *
     * @return list<array{scope: string, uuid: string|null, levels: list<string>}>
     */
    public function editorAccess(): array
    {
        return $this->grants !== [] ? $this->grants : Grant::listToArray($this->presetGrants());
    }

    public function revokeInvitation(int $invitationId)
    {
        try {
            $this->authorize('manageMembers', $this->project);

            // Scope the lookup to this project, so a project admin cannot revoke an invitation of the team
            // or of another project.
            $invitation = TeamInvitation::where('team_id', $this->project->team_id)
                ->where('project_id', $this->project->id)
                ->findOrFail($invitationId);
            RevokeTeamInvitation::run($this->project->team, $invitation->id);
            $this->dispatch('success', 'Invitation revoked.');
        } catch (\Exception) {
            return $this->dispatch('error', 'Invitation not found.');
        }
    }

    /**
     * Remove one member from this project by dropping its grant. The other grants of the member
     * stay, and a member without grants left keeps the team membership with no access.
     */
    public function removeMember(int $userId)
    {
        try {
            $this->authorize('manageMembers', $this->project);

            $team = $this->project->team;
            $member = $team->members()->whereKey($userId)->firstOrFail();
            $memberName = $member->name;
            $remaining = array_values(array_filter(
                Grant::listFrom($member->pivot->access),
                fn (Grant $grant): bool => ! ($grant->scope === AccessScope::Project && $grant->uuid === $this->project->uuid),
            ));
            $team->members()->updateExistingPivot($userId, ['access' => json_encode(Grant::listToArray($remaining))]);
            app(AccessResolver::class)->flush();

            auditLog('ui.project_member.removed', [
                'team_id' => $team->id,
                'project_id' => $this->project->id,
                'project_uuid' => $this->project->uuid,
                'member_id' => $member->id,
                'member_name' => $memberName,
                'access' => Grant::listToArray($remaining),
            ]);
            $this->dispatch('success', "{$memberName} no longer has access to {$this->project->name}.");
        } catch (\Exception) {
            return $this->dispatch('error', 'Member not found.');
        }
    }

    public function render(): View
    {
        $team = $this->project->team;

        /** @var Collection<int, User> $projectMembers */
        $projectMembers = $team->members
            ->filter(fn (User $member): bool => $this->memberProjectGrant($member) !== null)
            ->values();

        return view('livewire.project.members', [
            'project' => $this->project,
            'projectMembers' => $projectMembers,
            'invitations' => TeamInvitation::where('team_id', $this->project->team_id)
                ->where('project_id', $this->project->id)
                ->latest()
                ->get(),
        ]);
    }

    /**
     * The grant of this project on a member, or null when the member has none.
     */
    private function memberProjectGrant(User $member): ?Grant
    {
        foreach (Grant::listFrom($member->pivot->access) as $grant) {
            if ($grant->scope === AccessScope::Project && $grant->uuid === $this->project->uuid) {
                return $grant;
            }
        }

        return null;
    }
}
