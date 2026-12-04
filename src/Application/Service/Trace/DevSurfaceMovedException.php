<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Service\Trace;

use Semitexa\Core\Exception\DomainException;
use Semitexa\Core\Http\CarriesResponseHeadersInterface;
use Semitexa\Core\Http\HttpStatus;

/**
 * A 302 to the same developer surface under the project's *.localhost name.
 * See DevSurfacesUnderLocalhostName.
 */
final class DevSurfaceMovedException extends DomainException implements CarriesResponseHeadersInterface
{
    public function __construct(private readonly string $location)
    {
        parent::__construct('The developer tools open under ' . $location . '.');
    }

    public function getStatusCode(): HttpStatus
    {
        return HttpStatus::Found;
    }

    public function getErrorContext(): array
    {
        return ['location' => $this->location];
    }

    /** @return array<string, string> */
    public function headers(): array
    {
        return ['Location' => $this->location];
    }
}
