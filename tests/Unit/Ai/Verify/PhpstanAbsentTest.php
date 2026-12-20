<?php

declare(strict_types=1);

namespace Semitexa\Dev\Tests\Unit\Ai\Verify;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Dev\Application\Console\Command\AiVerifyCommand;
use Semitexa\Dev\Application\Service\Ai\Verify\ChangedFile;
use Semitexa\Dev\Application\Service\Ai\Verify\Phpstan\PhpstanRunner;
use Semitexa\Dev\Application\Service\Ai\Verify\VerificationExecutor;
use Semitexa\Dev\Application\Service\Ai\Verify\VerificationPlan;
use Semitexa\Dev\Application\Service\Ai\Verify\VerificationResult;
use Semitexa\Dev\Application\Service\Ai\Verify\VerificationTarget;
use Symfony\Component\Console\Application;

/**
 * A project with no phpstan is told how to add it instead of never passing a verify run
 * (idea-consumer-install-has-no-phpstan-so-verify-never-passes, seen on a project made before
 * semitexa/ultimate shipped phpstan).
 */
final class PhpstanAbsentTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/semitexa-no-phpstan-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/src', 0777, true);
        file_put_contents($this->root . '/src/Shop.php', "<?php\nfinal class Shop {}\n");
    }

    protected function tearDown(): void
    {
        @unlink($this->root . '/src/Shop.php');
        @unlink($this->root . '/composer.json');
        @rmdir($this->root . '/src');
        @rmdir($this->root);
    }

    #[Test]
    public function a_project_that_never_asked_for_phpstan_is_told_how_and_is_not_held_back(): void
    {
        file_put_contents($this->root . '/composer.json', json_encode(['require-dev' => ['phpunit/phpunit' => '^10.5']]));

        $result = $this->phpstanDi();

        self::assertSame([VerificationResult::STATUS_SKIPPED, 0, false], [$result->status, $result->exitCode, $result->required]);
        self::assertSame(PhpstanRunner::NOT_IN_PROJECT, $result->signal);
        self::assertStringContainsString('composer require --dev phpstan/phpstan', $result->signal);
        // The bytes the skip was decided on travel with it to the receipt (review, dev#393).
        self::assertSame(['composer.json' => hash_file('sha256', $this->root . '/composer.json')], $result->waivedOn);
        $passed = new VerificationResult(new VerificationTarget(VerificationTarget::TYPE_SYNTAX, 'syntax', 'r', ['src/Shop.php']), VerificationResult::STATUS_PASS, 0, 'ok');
        self::assertSame('pass', (new \ReflectionMethod(AiVerifyCommand::class, 'verdict'))->invoke(new AiVerifyCommand(), [$passed, $result]));
    }

    #[Test]
    public function a_project_that_asks_for_phpstan_but_has_not_installed_it_cannot_pass(): void
    {
        file_put_contents($this->root . '/composer.json', json_encode(['require-dev' => ['phpstan/phpstan' => '2.1.40']]));

        $result = $this->phpstanDi();

        self::assertSame([VerificationResult::STATUS_INCOMPLETE, 1, true], [$result->status, $result->exitCode, $result->required]);
        self::assertSame(PhpstanRunner::NOT_INSTALLED, $result->signal);
    }

    /** Review, dev#391: a gate that cannot read composer.json fails rather than skips. */
    #[Test]
    public function an_unreadable_or_missing_composer_json_cannot_pass(): void
    {
        foreach (['{not json', null, '[]', '{"require":"phpstan/phpstan"}', '{"require-dev":[]}'] as $content) {
            @unlink($this->root . '/composer.json');
            if ($content !== null) {
                file_put_contents($this->root . '/composer.json', $content);
            }

            $result = $this->phpstanDi();

            self::assertSame([VerificationResult::STATUS_INCOMPLETE, true], [$result->status, $result->required], (string) $content);
            self::assertSame(PhpstanRunner::MANIFEST_UNREADABLE, $result->signal);
        }
    }

    /** Review, dev#391: an object with no dependency sections asks for nothing: an opt-out. */
    #[Test]
    public function an_empty_manifest_object_is_an_opt_out(): void
    {
        file_put_contents($this->root . '/composer.json', '{}');

        $result = $this->phpstanDi();

        self::assertSame([VerificationResult::STATUS_SKIPPED, false], [$result->status, $result->required]);
        self::assertSame(PhpstanRunner::NOT_IN_PROJECT, $result->signal);
    }

    #[Test]
    public function the_runner_reads_the_declaration_from_either_section(): void
    {
        foreach (['require', 'require-dev'] as $section) {
            file_put_contents($this->root . '/composer.json', json_encode([$section => ['phpstan/phpstan' => '^2.1']]));
            self::assertTrue((new PhpstanRunner($this->root))->declared(), $section);
        }
        file_put_contents($this->root . '/composer.json', '{not json');
        self::assertFalse((new PhpstanRunner($this->root))->declared(), 'an unreadable composer.json declares nothing');
        self::assertNull((new PhpstanRunner($this->root))->binary());
        self::assertSame('/usr/bin/true', (new PhpstanRunner($this->root, phpstanBinary: '/usr/bin/true'))->binary());
    }

    private function phpstanDi(): VerificationResult
    {
        $target = new VerificationTarget(VerificationTarget::TYPE_PHPSTAN_DI, 'phpstan_di:1-files', 'a service changed', ['src/Shop.php']);
        $plan = new VerificationPlan(VerificationPlan::SCOPE_STANDARD, VerificationPlan::SCOPE_STANDARD, [new ChangedFile('src/Shop.php', ChangedFile::KIND_SERVICE)], [$target]);
        $results = (new VerificationExecutor(new Application(), $this->root, phpstanRunner: new PhpstanRunner($this->root)))->execute($plan);
        self::assertCount(1, $results);

        return $results[0];
    }
}
