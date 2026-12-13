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
    public function an_asymmetric_visibility_string_is_reported(): void
    {
        self::assertCount(1, self::detect(["    public private(set) string \$name = '';"]));
    }

    #[Test]
    public function an_anonymous_class_that_takes_a_closure_keeps_its_own_body(): void
    {
        $findings = (new RequiredOnNonNullableStringDetector())->detect('Anon.php', [
            '<?php',
            '$form = new class(static function (): void {}) {',
            "    public string \$name = '';",
            '    public function __construct(\Closure $callback) {}',
            '    public function validate(array $errors): array',
            '    {',
            "        \$this->validateRequired(\$errors, 'name', \$this->name);",
            '        return $errors;',
            '    }',
            '};',
        ]);

        self::assertCount(1, $findings);
        self::assertSame(7, $findings[0]->line);
    }

    #[Test]
    public function an_implicitly_nullable_promoted_string_is_left_alone(): void
    {
        // `string $name = null` is ?string to PHP: validateRequired can fail on it.
        self::assertSame([], self::detect(['    public function __construct(public string $name = null) {}']));
    }

    #[Test]
    public function another_objects_validate_required_is_left_alone(): void
    {
        self::assertSame([], self::detect(["    protected string \$name = '';"], "        \$this->rules->validateRequired(\$errors, 'name', \$this->name);"));
    }

    #[Test]
    public function a_nullable_or_union_typed_property_is_left_alone(): void
    {
        self::assertSame([], self::detect(['    protected ?string $name = null;']));
        self::assertSame([], self::detect(['    protected string|int|null $name = null;']));
        self::assertSame([], self::detect(['    protected int|string $name = 0;']));
    }

    #[Test]
    public function a_call_spread_over_lines_is_reported_at_its_first_line(): void
    {
        $findings = (new RequiredOnNonNullableStringDetector())->detect('Payload.php', [
            '<?php',
            'final class SignUpPayload',
            '{',
            "    protected string \$name = '';",
            '    public function validate(array $errors): array',
            '    {',
            '        $this->validateRequired(',
            '            $errors,',
            "            'name',",
            '            $this->name,',
            '        );',
            '        return $errors;',
            '    }',
            '}',
        ]);

        // A trailing comma after the last argument is the same call.
        self::assertCount(1, $findings);
        self::assertSame(7, $findings[0]->line);

        $findings = (new RequiredOnNonNullableStringDetector())->detect('Payload.php', [
            '<?php',
            'final class SignUpPayload',
            '{',
            "    protected string \$name = '';",
            '    public function validate(array $errors): array',
            '    {',
            '        $this->validateRequired(',
            "            \$errors, 'name',",
            '            $this->name',
            '        );',
            '        return $errors;',
            '    }',
            '}',
        ]);
        self::assertCount(1, $findings);
        self::assertSame(7, $findings[0]->line);
    }

    #[Test]
    public function a_call_whose_method_name_opens_the_next_line_is_reported_where_it_starts(): void
    {
        $findings = self::detect(["    protected string \$name = '';"], "        \$this->\n            validateRequired(\$errors, 'name', \$this->name);");

        self::assertCount(1, $findings);
        self::assertSame(8, $findings[0]->line);
    }

    #[Test]
    public function a_call_or_a_declaration_in_a_comment_or_a_string_is_no_match(): void
    {
        self::assertSame([], self::detect(["    protected string \$name = '';"], "        // \$this->validateRequired(\$errors, 'name', \$this->name);"));
        self::assertSame([], self::detect(["    protected ?string \$name = null; // was: protected string \$name"]));
        self::assertSame([], self::detect(["    protected string \$name = '';"], "        \$doc = '\$this->validateRequired(\$errors, \"name\", \$this->name)';"));
    }

    #[Test]
    public function a_property_belongs_to_the_class_that_declares_it(): void
    {
        $body = [
            '    public function validate(array $errors): array',
            '    {',
            "        \$this->validateRequired(\$errors, 'name', \$this->name);",
            '        return $errors;',
            '    }',
        ];

        $findings = (new RequiredOnNonNullableStringDetector())->detect('Two.php', [
            '<?php',
            'final class A',
            '{',
            "    public string \$name = '';",
            ...$body,
            '}',
            'final class B',
            '{',
            '    public ?string $name = null;',
            ...$body,
            '}',
        ]);

        self::assertCount(1, $findings, "only A's call is reported");
        self::assertSame(7, $findings[0]->line);
    }

    #[Test]
    public function a_property_the_file_does_not_declare_or_another_argument_is_left_alone(): void
    {
        self::assertSame([], self::detect(['    protected ?string $title = null;']));
        self::assertSame([], self::detect(["    protected string \$name = '';"], "        \$this->validateRequired(\$errors, 'name', \$name);"));
        self::assertSame([], self::detect(["    protected string \$name = '';"], "        \$this->validateNotBlank(\$errors, 'name', \$this->name);"));
    }
}
