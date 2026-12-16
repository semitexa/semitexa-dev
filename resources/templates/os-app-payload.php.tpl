<?php

declare(strict_types=1);

namespace {{moduleNs}}\Application\Payload\Request;

use {{moduleNs}}\Application\Resource\Response\{{appClass}}AppResponse;
use Semitexa\Authorization\Attribute\AsProtectedPayload;
use Semitexa\Os\Domain\Contract\OsContentSurfaceInterface;
use Semitexa\Os\Domain\Contract\OsMemberSurfaceInterface;

/**
 * The {{appTitle}} window. A console surface for the staff and for members:
 * it shows a person only their own {{itemsLabel}}.
 */
#[AsProtectedPayload(
    path: '{{entry}}',
    methods: ['GET'],
    responseWith: {{appClass}}AppResponse::class,
)]
final class {{appClass}}AppPayload implements OsContentSurfaceInterface, OsMemberSurfaceInterface
{
}
