<?php

declare(strict_types=1);

namespace {{moduleNs}}\Application\Resource\Response;

use Semitexa\Core\Attribute\AsResource;
use Semitexa\Core\Contract\ResourceInterface;
use Semitexa\Ssr\Application\Service\Http\Response\HtmlResponse;

#[AsResource(handle: '{{slug}}-app', template: '@project-layouts-{{module}}/pages/{{slug}}-app.html.twig')]
final class {{appClass}}AppResponse extends HtmlResponse implements ResourceInterface
{
}
