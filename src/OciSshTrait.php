<?php

declare(strict_types=1);

namespace Codechap\OciDeploy;

use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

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

    /**
     * Resolve the target IP from the command argument or the config default.
     */
    private function resolveIp(InputInterface $input, OutputInterface $output, OciConfigInterface $config): ?string
    {
        $ip = $input->getArgument('ip');

        if ($ip === null || $ip === '') {
            $ip = $config->prodIp();
            if ($ip === null) {
                $output->writeln('<error>No IP address provided and no default configured in prodIp().</error>');
                return null;
            }
        }

        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $output->writeln("<error>Invalid IPv4 address: {$ip}</error>");
            return null;
        }

        return $ip;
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
