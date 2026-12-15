<?php

declare(strict_types=1);

namespace {{moduleNs}}\Application\Handler\PayloadHandler;

use {{moduleNs}}\Application\Payload\Request\{{appClass}}AppPayload;
use {{moduleNs}}\Application\Resource\Response\{{appClass}}AppResponse;
use Semitexa\Core\Attribute\AsPayloadHandler;
use Semitexa\Core\Contract\TypedHandlerInterface;

/** The {{appTitle}} window: the page is its template, the rows come from the feed. */
#[AsPayloadHandler(payload: {{appClass}}AppPayload::class, resource: {{appClass}}AppResponse::class)]
final class {{appClass}}AppHandler implements TypedHandlerInterface
{
    public function handle({{appClass}}AppPayload $payload, {{appClass}}AppResponse $resource): {{appClass}}AppResponse
    {
        return $resource;
    }
}
