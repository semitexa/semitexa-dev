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

    /** \R alone takes the byte 85 for a line break, and that is half of х, of ą and of Å (tk-lines-split-inside-a-letter). */
    #[Test]
    public function a_letter_is_no_line_break(): void
    {
        self::assertSame('Немає: хата, książka, Ånd', SignalText::lastLine("one\r\ntwo\rНемає: хата, książka, Ånd\n"));
    }

    /** 240 bytes with the dots: a letter of two bytes that would be cut in half is left out whole. */
    #[Test]
    public function a_long_text_is_cut_between_two_letters(): void
    {
        $odd = 'х' . str_repeat('a', 233);

        self::assertSame($odd . 'a...', SignalText::compress($odd . 'aббб'), 'the 237th byte begins a letter');
        self::assertSame($odd . 'б...', SignalText::compress($odd . 'ббб'), 'the 237th byte ends one');
        self::assertSame($odd . 'aбб', SignalText::compress($odd . 'aбб'), '240 bytes');
    }

    /** CodeRabbit on #384: a last tag line is its own signal, and an indent that is not the block's is no continuation. */
    #[Test]
    public function only_a_line_wrapped_under_a_tag_joins_it(): void
    {
        self::assertSame('final', SignalText::lastLine(" [OK] earlier\n [ERROR] final\n"));
        self::assertSame('detail', SignalText::lastLine("[INFO] context\n    detail\n"));
        self::assertSame('a long note that wraps', SignalText::lastLine(" [NOTE] a long note\n        that wraps\n"));
    }
}
