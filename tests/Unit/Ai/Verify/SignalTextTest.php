<?php

declare(strict_types=1);

namespace Semitexa\Dev\Tests\Unit\Ai\Verify;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Dev\Application\Service\Ai\Verify\SignalText;

/**
 * tk-verify-lint-signal-truncated-to-last-fragment: a console block wraps a
 * long summary onto indented lines, and the signal kept only the last one
 * ('build.', 'rendering.', 'time, 0 templates unparsed).').
 */
final class SignalTextTest extends TestCase
{
    #[Test]
    public function a_wrapped_console_block_is_one_signal(): void
    {
        // What SymfonyStyle::success() writes for a long sentence (captured from the container).
        $output = "\n [OK] No inline script blocks need a build: every page script is a module the   \n"
            . "      asset pipeline already serves, so nothing needs a build.                  \n\n";

        self::assertSame(
            'No inline script blocks need a build: every page script is a module the asset pipeline already serves, so nothing needs a build.',
            SignalText::lastLine($output),
        );
    }

    #[Test]
    public function the_last_of_two_blocks_is_the_signal(): void
    {
        $output = "\n [OK] An earlier block that is not the verdict.\n\n"
            . " [ERROR] 3 templates use a deferred slot without rendering; fix those three     \n"
            . "         before shipping this change to anyone.                                 \n\n";

        self::assertSame(
            '3 templates use a deferred slot without rendering; fix those three before shipping this change to anyone.',
            SignalText::lastLine($output),
        );
    }

    #[Test]
    public function a_plain_last_line_and_an_indented_line_of_no_block_stay_as_they_were(): void
    {
        self::assertSame('OK (3 tests, 9 assertions)', SignalText::lastLine("PHPUnit 11\n\n...\n\nOK (3 tests, 9 assertions)\n"));
        self::assertSame('at Foo.php:12', SignalText::lastLine("Error: boom\n  at Foo.php:12\n"));
        self::assertSame('', SignalText::lastLine("\n\n"));
    }
}
