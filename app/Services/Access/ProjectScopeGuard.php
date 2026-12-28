<?php

namespace App\Services\Access;

use App\Enums\AccessLevel;
use App\Models\Team;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * Keeps a member whose access stops at one project from escaping it through the deployment surface.
 *
 * A project-scoped member can write Compose files and mounts of the project. A Compose file can
 * bind-mount the Docker socket, any host file, or run a privileged container, and each of those
 * hands the member the host. The guard therefore confines the deployment surface of a member who
 * does not have write on the whole team:
 *
 * - bind mounts of Compose files must stay under the Coolify data directories,
 * - host file mounts and volumes of the storage pages must stay under those directories too,
 * - build contexts must be relative or under those directories,
 * - and privileged containers are rejected.
 *
 * Owners, admins, and members with team-wide write already deploy everywhere in the team, so they
 * pass unchanged. The check runs in the shared actions both UIs go through, where the acting user
 * is known: `FillApplicationGeneralSettings`, `SaveServiceStack`, `CreateComposeService`, and the
 * `AddFileMount`, `AddDirectoryMount`, and `AddHostFileMount` actions. A Compose file from a
 * repository is checked at deploy time by `validateDockerComposeForInjection`, and API tokens carry
 * their own scopes (see `RequiresDeployForOutsideHostPaths`).
 */
class ProjectScopeGuard
{
    /**
     * Host directories a project-scoped member may mount. `base_configuration_dir()` is the data
     * directory of the installation; `/etc/coolify` is the configuration directory of older ones.
     *
     * @var list<string>
     */
    private const ALLOWED_HOST_ROOTS = ['/data/coolify', '/etc/coolify'];

    /**
     * True when the acting user is a member of the team without team-wide write, so their Compose
     * files and mounts stay confined to the Coolify directories.
     */
    public function restricts(Team|int $team, ?User $user = null): bool
    {
        $user ??= auth()->user();
        if (is_null($user)) {
            return false;
        }

        $teamId = $team instanceof Team ? $team->id : $team;
        if (! $user->teams->contains('id', $teamId)) {
            return false;
        }

        return ! app(AccessResolver::class)->allowsTeamWide($user, AccessLevel::Write, $teamId);
    }

    /**
     * The team of a resource (application, service, or standalone database), which owns it through
     * its environment and project, the way the models resolve their team.
     */
    public static function teamOfResource(Model $resource): int
    {
        return (int) data_get($resource, 'environment.project.team_id');
    }

    /**
     * Confine every host path of a Compose file to the Coolify directories for a restricted member.
     *
     * @throws \Exception When the Compose file binds a host path outside the directories, builds
     *                    from one, or runs a privileged container.
     */
    public function assertComposeAllowed(string $compose, Team|int $team, ?User $user = null): void
    {
        if (! $this->restricts($team, $user)) {
            return;
        }

        // The injection validator runs before this and already requires a `services` section.
        $services = data_get(parseDockerComposeYaml($compose), 'services');
        if (! is_array($services)) {
            return;
        }

        foreach ($services as $serviceName => $serviceConfig) {
            if (! is_array($serviceConfig)) {
                continue;
            }

            foreach ((array) ($serviceConfig['volumes'] ?? []) as $volume) {
                $this->assertVolumeAllowed((string) $serviceName, $volume, $team, $user);
            }

            $build = $serviceConfig['build'] ?? null;
            $context = is_array($build) ? ($build['context'] ?? null) : $build;
            if (is_string($context) && str_starts_with($context, '/')) {
                $this->assertHostPathAllowed($context, $team, $user, "build context of service {$serviceName}");
            }

            if (($serviceConfig['privileged'] ?? false) === true) {
                throw new \Exception(
                    "Service {$serviceName} is privileged. A member with access to a single project cannot run privileged ".
                    'containers, because they can write to the host through them.'
                );
            }
        }
    }

    private function assertVolumeAllowed(string $serviceName, mixed $volume, Team|int $team, ?User $user): void
    {
        if (is_string($volume)) {
            // String format: "source:target" or "source:target:mode". A source without a leading
            // slash names a Docker volume; one with it is a host bind mount.
            $source = explode(':', $volume, 2)[0];
            if (str_starts_with($source, '/')) {
                $this->assertHostPathAllowed($source, $team, $user, "host bind mount of service {$serviceName}");
            }

            return;
        }

        if (! is_array($volume)) {
            return;
        }

        // Long syntax: only `bind` mounts read a host path; `volume` reads a named volume.
        if (($volume['type'] ?? 'bind') === 'volume') {
            return;
        }

        $source = $volume['source'] ?? null;
        if (is_string($source) && str_starts_with($source, '/')) {
            $this->assertHostPathAllowed($source, $team, $user, "host bind mount of service {$serviceName}");
        }
    }

    /**
     * Assert a host path stays inside a Coolify data directory.
     *
     * @throws \Exception
     */
    public function assertHostPathAllowed(string $hostPath, Team|int $team, ?User $user = null, string $context = 'host path'): void
    {
        if (! $this->restricts($team, $user)) {
            return;
        }

        $path = normalizeUnixPath(trim($hostPath));
        foreach (self::ALLOWED_HOST_ROOTS as $root) {
            if ($path === $root || str_starts_with($path, $root.'/')) {
                return;
            }
        }

        throw new \Exception(
            "Invalid {$context}: {$path} is outside the Coolify directories. A member with access to a single ".
            'project can only mount host paths under '.implode(' or ', self::ALLOWED_HOST_ROOTS).
            ', not the Docker socket or arbitrary host files.'
        );
    }
}
