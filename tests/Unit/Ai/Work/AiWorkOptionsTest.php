<?php

declare(strict_types=1);

namespace Semitexa\Dev\Tests\Unit\Ai\Work;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Dev\Application\Console\Command\AiWorkCommand;
use Semitexa\Dev\Application\Service\Ai\Work\AiWorkOptions;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputInterface;

/**
 * tk-ai-work-command-options-split: ai:work's options and their reads moved
 * out of AiWorkCommand with no behaviour change. What an update reads from
 * each form an option can take is held here.
 */
final class AiWorkOptionsTest extends TestCase
{
    #[Test]
    public function the_command_defines_every_option_through_it(): void
    {
        $command = (new \ReflectionClass(AiWorkCommand::class))->newInstanceWithoutConstructor();
        $command->setDefinition(new \Symfony\Component\Console\Input\InputDefinition());
        AiWorkOptions::define($command);
        $names = array_keys($command->getDefinition()->getOptions());

        foreach (['id', 'epic', 'title', 'recipe', 'risk', 'phase', 'area', 'blocker', 'evidence', 'status', 'scope', 'take-over', 'context-ref', 'spec', 'accept', 'proves', 'unproved', 'next-step', 'note', 'no-proof-because', 'tail', 'trace', 'json'] as $option) {
            self::assertContains($option, $names);
        }
        self::assertCount(23, $names, 'an option added or lost: ' . implode(', ', $names));
    }

    #[Test]
    public function an_update_tells_an_omitted_spec_from_one_taken_away(): void
    {
        self::assertNull(AiWorkOptions::specEdit($this->input([])), 'omitted: left as it is');
        self::assertSame('', AiWorkOptions::specEdit($this->input(['--spec' => '  '])), 'blank: taken away');
        self::assertSame('Done means X.', AiWorkOptions::specEdit($this->input(['--spec' => 'Done means X.'])));
    }

    #[Test]
    public function an_area_is_kept_taken_away_or_a_word(): void
    {
        self::assertNull(AiWorkOptions::area($this->input([])), 'omitted: left as it is');
        self::assertSame('', AiWorkOptions::area($this->input(['--area' => ''])), 'blank: taken away');
        self::assertSame('shop', AiWorkOptions::area($this->input(['--area' => 'shop'])));

        $this->expectExceptionMessage("invalid area 'The shop'");
        AiWorkOptions::area($this->input(['--area' => 'The shop']));
    }

    #[Test]
    public function a_listing_is_asked_for_several_areas(): void
    {
        self::assertSame([], AiWorkOptions::areas($this->input([])));
        self::assertSame(['shop', 'billing'], AiWorkOptions::areas($this->input(['--area' => 'shop, billing,,shop'])));

        $this->expectExceptionMessage("invalid area 'Billing'");
        AiWorkOptions::areas($this->input(['--area' => 'shop,Billing']));
    }

    #[Test]
    public function scenarios_omitted_cleared_or_replaced(): void
    {
        self::assertNull(AiWorkOptions::acceptEdit($this->input([])), 'omitted: left as they are');
        self::assertSame([], AiWorkOptions::acceptOnStart($this->input([])));
        // The whole result, not its count: [''] would have passed (CodeRabbit, dev#344).
        self::assertSame(['when a -> then b'], AiWorkOptions::acceptEdit($this->input(['--accept' => ['when a -> then b']])));
        self::assertSame(['when a -> then b', 'when c -> then d'], AiWorkOptions::acceptOnStart($this->input(['--accept' => ['when a -> then b', 'when c -> then d']])));
        self::assertSame([], AiWorkOptions::acceptEdit($this->input(['--accept' => ['']])), 'a lone blank one clears the list');
    }

    #[Test]
    public function an_empty_string_option_reads_as_absent_and_refs_drop_blanks(): void
    {
        self::assertNull(AiWorkOptions::optional($this->input(['--note' => '']), 'note'));
        self::assertNull(AiWorkOptions::optional($this->input([]), 'no-such-option'));
        self::assertSame('x', AiWorkOptions::optional($this->input(['--note' => 'x']), 'note'));
        self::assertSame(['a.php', 'b.php'], AiWorkOptions::contextRefs($this->input(['--context-ref' => [' a.php ', '', 'b.php']])));
        self::assertTrue(AiWorkOptions::claims($this->input([]))->isEmpty());
    }

    /** @param array<string, mixed> $options */
    private function input(array $options): InputInterface
    {
        $command = (new \ReflectionClass(AiWorkCommand::class))->newInstanceWithoutConstructor();
        $command->setDefinition(new \Symfony\Component\Console\Input\InputDefinition());
        AiWorkOptions::define($command);

        return new ArrayInput($options, $command->getDefinition());
    }
}
