<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Service\Ai\Verify\Structure;

/**
 * Says whether a PHP source declares a scheduled job: a class that carries
 * `#[AsScheduledJob]` or implements `ScheduledJobInterface`.
 *
 * A job is recognised by what the class declares, never by its basename: a
 * job need not end in `Job.php`, and a `*Job.php` file may be a queue message.
 * The source is tokenised, so the attribute quoted in a docblock or shown in
 * a string (the scheduler's own capability example) is not a job.
 */
final class ScheduledJobDeclaration
{
    private const ATTRIBUTE = 'AsScheduledJob';
    private const CONTRACT  = 'ScheduledJobInterface';

    public static function in(string $source): bool
    {
        return ClassDeclaration::declares($source, self::ATTRIBUTE, self::CONTRACT);
    }
}
