<?php

declare(strict_types=1);

namespace Codechap\OciDeploy;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'oci:ssl', description: 'Obtain SSL cert and configure Nginx HTTPS')]
final class OciSslCommand extends Command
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
        $domain = $config->domain();

        $output->writeln('');
        $output->writeln('<info>SSL Certificate Setup</info>');
        $output->writeln(str_repeat('-', 50));
        $output->writeln('');
        $output->writeln(sprintf('  <comment>%-14s</comment> %s', 'Server', $ip));
        $output->writeln(sprintf('  <comment>%-14s</comment> %s', 'Domain', $domain));
        $output->writeln('');

        // Check DNS
        $output->write(' * Verifying DNS. ');
        $resolvedIp = trim(shell_exec("dig +short {$domain} 2>/dev/null") ?? '');
        if ($resolvedIp !== $ip) {
            $output->writeln('<error>FAILED</error>');
            $output->writeln("<error>DNS for {$domain} resolves to '{$resolvedIp}', expected '{$ip}'.</error>");
            $output->writeln("<comment>Update DNS to point to {$ip} first and wait for propagation.</comment>");
            return Command::FAILURE;
        }
        $output->writeln("<info>OK ({$resolvedIp})</info>");

        // Check SSH
        $output->write(' * Checking SSH access. ');
        $sshCheck = $this->sshExec($config, $ip, 'echo ok');
        if (trim($sshCheck) !== 'ok') {
            $output->writeln('<error>FAILED</error>');
            $output->writeln("<error>Cannot SSH to {$config->sshUser()}@{$ip}</error>");
            return Command::FAILURE;
        }
        $output->writeln('<info>OK</info>');

        // Issue certificate
        $output->write(' * Issuing SSL certificate. ');
        $webroot = $config->remotePath() . '/public';
        $issueCmd = "/root/.acme.sh/acme.sh --issue -d {$domain} -d www.{$domain} -w {$webroot} --server letsencrypt 2>&1";
        $issueOutput = $this->sshExec($config, $ip, $issueCmd, true);

        if (str_contains($issueOutput, 'Cert success') || str_contains($issueOutput, 'already been issued') || str_contains($issueOutput, 'Skipping')) {
            $output->writeln('<info>OK</info>');
        } else {
            $output->writeln('<error>FAILED</error>');
            $output->writeln($issueOutput);
            return Command::FAILURE;
        }

        // Install certificate
        $output->write(' * Installing certificate. ');
        $installCmd = "/root/.acme.sh/acme.sh --install-cert -d {$domain}"
            . " --key-file /etc/nginx/ssl-certificates/{$domain}.key"
            . " --fullchain-file /etc/nginx/ssl-certificates/{$domain}.crt"
            . " --reloadcmd 'systemctl reload nginx'"
            . ' 2>&1';
        $this->sshExec($config, $ip, $installCmd, true);
        $output->writeln('<info>OK</info>');

        // Deploy HTTPS Nginx config
        $output->write(' * Configuring Nginx for HTTPS. ');
        $nginxConf = $this->buildSslNginxConfig($config);
        $encoded = base64_encode($nginxConf);
        $confName = str_replace('.', '-', $domain);
        $this->sshExec($config, $ip, "echo '{$encoded}' | base64 -d > /etc/nginx/sites-available/{$confName}.conf", true);

        // Test and reload
        $testResult = $this->sshExec($config, $ip, 'nginx -t 2>&1', true);
        if (!str_contains($testResult, 'successful')) {
            $output->writeln('<error>FAILED</error>');
            $output->writeln('<error>Nginx config test failed:</error>');
            $output->writeln($testResult);
            return Command::FAILURE;
        }

        $this->sshExec($config, $ip, 'systemctl reload nginx', true);
        $output->writeln('<info>OK</info>');

        $output->writeln('');
        $canonical = $config->canonicalWww() ? "https://www.{$domain}" : "https://{$domain}";
        $output->writeln('<info>SSL configured successfully!</info>');
        $output->writeln("  {$canonical}");
        $output->writeln('  Auto-renewal handled by acme.sh cron.');
        $output->writeln('');

        return Command::SUCCESS;
    }

    private function buildSslNginxConfig(OciConfigInterface $config): string
    {
        $domain = $config->domain();
        $remotePath = $config->remotePath();
        $appUser = $config->appUser();

        if ($config->canonicalWww()) {
            $canonical = "www.{$domain}";
            $redirect = $domain;
        } else {
            $canonical = $domain;
            $redirect = "www.{$domain}";
        }

        return <<<NGINX
# Redirect {$redirect} to {$canonical} (HTTP)
server {
    listen 80;
    listen [::]:80;
    server_name {$redirect};

    location ~ /.well-known/acme-challenge {
        allow all;
        root {$remotePath}/public;
    }

    location / {
        return 301 https://{$canonical}\$request_uri;
    }
}

# Redirect {$redirect} to {$canonical} (HTTPS)
server {
    listen 443 ssl http2;
    listen [::]:443 ssl http2;
    ssl_certificate /etc/nginx/ssl-certificates/{$domain}.crt;
    ssl_certificate_key /etc/nginx/ssl-certificates/{$domain}.key;
    server_name {$redirect};
    return 301 https://{$canonical}\$request_uri;
}

# HTTP -> HTTPS redirect for {$canonical}
server {
    listen 80;
    listen [::]:80;
    server_name {$canonical};

    location ~ /.well-known/acme-challenge {
        allow all;
        root {$remotePath}/public;
    }

    location / {
        return 301 https://\$host\$request_uri;
    }
}

# Main HTTPS server (reverse proxy to RoadRunner)
server {
    listen 443 ssl http2;
    listen [::]:443 ssl http2;

    ssl_certificate /etc/nginx/ssl-certificates/{$domain}.crt;
    ssl_certificate_key /etc/nginx/ssl-certificates/{$domain}.key;
    ssl_protocols TLSv1.2 TLSv1.3;
    ssl_ciphers HIGH:!aNULL:!MD5;
    ssl_prefer_server_ciphers on;
    ssl_session_cache shared:SSL:10m;
    ssl_session_timeout 10m;

    server_name {$canonical};

    charset utf-8;

    access_log /home/{$appUser}/logs/nginx/access.log;
    error_log /home/{$appUser}/logs/nginx/error.log;

    add_header Strict-Transport-Security "max-age=31536000; includeSubDomains" always;
    add_header X-Frame-Options "DENY" always;
    add_header X-Content-Type-Options "nosniff" always;

    location / {
        proxy_pass http://127.0.0.1:8080;
        proxy_set_header Host \$host;
        proxy_set_header X-Real-IP \$remote_addr;
        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto \$scheme;
        proxy_read_timeout 60;
        proxy_send_timeout 60;
    }

    location ~ /\.(ht|svn|git|env) {
        deny all;
    }
}
NGINX;
    }
}
