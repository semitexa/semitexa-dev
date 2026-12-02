<?php

declare(strict_types=1);

namespace Semitexa\Dev\Tests\Unit\Capability\Fixtures;

use Semitexa\Core\Attribute\AsPayloadHandler;
use Semitexa\Core\Http\Response\ResourceResponse;

/**
 * A handler of this package's own for `ai:invoke --handler=… --preview`:
 * a route (`/`) exists only where the demo is installed (CodeRabbit, dev#341).
 * Its payload carries no route, so nothing can reach it over HTTP.
 */
#[AsPayloadHandler(payload: ContractProbePayload::class, resource: ResourceResponse::class)]
final class ContractProbeHandler
{
    public function handle(ContractProbePayload $payload, ResourceResponse $resource): ResourceResponse
    {
        return $resource;
    }
}
