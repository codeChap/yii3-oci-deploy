<?php

declare(strict_types=1);

namespace Codechap\OciDeploy;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'oci:update', description: 'Push code changes (no composer, no rebuild)')]
final class OciUpdateCommand extends Command
{
    use OciSshTrait;

    public function __construct(
        private readonly OciConfigInterface $config,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('ip', InputArgument::REQUIRED, 'IP address of the server');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $ip = $input->getArgument('ip');

        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $output->writeln("<error>Invalid IPv4 address: {$ip}</error>");
            return Command::FAILURE;
        }

        $config = $this->config;
        $appUser = $config->appUser();
        $remotePath = $config->remotePath();
        $serviceName = strtolower($config->displayName()) . '-rr';

        $output->writeln('');
        $output->writeln(sprintf('<info>%s Update</info>', $config->displayName()));
        $output->writeln(str_repeat('-', 50));
        $output->writeln('');

        // 1. Verify SSH
        $output->write(' * Checking SSH access. ');
        $check = $this->sshAs($appUser, $ip, 'echo ok');
        if (trim($check) !== 'ok') {
            $output->writeln('<error>FAILED</error>');
            $output->writeln("<error>Cannot SSH to {$appUser}@{$ip}</error>");
            return Command::FAILURE;
        }
        $output->writeln('<info>OK</info>');

        // 2. Rsync code
        $output->write(' * Syncing code. ');
        if ($this->rsyncCode($config, $appUser, $ip) !== 0) {
            $output->writeln('<error>FAILED</error>');
            return Command::FAILURE;
        }
        $output->writeln('<info>OK</info>');

        // 3. Deploy production RoadRunner config
        $output->write(' * Deploying production config. ');
        $this->deployRrConfig($config, $appUser, $ip);
        $output->writeln('<info>OK</info>');

        // 4. Clear route cache
        $output->write(' * Clearing route cache. ');
        $this->sshAs($appUser, $ip, "rm -f {$remotePath}/runtime/cache/ro/routes-cache.bin");
        $output->writeln('<info>OK</info>');

        // 5. Restart RoadRunner (stop → kill orphan workers → start)
        $output->write(' * Restarting RoadRunner. ');
        $workerCmd = $config->rrWorkerCommand();
        $this->sshExec($config, $ip, "systemctl stop {$serviceName}", true);
        $this->sshExec($config, $ip, "pkill -9 -f \"{$workerCmd}\" 2>/dev/null; true", true);
        sleep(1);
        $this->sshExec($config, $ip, "systemctl start {$serviceName}", true);
        sleep(3);
        $serviceCheck = trim($this->sshExec($config, $ip, "systemctl is-active {$serviceName} 2>&1", true));
        if ($serviceCheck === 'active') {
            $output->writeln('<info>OK</info>');
        } else {
            $output->writeln('<comment>WARNING (service may not be active yet)</comment>');
        }

        // 6. Verify site
        $output->write(' * Verifying site. ');
        $this->verifySite($config, $ip, $output);

        $output->writeln('');
        $output->writeln('<info>Update complete!</info>');
        $output->writeln('');

        return Command::SUCCESS;
    }

    private function rsyncCode(OciConfigInterface $config, string $appUser, string $ip): int
    {
        $excludeArgs = implode(' ', array_map(fn($e) => "--exclude='{$e}'", $config->rsyncExcludes()));
        $rsyncCmd = sprintf(
            "rsync -r --delete -e 'ssh -o StrictHostKeyChecking=no' %s %s %s@%s:%s 2>&1",
            $excludeArgs,
            $config->localProjectPath(),
            $appUser,
            $ip,
            $config->remotePath()
        );
        $rsyncOutput = [];
        $rsyncReturn = null;
        exec($rsyncCmd, $rsyncOutput, $rsyncReturn);

        return $rsyncReturn ?? 1;
    }

    private function deployRrConfig(OciConfigInterface $config, string $appUser, string $ip): void
    {
        $rrProdConfig = $config->rrProdConfigPath();
        if (file_exists($rrProdConfig)) {
            $scpCmd = sprintf(
                "scp -o StrictHostKeyChecking=no %s %s@%s:%s/.rr.yaml 2>&1",
                escapeshellarg($rrProdConfig),
                $appUser,
                $ip,
                $config->remotePath()
            );
            exec($scpCmd);
        }
    }

    private function verifySite(OciConfigInterface $config, string $ip, OutputInterface $output): void
    {
        $domain = $config->canonicalWww() ? 'www.' . $config->domain() : $config->domain();
        $headers = shell_exec("curl -sI http://{$ip} -H 'Host: {$domain}' --connect-timeout 10 2>&1") ?? '';
        if (str_contains($headers, '200 OK') || str_contains($headers, '301') || str_contains($headers, '302')) {
            $output->writeln('<info>OK</info>');
        } else {
            $output->writeln('<comment>WARNING (site may not be responding yet)</comment>');
        }
    }
}
