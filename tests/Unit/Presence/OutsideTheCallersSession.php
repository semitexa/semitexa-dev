<?php

declare(strict_types=1);

namespace Semitexa\Dev\Tests\Unit\Presence;

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use Semitexa\Dev\Application\Service\Ai\Presence\AgentRegistry;

/**
 * The agent session that runs the tests, set aside while a test works in a project of its own.
 *
 * With the caller's variables that project has the shared registry of sessions: under a session
 * that has ended its commands are refused, under a live one they leave their marks there.
 */
trait OutsideTheCallersSession
{
    /** @var array<string, string|false> what the caller exported */
    private array $callersSession = [];

    #[Before]
    protected function setTheCallersSessionAside(): void
    {
        foreach ([AgentRegistry::ENV, AgentRegistry::IMPLICIT_ENV, AgentRegistry::DIR_ENV, AgentRegistry::HOST_ROOT_ENV, 'SEMITEXA_AI_TRACE_ID'] as $name) {
            $this->callersSession[$name] = getenv($name);
            putenv($name);
        }
    }

    #[After]
    protected function putTheCallersSessionBack(): void
    {
        foreach ($this->callersSession as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
        }
        $this->callersSession = [];
    }
}
