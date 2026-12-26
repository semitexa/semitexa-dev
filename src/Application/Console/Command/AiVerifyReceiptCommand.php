<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Console\Command;

use Semitexa\Core\Attribute\AsCommand;
use Semitexa\Core\Console\BaseCommand;
use Semitexa\Dev\Application\Service\Ai\Verify\Receipt\CommitCoverage;
use Semitexa\Dev\Application\Service\Ai\Verify\Receipt\VerifyReceipts;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Check a claim that the tests passed against the receipt of the run it came
 * from: the receipt is as written, the files it ran against are unchanged, and
 * its verdict was a pass. Exit 0 only when all three hold.
 *
 * An agent reporting "all tests pass" names the receipt ai:verify printed; a
 * reviewer runs this. A receipt for a tree that has moved on since is not a
 * pass for the tree in front of them.
 */
#[AsCommand(name: 'ai:verify:receipt', description: 'Check an ai:verify receipt: intact, tree unchanged since the run, verdict pass')]
final class AiVerifyReceiptCommand extends BaseCommand
{
    public function __construct()
    {
        parent::__construct('ai:verify:receipt');
    }

    protected function configure(): void
    {
        $this
            ->addArgument('id', InputArgument::OPTIONAL, 'Receipt id (rcpt-...); default: the latest run')
            ->addOption('unread', null, InputOption::VALUE_NONE, 'List the receipts nobody has checked, failed runs first: what a subagent ran and the parent never looked at')
            ->addOption('hours', null, InputOption::VALUE_REQUIRED, 'With --unread: only runs from the last N hours', '24')
            ->addOption('commit', null, InputOption::VALUE_REQUIRED, 'Also hold the claim against a commit (HEAD, a sha) in each repository the receipt touches: every file it adds or changes must be one the run checked, with those bytes')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Emit one JSON envelope');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $receipts = new VerifyReceipts($this->getProjectRoot());
        if ((bool) $input->getOption('unread')) {
            return $this->listUnread($receipts, $input, $output);
        }
        // Refused before the receipt is looked up: a refused run must not mark it read.
        $revision = $input->getOption('commit');
        if ($revision !== null && (!is_string($revision) || trim($revision) === '')) {
            $output->writeln('--commit takes a revision (HEAD, a sha, a branch); an empty one checks nothing.');

            return self::INVALID;
        }
        $id = $input->getArgument('id');
        $check = $receipts->check(is_string($id) && $id !== '' ? $id : null);
        if ($check['found'] && $check['id'] !== null) {
            $receipts->markRead($check['id']);
        }
        $current = $check['found'] && $check['intact'] && $check['changed_since'] === [] && $check['changed_during_run'] === [];
        $holds = $current && $check['verdict'] === 'pass';
        $commit = null;
        if ($check['found'] && is_string($revision)) {
            $tree = [];
            foreach ((array) ($check['receipt']['tree'] ?? []) as $path => $hash) {
                $tree[(string) $path] = is_string($hash) ? $hash : null;
            }
            $commit = (new CommitCoverage($this->getProjectRoot()))->of($tree, $revision, $check['read_by_no_check']);
            $holds = $holds && $commit['commits'] !== [] && $commit['unresolved'] === [] && $commit['unchecked'] === [] && $commit['differs'] === [];
        }

        if ((bool) $input->getOption('json')) {
            $output->writeln((string) json_encode(['artifact' => 'semitexa-dev.verify-receipt-check/v1', 'holds' => $holds, 'commit' => $commit] + $check, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), OutputInterface::OUTPUT_RAW);

            return $holds ? self::SUCCESS : self::FAILURE;
        }

        if (!$check['found']) {
            $output->writeln(sprintf('No receipt %s under %s.', is_string($id) && $id !== '' ? $id : '(latest)', VerifyReceipts::DIR));

            return self::FAILURE;
        }
        $output->writeln(sprintf('%s — ai:verify %s at %s', $check['id'], $check['verdict'] ?? '?', $check['generated_at'] ?? '?'));
        $output->writeln('  receipt: ' . ($check['intact'] ? 'intact' : 'EDITED SINCE IT WAS WRITTEN (digest does not match)'));
        $output->writeln($check['changed_since'] === []
            ? '  tree:    every file the run checked is unchanged since'
            : sprintf('  tree:    %d file(s) changed or unreadable since the run: %s', count($check['changed_since']), implode(', ', $check['changed_since'])));
        if ($check['changed_during_run'] !== []) {
            $output->writeln(sprintf('  run:     %d file(s) changed WHILE the run checked them: %s', count($check['changed_during_run']), implode(', ', $check['changed_during_run'])));
        }
        if ($check['read_by_no_check'] !== []) {
            $output->writeln(sprintf('  unread:  no check read %d of them: %s', count($check['read_by_no_check']), implode(', ', $check['read_by_no_check'])));
        }
        if ($commit !== null) {
            $output->writeln(sprintf('  commit:  %s → %s', $commit['revision'], $commit['commits'] === [] ? 'no commit in the receipt\'s repositories' : implode(', ', array_map(static fn (string $repo, string $sha): string => $repo . '@' . substr($sha, 0, 7), array_keys($commit['commits']), $commit['commits']))));
            foreach (['unresolved' => 'names no commit in', 'unchecked' => 'committed, never checked:', 'differs' => 'committed with other bytes than the run checked:', 'unread' => 'committed, read by no check:'] as $key => $what) {
                if ($commit[$key] !== []) {
                    $output->writeln(sprintf('           %s %s', $what, implode(', ', $commit[$key])));
                }
            }
        }
        $unscanned = array_keys(array_filter($check['not_checked'], static fn (string $status): bool => $status === 'unscanned'));
        $beside = array_keys(array_diff_key($check['not_checked'], array_flip($unscanned)));
        if ($beside !== []) {
            $output->writeln(sprintf('  beside:  %d other uncommitted change(s) in these repositories not covered by this verdict: %s', count($beside), implode(', ', $beside)));
        }
        if ($unscanned !== []) {
            $output->writeln('  beside:  could not be asked: ' . implode(', ', $unscanned));
        }
        $output->writeln(match (true) {
            !$holds && $commit !== null && ($commit['unchecked'] !== [] || $commit['differs'] !== [] || $commit['unresolved'] !== [] || $commit['commits'] === []) => 'The claim does not cover commit ' . $commit['revision'] . ': verify what it carries.',
            // Nothing failed and nothing was left unfinished: on such files a second run could say no more.
            !$holds && $current && $check['read_by_no_check'] !== [] && VerifyReceipts::clears((array) $check['receipt']) => 'There is no claim to hold: no check reads any of these files, and ai:verify would say the same again.',
            !$holds => 'The claim does not hold for the tree in front of you: re-run ai:verify.',
            $check['not_checked'] !== [] || $check['read_by_no_check'] !== [] => sprintf('The claim holds for the %d file(s) the run checked, not for %s.', count((array) ($check['receipt']['tree'] ?? [])) - count($check['read_by_no_check']), implode(' or ', array_filter([
                $check['read_by_no_check'] !== [] ? sprintf('the %d no check read', count($check['read_by_no_check'])) : '',
                $check['not_checked'] !== [] ? 'the change(s) beside them' : '',
            ]))),
            default => 'The claim holds for the tree in front of you.',
        });

        return $holds ? self::SUCCESS : self::FAILURE;
    }

    private function listUnread(VerifyReceipts $receipts, InputInterface $input, OutputInterface $output): int
    {
        $hours = $input->getOption('hours');
        if (!is_string($hours) || preg_match('/^\d+$/', $hours) !== 1) {
            $output->writeln('--hours takes a whole number');

            return self::INVALID;
        }
        $unread = $receipts->unread((int) $hours * 3600);
        // Red first: an unread pass costs nothing, an unread failure is a claim nobody checked.
        usort($unread, static fn (array $a, array $b): int => [$a['verdict'] === 'pass', $b['generated_at']] <=> [$b['verdict'] === 'pass', $a['generated_at']]);
        $failed = count(array_filter($unread, static fn (array $r): bool => $r['verdict'] !== 'pass'));

        if ((bool) $input->getOption('json')) {
            $output->writeln((string) json_encode(['artifact' => 'semitexa-dev.verify-receipts-unread/v1', 'hours' => (int) $hours, 'failed' => $failed, 'unread' => $unread], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), OutputInterface::OUTPUT_RAW);

            return self::SUCCESS;
        }
        $output->writeln(sprintf('%d ai:verify run(s) in the last %d hour(s) nobody has checked, %d of them not a pass.', count($unread), (int) $hours, $failed));
        foreach ($unread as $r) {
            $by = is_array($r['run_by']) && is_string($r['run_by']['agent_session'] ?? null) ? $r['run_by']['agent_session'] : 'unknown session';
            $output->writeln(sprintf('  %-30s %-10s %s  by %s', $r['id'], $r['verdict'] ?? '?', substr((string) $r['generated_at'], 0, 19), $by));
        }
        if ($failed > 0) {
            $output->writeln('Check one with: bin/semitexa ai:verify:receipt <id> — a run reported as green must have a receipt that holds.');
        }

        return self::SUCCESS;
    }
}
