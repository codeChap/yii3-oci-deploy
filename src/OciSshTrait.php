<?php

declare(strict_types=1);

namespace Codechap\OciDeploy;

trait OciSshTrait
{
    private function sshExec(OciConfigInterface $config, string $ip, string $command, bool $sudo = false): string
    {
        $prefix = $sudo ? 'sudo ' : '';
        $cmd = sprintf(
            'ssh -o StrictHostKeyChecking=no -o ConnectTimeout=10 %s@%s %s 2>&1',
            $config->sshUser(),
            escapeshellarg($ip),
            escapeshellarg("{$prefix}{$command}")
        );

        return shell_exec($cmd) ?? '';
    }

    private function sshAs(string $user, string $ip, string $command): string
    {
        $cmd = sprintf(
            'ssh -o StrictHostKeyChecking=no -o ConnectTimeout=10 %s@%s %s 2>&1',
            $user,
            escapeshellarg($ip),
            escapeshellarg($command)
        );

        return shell_exec($cmd) ?? '';
    }

    private function parseOciJson(?string $output): ?array
    {
        if ($output === null) {
            return null;
        }

        $jsonStart = strpos($output, '{');
        if ($jsonStart === false) {
            return null;
        }

        return json_decode(substr($output, $jsonStart), true);
    }
}
