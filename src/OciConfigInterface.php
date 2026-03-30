<?php

declare(strict_types=1);

namespace Codechap\OciDeploy;

interface OciConfigInterface
{
    public function displayName(): string;

    public function domain(): string;

    public function region(): string;

    public function availabilityDomain(): string;

    public function compartmentId(): string;

    public function shape(): string;

    public function ocpus(): int;

    public function memoryGb(): int;

    public function bootVolumeGb(): int;

    public function subnetId(): string;

    public function sshKeyFile(): string;

    public function sshUser(): string;

    public function appUser(): string;

    public function remotePath(): string;

    public function rrVersion(): string;

    public function rrWorkerCommand(): string;

    /**
     * Whether www is the canonical hostname.
     * true  = redirect bare domain -> www
     * false = redirect www -> bare domain
     */
    public function canonicalWww(): bool;

    /**
     * @return list<string>
     */
    public function rsyncExcludes(): array;

    public function buildEnvContent(): string;

    /**
     * Systemd service dependency, e.g. 'mariadb.service'.
     * Return null if no database dependency.
     */
    public function systemdRequires(): ?string;

    public function localProjectPath(): string;

    public function cloudInitPath(): string;

    public function rrProdConfigPath(): string;

    public function resolveOciBin(): ?string;

    public function resolveSshKeyPath(): string;

    /**
     * Production server IP address.
     * Used as the default when no IP argument is provided to deploy commands.
     * Return null if no default is configured.
     */
    public function prodIp(): ?string;
}
