<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Console\Command;

use Semitexa\Core\Attribute\AsCommand;
use Semitexa\Core\Console\BaseCommand;
use Semitexa\Dev\Application\Service\Server\ShadowProbe;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'shadow:probe', description: 'Ask a shadow host what a scanner asks, and fail on any answer that names Semitexa, Swoole or PHP, or that tells a framework path from an unknown one')]
final class ShadowProbeCommand extends BaseCommand
{
    public function __construct()
    {
        parent::__construct('shadow:probe');
    }

    protected function configure(): void
    {
        $this->addArgument('host', InputArgument::REQUIRED, 'The shadow host, sent as the Host header (e.g. shop.example)')
            ->addOption('base', null, InputOption::VALUE_REQUIRED, 'Where the server listens (default http://127.0.0.1:$SWOOLE_PORT)')
            ->addOption('page', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, "The app's own paths on the host, scanned too (repeatable)", [])
            ->addOption('json', null, InputOption::VALUE_NONE, 'Emit one JSON envelope');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $hostArgument = $input->getArgument('host');
        $host = is_string($hostArgument) ? $hostArgument : '';
        $baseOption = $input->getOption('base');
        $base = rtrim(is_string($baseOption) ? $baseOption : 'http://127.0.0.1:' . (getenv('SWOOLE_PORT') ?: '9501'), '/');
        $pages = [];
        foreach ((array) $input->getOption('page') as $page) {
            if (is_string($page) && $page !== '') {
                $pages[] = $page;
            }
        }
        $sessionCookie = getenv('SESSION_COOKIE_NAME') ?: 'semitexa_session';

        try {
            $asked = 0;
            $findings = ShadowProbe::run(static function (string $method, string $path, array $requestHeaders = []) use ($base, $host, &$asked): array {
                ++$asked;

                return self::fetch($base, $host, $method, $path, $requestHeaders);
            }, $pages, $sessionCookie);
        } catch (\RuntimeException $e) {
            if ((bool) $input->getOption('json')) {
                $output->writeln((string) json_encode(['ok' => false, 'host' => $host, 'base' => $base, 'error' => $e->getMessage(), 'findings' => []], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), OutputInterface::OUTPUT_RAW);

                return self::FAILURE;
            }
            $output->writeln('shadow:probe → ' . $e->getMessage());

            return self::FAILURE;
        }

        if ((bool) $input->getOption('json')) {
            $output->writeln((string) json_encode(['ok' => $findings === [], 'host' => $host, 'base' => $base, 'findings' => $findings], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), OutputInterface::OUTPUT_RAW);

            return $findings === [] ? self::SUCCESS : self::FAILURE;
        }
        foreach ($findings as $finding) {
            $output->writeln(sprintf('  %s → %d: %s', $finding['case'], $finding['status'], $finding['marker']));
        }
        $output->writeln($findings === []
            ? sprintf('shadow:probe → %s answered %d questions and named nothing', $host, $asked)
            : sprintf('shadow:probe → %s: %d finding(s)', $host, count($findings)));

        return $findings === [] ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @param array<array-key, mixed> $requestHeaders
     * @return array{status: int, headers: array<string, list<string>>, body: string}
     */
    private static function fetch(string $base, string $host, string $method, string $path, array $requestHeaders = []): array
    {
        $extra = '';
        foreach ($requestHeaders as $name => $value) {
            if (is_string($name) && is_string($value)) {
                $extra .= $name . ': ' . $value . "\r\n";
            }
        }
        $context = stream_context_create(['http' => [
            'method' => $method,
            'header' => "Host: {$host}\r\nUser-Agent: Mozilla/5.0\r\nAccept: text/html,*/*\r\nConnection: close\r\n" . $extra,
            'ignore_errors' => true,
            'follow_location' => 0,
            'timeout' => 10,
        ]]);
        $handle = @fopen($base . $path, 'r', false, $context);
        if ($handle === false) {
            throw new \RuntimeException("no answer from {$base}{$path}: start the server, or pass --base");
        }
        $body = stream_get_contents($handle);
        $meta = stream_get_meta_data($handle);
        fclose($handle);
        $lines = [];
        foreach ((array) ($meta['wrapper_data'] ?? []) as $line) {
            if (is_string($line)) {
                $lines[] = $line;
            }
        }
        // A body cut short scans as clean: a stall or a short read fails the run.
        if ($body === false || $meta['timed_out']) {
            throw new \RuntimeException("{$method} {$path}: the answer did not arrive whole (timed out)");
        }
        if ($lines === []) {
            throw new \RuntimeException("no answer from {$base}{$path}: start the server, or pass --base");
        }
        $status = preg_match('~^HTTP/\S+\s+(\d{3})~', $lines[0], $m) === 1 ? (int) $m[1] : 0;
        $headers = [];
        foreach (array_slice($lines, 1) as $line) {
            $at = strpos($line, ':');
            if ($at !== false) {
                $headers[strtolower(trim(substr($line, 0, $at)))][] = trim(substr($line, $at + 1));
            }
        }

        $length = $headers['content-length'][0] ?? null;
        // A HEAD and a 304 announce the size a GET would send, and send none.
        if ($method !== 'HEAD' && $status !== 304 && $length !== null && ctype_digit($length) && (int) $length !== strlen($body)) {
            throw new \RuntimeException(sprintf('%s %s: %d of %d bytes arrived', $method, $path, strlen($body), (int) $length));
        }

        return ['status' => $status, 'headers' => $headers, 'body' => $body];
    }
}
