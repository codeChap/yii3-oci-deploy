<?php

declare(strict_types=1);

namespace Codechap\OciDeploy;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ConfirmationQuestion;

abstract class AbstractOciSetupCommand extends Command
{
    use OciSshTrait;

    public function __construct(
        protected readonly OciConfigInterface $config,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('ip', InputArgument::REQUIRED, 'IP address of the new instance');
    }

    /**
     * Hook for project-specific setup steps after core setup completes.
     * Override in your project to add steps like DB migrations, Tailwind builds, etc.
     */
    protected function afterCoreSetup(OutputInterface $output, string $ip): int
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
        $remotePath = $config->remotePath();
        $appUser = $config->appUser();
        $displayName = $config->displayName();
        $serviceName = strtolower($displayName) . '-rr';

        $output->writeln('');
        $output->writeln(sprintf('<info>%s Instance Setup</info>', $displayName));
        $output->writeln(str_repeat('-', 50));
        $output->writeln('');
        $output->writeln(sprintf('  <comment>%-14s</comment> %s', 'Target', $ip));
        $output->writeln(sprintf('  <comment>%-14s</comment> %s', 'Remote path', $remotePath));
        $output->writeln('');

        /** @var \Symfony\Component\Console\Helper\QuestionHelper $helper */
        $helper = $this->getHelper('question');
        $question = new ConfirmationQuestion('Set up this instance? [y/N] ', false);
        if (!$helper->ask($input, $output, $question)) {
            $output->writeln('<comment>Cancelled.</comment>');
            return Command::SUCCESS;
        }

        $output->writeln('');

        // 1. Verify SSH
        $output->write(' * Checking SSH access. ');
        $check = $this->sshExec($config, $ip, 'echo ok');
        if (trim($check) !== 'ok') {
            $output->writeln('<error>FAILED</error>');
            $output->writeln("<error>Cannot SSH to {$config->sshUser()}@{$ip}</error>");
            return Command::FAILURE;
        }
        $output->writeln('<info>OK</info>');

        // 2. Wait for cloud-init
        $output->write(' * Waiting for cloud-init');
        $logFile = '/var/log/cloud-init-' . strtolower($displayName) . '.log';
        $maxWait = 600;
        $waited = 0;
        $complete = false;
        while ($waited < $maxWait) {
            $log = $this->sshExec($config, $ip, "grep 'cloud-init completed' {$logFile} 2>/dev/null", true);
            if (str_contains($log, 'cloud-init completed')) {
                $complete = true;
                break;
            }
            $output->write('.');
            sleep(15);
            $waited += 15;
        }
        if (!$complete) {
            $output->writeln(" <error>FAILED (timed out after {$maxWait}s)</error>");
            return Command::FAILURE;
        }
        $output->writeln(' <info>OK</info>');

        // 3. SSH keys for app user
        $output->write(" * Setting up {$appUser} SSH keys. ");
        $this->sshExec($config, $ip, "bash -c 'mkdir -p /home/{$appUser}/.ssh && cp /home/ubuntu/.ssh/authorized_keys /home/{$appUser}/.ssh/authorized_keys && chown -R {$appUser}:{$appUser} /home/{$appUser}/.ssh && chmod 700 /home/{$appUser}/.ssh && chmod 600 /home/{$appUser}/.ssh/authorized_keys'", true);
        $verify = $this->sshAs($appUser, $ip, 'echo ok');
        if (trim($verify) !== 'ok') {
            $output->writeln('<error>FAILED</error>');
            return Command::FAILURE;
        }
        $output->writeln('<info>OK</info>');

        // 4. Rsync code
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

        // 5. Download RoadRunner binary (aarch64)
        $output->write(' * Downloading RoadRunner binary. ');
        $rrVersion = $config->rrVersion();
        $rrUrl = "https://github.com/roadrunner-server/roadrunner/releases/download/v{$rrVersion}/roadrunner-{$rrVersion}-linux-arm64.tar.gz";
        $rrCmd = "cd /tmp && curl -sL '{$rrUrl}' -o rr.tar.gz && tar -xzf rr.tar.gz && mv roadrunner-{$rrVersion}-linux-arm64/rr {$remotePath}/rr && chmod +x {$remotePath}/rr && rm -rf rr.tar.gz roadrunner-{$rrVersion}-linux-arm64";
        $rrResult = $this->sshAs($appUser, $ip, $rrCmd);
        $rrCheck = trim($this->sshAs($appUser, $ip, "test -x {$remotePath}/rr && echo ok"));
        if ($rrCheck !== 'ok') {
            $output->writeln('<error>FAILED</error>');
            $output->writeln($rrResult);
            return Command::FAILURE;
        }
        $output->writeln('<info>OK</info>');

        // 6. Fix ownership
        $output->write(' * Fixing file ownership. ');
        $this->sshExec($config, $ip, "chown -R {$appUser}:{$appUser} {$remotePath} && chmod 2775 {$remotePath}/runtime", true);
        $output->writeln('<info>OK</info>');

        // 7. Composer install
        $output->write(' * Running composer install. ');
        $composerOutput = $this->sshAs($appUser, $ip, "cd {$remotePath} && composer install --no-dev --optimize-autoloader --no-interaction 2>&1");
        if (str_contains($composerOutput, 'Fatal error') || str_contains($composerOutput, 'failed')) {
            $output->writeln('<error>FAILED</error>');
            $output->writeln($composerOutput);
            return Command::FAILURE;
        }
        $output->writeln('<info>OK</info>');

        // 8. Deploy environment config
        $output->write(' * Deploying environment config. ');
        $envContent = $config->buildEnvContent();
        $envDir = '/etc/' . strtolower($displayName);
        $escapedEnv = str_replace("'", "'\\''", $envContent);
        $this->sshExec($config, $ip, "bash -c 'mkdir -p {$envDir} && echo \"{$escapedEnv}\" > {$envDir}/env && chmod 640 {$envDir}/env && chown root:{$appUser} {$envDir}/env'", true);
        $this->sshAs($appUser, $ip, "cat > {$remotePath}/.env << 'ENVEOF'\n{$envContent}\nENVEOF");
        $output->writeln('<info>OK</info>');

        // 9. Deploy production RoadRunner config
        $output->write(' * Deploying production RoadRunner config. ');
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

        // 10. Create RoadRunner systemd service
        $output->write(' * Setting up RoadRunner service. ');
        $afterLine = 'After=network.target';
        $requiresLine = '';
        if ($config->systemdRequires() !== null) {
            $afterLine .= ' ' . $config->systemdRequires();
            $requiresLine = "\nRequires={$config->systemdRequires()}";
        }

        $serviceUnit = <<<UNIT
[Unit]
Description={$displayName} RoadRunner
{$afterLine}{$requiresLine}

[Service]
User={$appUser}
Group={$appUser}
WorkingDirectory={$remotePath}
EnvironmentFile={$envDir}/env
ExecStart={$remotePath}/rr serve -c .rr.yaml
KillMode=mixed
Restart=on-failure
RestartSec=5
StandardOutput=journal
StandardError=journal

[Install]
WantedBy=multi-user.target
UNIT;

        $escapedUnit = str_replace("'", "'\\''", $serviceUnit);
        $this->sshExec($config, $ip, sprintf(
            'bash -c %s',
            escapeshellarg("echo '{$escapedUnit}' > /etc/systemd/system/{$serviceName}.service && systemctl daemon-reload && systemctl enable {$serviceName} && systemctl start {$serviceName}")
        ), true);

        $serviceCheck = trim($this->sshExec($config, $ip, "systemctl is-active {$serviceName} 2>&1", true));
        if ($serviceCheck === 'active') {
            $output->writeln('<info>OK</info>');
        } else {
            $output->writeln('<comment>WARNING (service may not be active yet)</comment>');
        }

        // 11. Clear route cache
        $this->sshAs($appUser, $ip, "rm -f {$remotePath}/runtime/cache/ro/routes-cache.bin");

        // 12. Project-specific setup steps
        $hookResult = $this->afterCoreSetup($output, $ip);
        if ($hookResult !== Command::SUCCESS) {
            return $hookResult;
        }

        // 13. Verify site
        $output->write(' * Verifying site. ');
        $domain = $config->canonicalWww() ? 'www.' . $config->domain() : $config->domain();
        $headers = shell_exec("curl -sI http://{$ip} -H 'Host: {$domain}' --connect-timeout 10 2>&1") ?? '';
        if (str_contains($headers, '200 OK') || str_contains($headers, '301') || str_contains($headers, '302')) {
            $output->writeln('<info>OK</info>');
        } else {
            $output->writeln('<comment>WARNING (site may not be responding yet)</comment>');
        }

        // Summary
        $output->writeln('');
        $output->writeln('<info>Setup complete!</info>');
        $output->writeln(str_repeat('-', 50));
        $output->writeln(sprintf('  <comment>%-14s</comment> <info>http://%s</info>', 'URL', $ip));
        $output->writeln('');
        $output->writeln('<info>Next steps:</info>');
        $output->writeln("  1. Update DNS: A record for {$config->domain()} -> {$ip}");
        $output->writeln("  2. Update DNS: A record for www.{$config->domain()} -> {$ip}");
        $output->writeln("  3. php yii oci:ssl {$ip}");
        $output->writeln('');

        return Command::SUCCESS;
    }
}
