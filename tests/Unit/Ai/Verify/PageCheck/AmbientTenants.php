<?php

declare(strict_types=1);

namespace Semitexa\Dev\Tests\Unit\Ai\Verify\PageCheck;

/**
 * The project's own TENANT_* variables, set aside while a test declares the tenants it means.
 *
 * Tenants are read from the whole environment (TenantModuleScopeResolver walks getenv()), so a
 * project that runs the suite with tenants of its own changed what a test saw: the release clone's
 * TENANT_SEMITEXA_MODULES=semitexa-site came before the test's tenant by id, and its
 * TENANT_DEMO_MODULES=semitexa-demo gave a page a host the test never declared.
 */
trait AmbientTenants
{
    /** @var array<string, string> what was set aside, to be put back */
    private array $ambientTenants = [];

    private function setAmbientTenantsAside(): void
    {
        foreach (getenv() ?: [] as $key => $value) {
            if (is_string($key) && str_starts_with($key, 'TENANT_') && is_string($value)) {
                $this->ambientTenants[$key] = $value;
                putenv($key);
            }
        }
    }

    private function putAmbientTenantsBack(): void
    {
        foreach ($this->ambientTenants as $key => $value) {
            putenv("{$key}={$value}");
        }
        $this->ambientTenants = [];
    }
}
