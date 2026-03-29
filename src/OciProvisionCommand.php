<?php

declare(strict_types=1);

namespace Codechap\OciDeploy;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ConfirmationQuestion;

#[AsCommand(name: 'oci:provision', description: 'Provision a new OCI instance')]
final class OciProvisionCommand extends Command
{
    use OciSshTrait;

    public function __construct(
        private readonly OciConfigInterface $config,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('name', null, InputOption::VALUE_OPTIONAL, 'Display name for the instance')
            ->addOption('image-id', null, InputOption::VALUE_OPTIONAL, 'OCI image OCID (use oci:images to list)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $config = $this->config;

        $oci = $config->resolveOciBin();
        if ($oci === null) {
            $output->writeln('<error>OCI CLI not found. Install from: https://docs.oracle.com/en-us/iaas/Content/API/SDKDocs/cliinstall.htm</error>');
            return Command::FAILURE;
        }

        $configPath = getenv('HOME') . '/.oci/config';
        if (!file_exists($configPath)) {
            $output->writeln('<error>OCI CLI not configured. Run: oci setup config</error>');
            return Command::FAILURE;
        }

        $displayName = $input->getOption('name') ?? $config->displayName() . '-' . date('Ymd-His');
        $imageId = $input->getOption('image-id');

        if ($imageId === null) {
            $output->writeln('<error>Image ID required. Run "php yii oci:images" to list available images, then pass --image-id=<OCID></error>');
            return Command::FAILURE;
        }

        $sshKeyFile = $config->resolveSshKeyPath();
        if (!file_exists($sshKeyFile)) {
            $output->writeln("<error>SSH public key not found: {$sshKeyFile}</error>");
            return Command::FAILURE;
        }

        $cloudInitFile = $config->cloudInitPath();
        if (!file_exists($cloudInitFile)) {
            $output->writeln("<error>Cloud-init script not found: {$cloudInitFile}</error>");
            return Command::FAILURE;
        }

        $output->writeln('');
        $output->writeln(sprintf('<info>Provision New %s Instance</info>', $config->displayName()));
        $output->writeln(str_repeat('-', 50));
        $output->writeln('');

        $rows = [
            ['Name', $displayName],
            ['Shape', $config->shape()],
            ['OCPUs', (string) $config->ocpus()],
            ['Memory', $config->memoryGb() . ' GB'],
            ['Boot Volume', $config->bootVolumeGb() . ' GB'],
            ['Region', $config->region()],
            ['SSH Key', $sshKeyFile],
            ['Cloud-init', $cloudInitFile],
        ];

        foreach ($rows as [$label, $value]) {
            $output->writeln(sprintf('  <comment>%-14s</comment> %s', $label, $value));
        }

        $output->writeln('');
        $output->writeln('<comment>WARNING: Ensure OCI Security List has ingress rules for ports 80, 443.</comment>');
        $output->writeln('');

        /** @var \Symfony\Component\Console\Helper\QuestionHelper $helper */
        $helper = $this->getHelper('question');
        $question = new ConfirmationQuestion('Proceed with provisioning? [y/N] ', false);
        if (!$helper->ask($input, $output, $question)) {
            $output->writeln('<comment>Cancelled.</comment>');
            return Command::SUCCESS;
        }

        $output->writeln('');

        // Launch instance
        $output->write(' * Launching instance. ');

        $shapeConfig = json_encode([
            'ocpus' => $config->ocpus(),
            'memoryInGBs' => $config->memoryGb(),
        ]);

        $cmd = sprintf(
            '%s compute instance launch'
            . ' --compartment-id %s'
            . ' --availability-domain %s'
            . ' --shape %s'
            . ' --shape-config %s'
            . ' --image-id %s'
            . ' --subnet-id %s'
            . ' --assign-public-ip true'
            . ' --display-name %s'
            . ' --ssh-authorized-keys-file %s'
            . ' --boot-volume-size-in-gbs %d'
            . ' --user-data-file %s'
            . ' --wait-for-state RUNNING'
            . ' --wait-interval-seconds 10'
            . ' 2>&1',
            $oci,
            escapeshellarg($config->compartmentId()),
            escapeshellarg($config->availabilityDomain()),
            escapeshellarg($config->shape()),
            escapeshellarg($shapeConfig),
            escapeshellarg($imageId),
            escapeshellarg($config->subnetId()),
            escapeshellarg($displayName),
            escapeshellarg($sshKeyFile),
            $config->bootVolumeGb(),
            escapeshellarg($cloudInitFile)
        );

        $launchOutput = shell_exec($cmd);
        $result = $this->parseOciJson($launchOutput);

        if (!$result || !isset($result['data']['id'])) {
            $output->writeln('<error>FAILED</error>');
            $output->writeln('<error>Failed to launch instance:</error>');
            $output->writeln($launchOutput ?? '');
            return Command::FAILURE;
        }

        $instanceId = $result['data']['id'];
        $output->writeln('<info>OK</info>');

        // Get public IP
        $output->write(' * Retrieving public IP. ');

        $vnicCmd = sprintf(
            '%s compute instance list-vnics --instance-id %s 2>&1',
            $oci,
            escapeshellarg($instanceId)
        );

        $vnicResult = $this->parseOciJson(shell_exec($vnicCmd));
        $publicIp = $vnicResult['data'][0]['public-ip'] ?? 'N/A';

        $output->writeln('<info>OK</info>');

        // Summary
        $domain = $config->domain();
        $output->writeln('');
        $output->writeln('<info>Instance provisioned successfully!</info>');
        $output->writeln(str_repeat('-', 50));

        $summary = [
            ['Instance ID', $instanceId],
            ['Public IP', $publicIp],
            ['SSH', "ssh ubuntu@{$publicIp}"],
        ];

        foreach ($summary as [$label, $value]) {
            $output->writeln(sprintf('  <comment>%-14s</comment> <info>%s</info>', $label, $value));
        }

        $output->writeln('');
        $output->writeln('<info>Next steps:</info>');
        $output->writeln('  1. Wait for cloud-init to complete (~5 minutes)');
        $output->writeln("  2. php yii oci:setup {$publicIp}");
        $output->writeln("  3. Update DNS: A record for {$domain} -> {$publicIp}");
        $output->writeln("  4. php yii oci:ssl {$publicIp}");
        $output->writeln('');

        return Command::SUCCESS;
    }
}
