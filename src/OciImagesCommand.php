<?php

declare(strict_types=1);

namespace Codechap\OciDeploy;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'oci:images', description: 'List available Ubuntu ARM images in OCI')]
final class OciImagesCommand extends Command
{
    use OciSshTrait;

    public function __construct(
        private readonly OciConfigInterface $config,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $oci = $this->config->resolveOciBin();
        if ($oci === null) {
            $output->writeln('<error>OCI CLI not found. Install from: https://docs.oracle.com/en-us/iaas/Content/API/SDKDocs/cliinstall.htm</error>');
            return Command::FAILURE;
        }

        $output->writeln('');
        $output->writeln('<info>Fetching Ubuntu ARM images...</info>');

        $cmd = sprintf(
            '%s compute image list --compartment-id %s --shape %s --operating-system "Canonical Ubuntu" --sort-by TIMECREATED --sort-order DESC --limit 10 2>/dev/null',
            $oci,
            escapeshellarg($this->config->compartmentId()),
            escapeshellarg($this->config->shape())
        );

        $result = $this->parseOciJson(shell_exec($cmd));

        if (!$result || empty($result['data'])) {
            $output->writeln('<error>Failed to fetch images.</error>');
            return Command::FAILURE;
        }

        $output->writeln('');
        $output->writeln(sprintf('  <comment>%-55s</comment> OCID', 'Image Name'));
        $output->writeln('  ' . str_repeat('-', 110));

        foreach ($result['data'] as $image) {
            $name = $image['display-name'] ?? 'Unknown';
            $id = $image['id'] ?? '';
            $output->writeln(sprintf('  <info>%-55s</info> <comment>%s</comment>', $name, $id));
        }

        $output->writeln('');

        return Command::SUCCESS;
    }
}
