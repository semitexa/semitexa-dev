<?php

declare(strict_types=1);

namespace Semitexa\Dev\Tests\Unit\Verify;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Dev\Application\Service\Ai\Verify\Mechanism\MechanismFinding;
use Semitexa\Dev\Application\Service\Ai\Verify\Mechanism\RequiredOnNonNullableStringDetector;

/**
 * validateRequired() on a non-nullable string can never fail
 * (idea-validate-required-rejects-blank-strings): it refuses only null.
 */
final class RequiredOnNonNullableStringDetectorTest extends TestCase
{
    /**
     * @param list<string> $declarations
     * @return list<MechanismFinding>
     */
    private static function detect(array $declarations, string $call = "        \$this->validateRequired(\$errors, 'name', \$this->name);"): array
    {
        return (new RequiredOnNonNullableStringDetector())->detect('Payload.php', [
            '<?php',
            'final class SignUpPayload',
            '{',
            ...$declarations,
            '    public function validate(): array',
            '    {',
            '        $errors = [];',
            $call,
            '        return $errors;',
            '    }',
            '}',
        ]);
    }

    #[Test]
    public function a_non_nullable_string_property_is_reported_at_the_call(): void
    {
        $findings = self::detect(["    protected string \$name = '';"]);

        self::assertCount(1, $findings);
        self::assertSame('validation.not-blank', $findings[0]->capabilityId);
        self::assertSame(8, $findings[0]->line);
        self::assertStringContainsString("validateRequired() on 'name' can never fail: \$name is a non-nullable string (line 4)", $findings[0]->evidence);
        self::assertStringContainsString('validateNotBlank()', $findings[0]->evidence);
    }

    #[Test]
    public function a_promoted_readonly_string_is_reported_too(): void
    {
        self::assertCount(1, self::detect(['    public function __construct(public readonly string $name) {}']));
    }

    #[Test]
    public function a_nullable_or_union_typed_property_is_left_alone(): void
    {
        self::assertSame([], self::detect(['    protected ?string $name = null;']));
        self::assertSame([], self::detect(['    protected string|int|null $name = null;']));
        self::assertSame([], self::detect(['    protected int|string $name = 0;']));
    }

    #[Test]
    public function a_property_the_file_does_not_declare_or_another_argument_is_left_alone(): void
    {
        self::assertSame([], self::detect(['    protected ?string $title = null;']));
        self::assertSame([], self::detect(["    protected string \$name = '';"], "        \$this->validateRequired(\$errors, 'name', \$name);"));
        self::assertSame([], self::detect(["    protected string \$name = '';"], "        \$this->validateNotBlank(\$errors, 'name', \$this->name);"));
    }
}
