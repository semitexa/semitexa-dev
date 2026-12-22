<?php

declare(strict_types=1);

namespace Semitexa\Dev\Tests\Unit\Ai\Verify;

use PHPUnit\Framework\TestCase;
use Semitexa\Dev\Application\Console\Command\AiVerifyCommand;
use Semitexa\Dev\Application\Service\Ai\Verify\VerificationPlan;
use Semitexa\Dev\Application\Service\Ai\Verify\VerificationResult;
use Semitexa\Dev\Application\Service\Ai\Verify\VerificationTarget;
use Semitexa\Dev\Application\Service\Ai\Verify\VerifyReportSerializer;
use Symfony\Component\Console\Output\BufferedOutput;

final class VerificationVerdictTest extends TestCase
{
    public function testRequiredGapsCannotBeHiddenBySuccessfulTargets(): void
    {
        $target = new VerificationTarget('syntax', 'syntax:a', 'test', []);
        $pass = new VerificationResult($target, 'pass', 0, 'clean');
        $fail = new VerificationResult($target, 'fail', 1, 'violation');
        $gap = new VerificationResult($target, 'incomplete', 1, 'could not run');
        $requiredSkip = new VerificationResult($target, 'skipped', 0, 'required check absent');
        $optionalSkip = new VerificationResult($target, 'skipped', 0, 'not applicable', required: false);
        $unknown = new VerificationResult($target, 'unrecognized', 0, 'not evidence');
        $verdict = new \ReflectionMethod(AiVerifyCommand::class, 'verdict');
        $report = new VerifyReportSerializer();
        $command = new AiVerifyCommand();
        foreach ([
            [[], 'incomplete', false],
            [[$pass], 'pass', true],
            [[$pass, $gap], 'incomplete', false],
            [[$pass, $requiredSkip], 'incomplete', false],
            [[$pass, $optionalSkip], 'pass', true],
            [[$optionalSkip], 'skipped', true],
            [[$pass, $unknown], 'incomplete', false],
            [[$fail, $gap], 'fail', false],
            [[$fail], 'fail', true],
        ] as [$results, $expectedVerdict, $expectedCompleted]) {
            self::assertSame($expectedVerdict, $verdict->invoke($command, $results));
            self::assertSame($expectedCompleted, $report->completed($results));
        }
    }

    public function testResultSerializationNamesOptionalityAndCompletion(): void
    {
        $target = new VerificationTarget('syntax', 'syntax:a', 'test', []);
        $row = (new VerifyReportSerializer())->serializeResult(
            new VerificationResult($target, 'skipped', 0, 'not applicable', required: false),
        );
        self::assertFalse($row['required']);
        self::assertFalse($row['completed']);
        self::assertSame('not applicable', $row['signal']);
    }

    /** One cut character in what a check printed made json_encode give false: a TypeError in place of the report. */
    public function testACutCharacterInACheckMessageDoesNotCostTheReport(): void
    {
        $target = new VerificationTarget('lint', 'lint:a', 'test', []);
        $result = new VerificationResult($target, 'fail', 1, "cut \xD0", diagnostics: [['message' => "cut \xD0"]]);
        $output = new BufferedOutput();

        // The envelope is what the trace takes, and it refuses what is not UTF-8.
        $envelope = (new \ReflectionMethod(AiVerifyCommand::class, 'buildEnvelope'))->invoke(new AiVerifyCommand(), new VerificationPlan('standard', 'standard', [], [$target]), [$result], 'fail');
        self::assertSame(["cut ?", "cut ?"], [$envelope['results'][0]['signal'], $envelope['violations'][0]['message']]);

        (new \ReflectionMethod(AiVerifyCommand::class, 'emitNdjson'))->invoke(new AiVerifyCommand(), $output, new VerificationPlan('standard', 'standard', [], [$target]), [$result], 'fail');

        $said = [];
        foreach (explode("\n", trim($output->fetch())) as $line) {
            $row = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            $said[$row['kind']] = $row['result']['signal'] ?? $row['message'] ?? null;
        }
        self::assertSame(["cut ?", "cut \u{FFFD}"], [$said['result'], $said['violation']]);
        self::assertArrayHasKey('verdict', $said);
    }
}
