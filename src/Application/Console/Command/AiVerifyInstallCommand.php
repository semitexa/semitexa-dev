<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Console\Command;

use Semitexa\Core\Attribute\AsCommand;
use Semitexa\Core\Console\BaseCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Installs one agent's adapter for the turn-end gate (ai:verify:hook).
 *
 * The gate is agent-neutral; this writes the few lines an agent needs to call
 * it, and only for the agent named. Claude Code is the first: a Stop hook in
 * the project's .claude/settings.json. It merges, never overwrites: every key
 * and hook already there stays, a file it cannot read as JSON is refused
 * untouched, and a second run changes nothing.
 */
#[AsCommand(name: 'ai:verify:install', description: 'Install an agent\'s turn-end hook that runs ai:verify:hook (--hook=claude: a Stop hook in .claude/settings.json, merged, never overwritten)')]
final class AiVerifyInstallCommand extends BaseCommand
{
    public const HOOKS = ['claude'];

    public const CLAUDE_COMMAND = '"$CLAUDE_PROJECT_DIR"/bin/semitexa ai:verify:hook --agent=claude';

    /** The gate reads receipts and git status; it never runs verify, so it answers in seconds. */
    private const CLAUDE_TIMEOUT = 30;

    public function __construct()
    {
        parent::__construct('ai:verify:install');
    }

    protected function configure(): void
    {
        $this
            ->addOption('hook', null, InputOption::VALUE_REQUIRED, 'The agent whose hook to install: ' . implode(', ', self::HOOKS))
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Say what would change and write nothing')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Emit one JSON envelope');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $hook = $input->getOption('hook');
        if (!is_string($hook) || !in_array($hook, self::HOOKS, true)) {
            return $this->report($output, $input, is_string($hook) ? $hook : '', '.claude/settings.json', 'refused', sprintf('--hook takes one of: %s.', implode(', ', self::HOOKS)), self::INVALID);
        }
        $relative = '.claude/settings.json';
        $file = $this->getProjectRoot() . '/' . $relative;
        $dryRun = (bool) $input->getOption('dry-run');

        $settings = new \stdClass();
        // A link to shared settings: the atomic rename would replace the link with a
        // file and the shared target would never see the hook. Left to the owner.
        if (is_link($file)) {
            return $this->report($output, $input, $hook, $relative, 'refused', sprintf('%s is a symbolic link; add the hook to its target by hand. Left untouched.', $relative), self::FAILURE);
        }
        if (is_file($file)) {
            $raw = @file_get_contents($file);
            // A file it cannot read is not one it can merge into: an empty string here
            // would read as "no settings" and the write would replace them all.
            if ($raw === false) {
                return $this->report($output, $input, $hook, $relative, 'refused', sprintf('Could not read %s; left untouched.', $relative), self::FAILURE);
            }
            $decoded = trim($raw) === '' ? new \stdClass() : json_decode($raw, false);
            if (!$decoded instanceof \stdClass) {
                return $this->report($output, $input, $hook, $relative, 'refused', sprintf('%s is not a JSON object; left untouched. Fix it, or add the Stop hook by hand: %s', $relative, self::CLAUDE_COMMAND), self::FAILURE);
            }
            $settings = $decoded;
        }

        if (self::hasGate($settings)) {
            return $this->report($output, $input, $hook, $relative, 'already', sprintf('%s already runs ai:verify:hook at Stop; nothing changed.', $relative), self::SUCCESS);
        }
        $merged = self::withGate($settings);
        if ($merged === null) {
            return $this->report($output, $input, $hook, $relative, 'refused', sprintf('%s has hooks or hooks.Stop in a shape other than Claude Code\'s; left untouched.', $relative), self::FAILURE);
        }
        if ($dryRun) {
            return $this->report($output, $input, $hook, $relative, 'would_install', sprintf('Would add a Stop hook to %s: %s', $relative, self::CLAUDE_COMMAND), self::SUCCESS);
        }

        $encoded = json_encode($merged, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_dir(dirname($file))) {
            @mkdir(dirname($file), 0775, true);
        }
        if ($encoded === false || !self::replaceAtomically($file, $encoded . "\n")) {
            return $this->report($output, $input, $hook, $relative, 'refused', sprintf('Could not write %s; left as it was.', $relative), self::FAILURE);
        }

        return $this->report($output, $input, $hook, $relative, 'installed', sprintf('Added a Stop hook to %s: %s. Claude Code asks to trust a changed hook on the next session.', $relative, self::CLAUDE_COMMAND), self::SUCCESS);
    }

    /** Write beside the file, then rename over it: a write that fails midway never leaves half a settings file. */
    private static function replaceAtomically(string $file, string $bytes): bool
    {
        // tempnam() creates the file with mode 0600 (a default ACL cannot widen
        // that): settings may hold secrets and must not be readable by others
        // before the original's mode is applied. It must land beside the target,
        // or the rename would not be atomic.
        $dir = dirname($file);
        $temp = @tempnam($dir, '.settings.');
        if ($temp === false || realpath(dirname($temp)) !== realpath($dir)) {
            if (is_string($temp)) {
                @unlink($temp);
            }

            return false;
        }
        $written = @file_put_contents($temp, $bytes);
        $umask = umask();
        $mode = is_file($file) ? (@fileperms($file) & 0777) : (0666 & ~$umask);
        if ($written !== strlen($bytes) || !@chmod($temp, $mode)) {
            @unlink($temp);

            return false;
        }
        if (!@rename($temp, $file)) {
            @unlink($temp);

            return false;
        }

        return true;
    }

    /** A command hook that runs the Claude adapter of the gate, not just any text that names it. */
    private static function isGateCommand(mixed $entry): bool
    {
        return $entry instanceof \stdClass
            && ($entry->type ?? null) === 'command'
            && is_string($entry->command ?? null)
            // The command itself must be bin/semitexa (optionally under a quoted
            // project dir), not an echo or a script that only names it.
            // A '#' would make the rest a shell comment, the adapter flag included;
            // `; exit 0` or `|| true` would swallow the gate's verdict.
            && strpbrk($entry->command, '#;&|<>`') === false
            && preg_match('~^\s*(?:"?\$CLAUDE_PROJECT_DIR"?/|\./)?bin/semitexa\s+ai:verify:hook(?:\s+\S+)*?\s+--agent=claude(?:\s+\S+)*\s*$~', $entry->command) === 1;
    }

    private static function hasGate(\stdClass $settings): bool
    {
        $stop = isset($settings->hooks) && $settings->hooks instanceof \stdClass ? ($settings->hooks->Stop ?? null) : null;
        foreach (is_array($stop) ? $stop : [] as $group) {
            foreach ($group instanceof \stdClass && is_array($group->hooks ?? null) ? $group->hooks : [] as $entry) {
                if (self::isGateCommand($entry)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** The settings with the gate's Stop group appended, or null when hooks has a shape this does not know. */
    private static function withGate(\stdClass $settings): ?\stdClass
    {
        $merged = clone $settings;
        // Absent takes the default; present but null, or any other shape, is refused.
        $hooks = property_exists($merged, 'hooks') ? $merged->hooks : new \stdClass();
        if (!$hooks instanceof \stdClass) {
            return null;
        }
        $hooks = clone $hooks;
        $stop = property_exists($hooks, 'Stop') ? $hooks->Stop : [];
        if (!is_array($stop)) {
            return null;
        }
        $stop[] = (object) ['hooks' => [(object) ['type' => 'command', 'command' => self::CLAUDE_COMMAND, 'timeout' => self::CLAUDE_TIMEOUT]]];
        $hooks->Stop = $stop;
        $merged->hooks = $hooks;

        return $merged;
    }

    private function report(OutputInterface $output, InputInterface $input, string $hook, string $file, string $result, string $message, int $exit): int
    {
        if ((bool) $input->getOption('json')) {
            $output->writeln((string) json_encode(['artifact' => 'semitexa-dev.verify-install/v1', 'hook' => $hook, 'file' => $file, 'result' => $result, 'message' => $message], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), OutputInterface::OUTPUT_RAW);
        } else {
            $output->writeln($message);
        }

        return $exit;
    }
}
