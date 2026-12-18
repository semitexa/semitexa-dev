<?php

declare(strict_types=1);

namespace Semitexa\Dev\Tests\Unit\Ai\Verify\PageCheck;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Dev\Application\Service\Ai\Verify\ChangedFile;
use Semitexa\Dev\Application\Service\Ai\Verify\PageCheckTargets;
use Semitexa\Dev\Application\Service\Ai\Verify\PageHosts;
use Semitexa\Dev\Application\Service\Ai\Verify\VerificationPlan;

/**
 * A page of a module a tenant serves is opened on that tenant's host: on the bare base URL '/'
 * was another site's fallback and /blog a 404 (idea-verify-page-check-needs-tenant-origin).
 */
final class PageHostsTest extends TestCase
{
    private const ENV = [
        'TENANT_SITE_MODULES' => 'Site, semitexa-site',
        'TENANT_SITE_DOMAIN' => 'Example.test',
        'TENANT_DOCS_MODULES' => 'Docs, semitexa-demo',
        'TENANT_DOCS_DOMAIN' => 'docs.example.test',
        'TENANT_BARE_MODULES' => 'Bare',
        'TENANT_ODD_MODULES' => 'Odd',
        'TENANT_ODD_DOMAIN' => 'odd.test --no-sandbox',
    ];

    protected function setUp(): void
    {
        foreach (self::ENV as $key => $value) {
            putenv("{$key}={$value}");
        }
    }

    protected function tearDown(): void
    {
        foreach (array_keys(self::ENV) as $key) {
            putenv($key);
        }
    }

    #[Test]
    public function a_module_is_opened_on_the_host_of_the_tenant_that_serves_it(): void
    {
        self::assertSame('example.test', PageHosts::forModule('semitexa-site'));
        self::assertSame('docs.example.test', PageHosts::forModule('Docs'));
        self::assertSame('docs.example.test', PageHosts::forModule('semitexa-demo'));
        self::assertNull(PageHosts::forModule('Guestbook'), 'no tenant names it: the base URL');
        self::assertNull(PageHosts::forModule('Bare'), 'its tenant has no domain');
        self::assertNull(PageHosts::forModule('Odd'), 'a domain that is no plain host name never reaches the browser');
        self::assertNull(PageHosts::forModule(''));
    }

    #[Test]
    public function each_page_carries_its_tenant_host_and_the_listed_line_names_it(): void
    {
        $routes = [
            ['path' => '/blog', 'module' => 'Site'],
            ['path' => '/guide', 'module' => 'Docs'],
            ['path' => '/about', 'module' => 'Guestbook'],
        ];
        $targets = PageCheckTargets::of([new ChangedFile('src/x.css', ChangedFile::KIND_STYLESHEET)], VerificationPlan::SCOPE_STANDARD, $routes);
        $lines = array_map(PageHosts::line(...), $targets);
        sort($lines);

        self::assertSame(["/about", "/blog\texample.test", "/guide\tdocs.example.test"], $lines);
    }
}
