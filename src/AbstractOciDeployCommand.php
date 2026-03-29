<?php

declare(strict_types=1);

namespace Codechap\OciDeploy;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

abstract class AbstractOciDeployCommand extends Command
{
    use OciSshTrait;

    public function __construct(
        protected readonly OciConfigInterface $config,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('ip', InputArgument::REQUIRED, 'IP address of the server')
            ->addOption('skip-composer', null, InputOption::VALUE_NONE, 'Skip composer install');
    }

    /**
     * Hook for project-specific deploy steps after core deploy completes.
     * Override in your project to add steps like Tailwind builds, etc.
     */
    protected function afterCoreDeploy(OutputInterface $output, string $ip): int
    {
        return Command::SUCCESS;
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
        $output->writeln(sprintf('<info>%s Deploy</info>', $config->displayName()));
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
        $excludeArgs = implode(' ', array_map(fn($e) => "--exclude='{$e}'", $config->rsyncExcludes()));
        $rsyncCmd = sprintf(
            "rsync -r --delete -e 'ssh -o StrictHostKeyChecking=no' %s %s %s@%s:%s 2>&1",
            $excludeArgs,
            $config->localProjectPath(),
            $appUser,
            $ip,
            $remotePath
        );
        $rsyncOutput = [];
        $rsyncReturn = null;
        exec($rsyncCmd, $rsyncOutput, $rsyncReturn);
        if ($rsyncReturn !== 0) {
            $output->writeln('<error>FAILED</error>');
            $output->writeln(implode("\n", $rsyncOutput));
            return Command::FAILURE;
        }
        $output->writeln('<info>OK</info>');

        // 3. Deploy production RoadRunner config
        $output->write(' * Deploying production config. ');
        $rrProdConfig = $config->rrProdConfigPath();
        if (file_exists($rrProdConfig)) {
            $scpCmd = sprintf(
                "scp -o StrictHostKeyChecking=no %s %s@%s:%s/.rr.yaml 2>&1",
                escapeshellarg($rrProdConfig),
                $appUser,
                $ip,
                $remotePath
            );
            exec($scpCmd);
        }
        $output->writeln('<info>OK</info>');

        // 4. Composer install
        if (!$input->getOption('skip-composer')) {
            $output->write(' * Running composer install. ');
            $composerOutput = $this->sshAs($appUser, $ip, "cd {$remotePath} && composer install --no-dev --optimize-autoloader --no-interaction 2>&1");
            if (str_contains($composerOutput, 'Fatal error') || str_contains($composerOutput, 'failed')) {
                $output->writeln('<error>FAILED</error>');
                $output->writeln($composerOutput);
                return Command::FAILURE;
            }
            $output->writeln('<info>OK</info>');
        }

        // 5. Project-specific deploy steps
        $hookResult = $this->afterCoreDeploy($output, $ip);
        if ($hookResult !== Command::SUCCESS) {
            return $hookResult;
        }

        // 6. Clear route cache
        $output->write(' * Clearing route cache. ');
        $this->sshAs($appUser, $ip, "rm -f {$remotePath}/runtime/cache/ro/routes-cache.bin");
        $output->writeln('<info>OK</info>');

        // 7. Restart RoadRunner (stop → kill orphan workers → start)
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

        // 8. Verify site
        $output->write(' * Verifying site. ');
        $domain = $config->canonicalWww() ? 'www.' . $config->domain() : $config->domain();
        $headers = shell_exec("curl -sI http://{$ip} -H 'Host: {$domain}' --connect-timeout 10 2>&1") ?? '';
        if (str_contains($headers, '200 OK') || str_contains($headers, '301') || str_contains($headers, '302')) {
            $output->writeln('<info>OK</info>');
        } else {
            $output->writeln('<comment>WARNING (site may not be responding yet)</comment>');
        }

        $output->writeln('');
        $output->writeln('<info>Deploy complete!</info>');
        $output->writeln('');

        return Command::SUCCESS;
    }
}
