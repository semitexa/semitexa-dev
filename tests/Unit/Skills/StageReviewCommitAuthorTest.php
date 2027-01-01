<?php

declare(strict_types=1);

namespace Semitexa\Dev\Tests\Unit\Skills;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** A public repository with no author of its own takes the machine's, whose address may not be for the public. */
final class StageReviewCommitAuthorTest extends TestCase
{
    private string $repo;

    protected function setUp(): void
    {
        $this->repo = sys_get_temp_dir() . '/semitexa-author-' . uniqid('', true);
        mkdir($this->repo);
        $this->git('init -q -b develop');
        $this->git('-c user.name=t -c user.email=t@example.test commit -q --allow-empty -m before');
        file_put_contents($this->repo . '/changed.txt', 'a change');
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->repo));
    }

    #[Test]
    public function a_semitexa_repository_is_not_committed_to_with_the_address_of_the_machine(): void
    {
        $this->git('remote add origin nowhere');
        foreach (['git@github.com:semitexa/semitexa-new.git', 'https://github.com/semitexa/semitexa-new.git', 'ssh://git@github.com:22/semitexa/semitexa-new.git', 'ssh://git@ssh.github.com:443/semitexa/semitexa-new.git'] as $origin) {
            $this->git('remote set-url origin ' . $origin);
            [$exit, $said] = $this->commit();
            self::assertSame(1, $exit, $origin . ': ' . $said);
            self::assertStringContainsString('No author of its own', $said);
            self::assertSame('?? changed.txt', $this->git('status --porcelain'), 'nothing is staged');
        }

        $this->git('config user.email public@example.test');
        [$exit, $said] = $this->commit();
        self::assertSame(0, $exit, $said);
        self::assertSame('public@example.test', $this->git('log -1 --format=%ae'));
    }

    #[Test]
    public function a_repository_of_someone_else_takes_the_settings_git_takes(): void
    {
        $this->git('remote add origin nowhere');
        foreach (['git@github.com:someone/their-project.git', 'https://notgithub.com/semitexa/project.git', 'https://github.com/someone/semitexa/'] as $origin) {
            $this->git('remote set-url origin ' . $origin);
            file_put_contents($this->repo . '/changed.txt', $origin);
            [$exit, $said] = $this->commit();
            self::assertSame(0, $exit, $origin . ': ' . $said);
            self::assertSame('machine@example.test', $this->git('log -1 --format=%ae'));
        }
    }

    /** @return array{int, string} */
    private function commit(): array
    {
        $global = $this->repo . '/.git/machine-settings';
        file_put_contents($global, "[user]\n\tname = Machine\n\temail = machine@example.test\n");
        $script = dirname(__DIR__, 3) . '/resources/skills/review-prep/scripts/stage-review-commit.sh';
        exec(sprintf('GIT_CONFIG_GLOBAL=%s bash %s %s --message "a change" 2>&1', escapeshellarg($global), escapeshellarg($script), escapeshellarg($this->repo)), $output, $exit);

        return [$exit, implode("\n", $output)];
    }

    private function git(string $command): string
    {
        exec(sprintf('git -C %s %s 2>&1', escapeshellarg($this->repo), $command), $output, $exit);
        self::assertSame(0, $exit, implode("\n", $output));

        return implode("\n", $output);
    }
}
