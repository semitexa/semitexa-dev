<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Console\Command;

use Semitexa\Core\Attribute\AsCommand;
use Semitexa\Core\Console\BaseCommand;
use Semitexa\Dev\Application\Service\Ai\Verify\DirtyWorkspaceScanner;
use Semitexa\Dev\Application\Service\Ai\Verify\Receipt\VerifyHookGate;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Input\StreamableInputInterface;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * The turn-end gate: may the agent say it is done?
 *
 * The answer is agent-neutral ({@see VerifyHookGate}): without --agent it is a
 * verdict and an exit code (0 verified or released, 1 not verified), which a
 * git pre-commit hook or any agent without hooks can read. --agent names the
 * thin adapter that reads that agent's turn-end event on stdin and answers in
 * its shape. Claude Code is the first; its JSON reply is also what Codex,
 * Copilot, Gemini and Devin honour, and Cursor imports Claude's hooks, but
 * each is named here only once it has been tried.
 *
 * It fails open: when the gate itself cannot answer, the stop goes through and
 * the reason goes to stderr. A broken gate must not hold an agent hostage.
 */
#[AsCommand(name: 'ai:verify:hook', description: 'Turn-end gate: refuse "done" while uncommitted changes have no passing ai:verify run (agent-neutral; --agent=claude adapts it)')]
final class AiVerifyHookCommand extends BaseCommand
{
    public const AGENTS = ['claude'];

    private const EVENT_WAIT_SECONDS = 5;

    public function __construct()
    {
        parent::__construct('ai:verify:hook');
    }

    protected function configure(): void
    {
        $this
            ->addOption('agent', null, InputOption::VALUE_REQUIRED, 'Answer in this agent\'s hook shape, reading its turn-end event on stdin: ' . implode(', ', self::AGENTS))
            ->addOption('session', null, InputOption::VALUE_REQUIRED, 'Session id for the refusal counter, when no agent event names one')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Without --agent: emit one JSON envelope');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $agent = $input->getOption('agent');
        if ($agent !== null && !in_array($agent, self::AGENTS, true)) {
            // stderr and exit 1, never 2: a hook runner reads stdout as its reply and exit 2 as a block.
            $this->stderr($output)->writeln(sprintf('--agent takes one of: %s.', implode(', ', self::AGENTS)));

            return self::FAILURE;
        }
        $session = is_string($input->getOption('session')) && $input->getOption('session') !== '' ? $input->getOption('session') : null;

        try {
            $event = is_string($agent) ? $this->event($input) : [];
            $session = self::sessionOf($event) ?? $session;
            // Cursor's own stop event fires on an abort or an error too: only a completed turn is a claim of done.
            if (isset($event['status']) && $event['status'] !== 'completed') {
                return self::SUCCESS;
            }
            $decision = (new VerifyHookGate($this->getProjectRoot()))->decide($this->changed(), $session);
        } catch (\Throwable $e) {
            if ($agent !== null || !(bool) $input->getOption('json')) {
                $this->stderr($output)->writeln('ai:verify:hook could not decide, so the stop goes through (fail open): ' . $e->getMessage());
            } else {
                $output->writeln((string) json_encode(['artifact' => 'semitexa-dev.verify-hook/v1', 'verdict' => 'error', 'reason' => 'Could not decide, so the stop goes through (fail open): ' . $e->getMessage(), 'uncovered' => [], 'unread' => [], 'strikes' => 0], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), OutputInterface::OUTPUT_RAW);
            }

            return self::SUCCESS;
        }

        if ($agent === 'claude') {
            // Exit 0 with JSON: a block on stdout, nothing else there (Gemini reads any other stdout as allow).
            if ($decision['verdict'] === 'not_verified') {
                $output->writeln((string) json_encode(['decision' => 'block', 'reason' => $decision['reason']], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), OutputInterface::OUTPUT_RAW);
            } elseif ($decision['verdict'] === 'released' || $decision['unread'] !== []) {
                // Let through and still said: changes no run covers, or files that no check of a passing one read.
                $output->writeln((string) json_encode(['systemMessage' => $decision['reason']], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), OutputInterface::OUTPUT_RAW);
            }

            return self::SUCCESS;
        }

        if ((bool) $input->getOption('json')) {
            $output->writeln((string) json_encode(['artifact' => 'semitexa-dev.verify-hook/v1'] + $decision, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRETTY_PRINT), OutputInterface::OUTPUT_RAW);
        } else {
            $output->writeln($decision['verdict'] . ': ' . $decision['reason']);
        }

        return $decision['verdict'] === 'not_verified' ? self::FAILURE : self::SUCCESS;
    }

    /** @return list<string> */
    private function changed(): array
    {
        $scanner = new DirtyWorkspaceScanner($this->getProjectRoot());
        // No repository to ask is no answer: an empty change list here would read as "nothing to verify".
        if ($scanner->repositories() === []) {
            throw new \RuntimeException('no git repository here to read the uncommitted changes from');
        }

        return array_map(static fn (array $row): string => $row['path'], $scanner->changedFiles());
    }

    /**
     * The agent's turn-end event. Read only under --agent: a hook always pipes
     * one, and reading stdin otherwise would wait on a terminal.
     *
     * @return array<string, mixed>
     */
    private function event(InputInterface $input): array
    {
        $stream = $input instanceof StreamableInputInterface ? $input->getStream() : null;
        if ($stream === null && !stream_isatty(STDIN)) {
            $stream = STDIN;
        }
        $raw = is_resource($stream) ? self::readWithin($stream, self::EVENT_WAIT_SECONDS) : '';
        $event = $raw === '' ? null : json_decode($raw, true);

        /** @var array<string, mixed> */
        return is_array($event) ? $event : [];
    }

    /**
     * The event as far as it came within the deadline. A hook writes it at
     * once, but a pipe left open would hold a plain read until the agent's own
     * timeout: stop at EOF, at the first complete JSON, or at the deadline.
     *
     * @param resource $stream
     */
    private static function readWithin($stream, int $seconds): string
    {
        $deadline = microtime(true) + $seconds;
        @stream_set_blocking($stream, false);
        $raw = '';
        while (microtime(true) < $deadline) {
            $chunk = @fread($stream, 8192);
            if (is_string($chunk) && $chunk !== '') {
                $raw .= $chunk;
                if (is_array(json_decode($raw, true))) {
                    break;
                }
                continue;
            }
            if (feof($stream)) {
                break;
            }
            usleep(10000);
        }

        return $raw;
    }

    /**
     * Agents name the session differently: snake_case, camelCase, Cursor's conversation.
     *
     * @param array<string, mixed> $event
     */
    private static function sessionOf(array $event): ?string
    {
        foreach (['session_id', 'sessionId', 'conversation_id'] as $key) {
            if (is_string($event[$key] ?? null) && $event[$key] !== '') {
                return $event[$key];
            }
        }

        return null;
    }

    private function stderr(OutputInterface $output): OutputInterface
    {
        return $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
    }
}
