<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Console\Command;

use Semitexa\Core\Attribute\AsCommand;
use Semitexa\Core\Console\BaseCommand;
use Semitexa\Dev\Application\Service\Ai\Verify\CssTokenScan;
use Semitexa\Dev\Application\Service\Ai\Verify\InlineStyleCrowd;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/** Fail on a --ui-* token that is used and declared nowhere ({@see CssTokenScan}). */
#[AsCommand(name: 'lint:css-tokens', description: 'Fail when CSS or a template outside vendor/ uses a --ui-* token that nothing under src/, packages/ or vendor/semitexa/ declares: no stylesheet, and no template <style> element or style attribute (public/, node_modules and nested vendor/ are not read)')]
final class LintCssTokensCommand extends BaseCommand
{
    /** Why this check exists, and what taught us; ai:verify prints it when the lint fails. */
    public const RATIONALE = 'Why: CSS says nothing about a token that does not exist, it falls to the fallback or drops the property. Learned 2026-11-07: an invented --ui-color-bg kept a page white under light text in dark mode, a contrast of 1.2 to 1, with every test green. Read the names from a skin\'s tokens.css.';

    public function __construct()
    {
        parent::__construct('lint:css-tokens');
    }

    protected function configure(): void
    {
        $this
            ->addOption('path', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'A file under change, relative to the project (repeatable): a page template among them that holds more than ' . InlineStyleCrowd::MANY . ' style="" attributes is remarked on; the check still passes')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Emit one JSON envelope');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $unknown = CssTokenScan::unknown($this->getProjectRoot());
            $crowded = InlineStyleCrowd::in($this->getProjectRoot(), array_values(array_filter((array) $input->getOption('path'), is_string(...))));
        } catch (\RuntimeException $e) {
            $output->writeln((bool) $input->getOption('json')
                ? (string) json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_SLASHES)
                : 'lint:css-tokens → ' . $e->getMessage() . ': nothing was checked', OutputInterface::OUTPUT_RAW);

            return self::FAILURE;
        }

        if ((bool) $input->getOption('json')) {
            $output->writeln((string) json_encode(['ok' => $unknown === [], 'unknown' => $unknown, 'inline_styles' => (object) $crowded], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), OutputInterface::OUTPUT_RAW);

            return $unknown === [] ? self::SUCCESS : self::FAILURE;
        }
        foreach ($unknown as $file => $tokens) {
            $output->writeln(sprintf('  %s: %s', $file, implode(', ', $tokens)));
        }
        // The last line is what ai:verify reports as the signal.
        $first = array_key_first($unknown);
        $output->writeln($first === null
            ? 'lint:css-tokens → every --ui-* token in use is declared' . self::remark($crowded)
            : sprintf('lint:css-tokens → %d file(s) use a --ui-* token declared nowhere, first %s: %s', count($unknown), $first, $unknown[$first][0]));

        return $unknown === [] ? self::SUCCESS : self::FAILURE;
    }

    /** @param array<string, int> $crowded */
    private static function remark(array $crowded): string
    {
        $most = array_key_first($crowded);

        return $most === null ? '' : sprintf(
            '; %d style="" attributes in %s%s: move them to classes in the module\'s Application/Static/css, where a skin and dark mode reach them',
            $crowded[$most],
            $most,
            count($crowded) > 1 ? sprintf(' (and %d more template(s) like it)', count($crowded) - 1) : '',
        );
    }
}
