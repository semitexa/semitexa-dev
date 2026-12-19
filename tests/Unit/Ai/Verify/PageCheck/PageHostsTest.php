<?php

declare(strict_types=1);

namespace Semitexa\Dev\Tests\Unit\Ai\Verify\PageCheck;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Dev\Application\Service\Ai\Verify\ChangedFile;
use Semitexa\Dev\Application\Service\Ai\Verify\PageCheckResult;
use Semitexa\Dev\Application\Service\Ai\Verify\PageCheckTargets;
use Semitexa\Dev\Application\Service\Ai\Verify\PageHosts;
use Semitexa\Dev\Application\Service\Ai\Verify\VerificationPlan;
use Semitexa\Dev\Application\Service\Ai\Verify\VerificationResult;
use Semitexa\Dev\Application\Service\Ai\Verify\VerificationTarget;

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
        'TENANT_NUM_MODULES' => 'Num',
        'TENANT_NUM_DOMAIN' => 'tenant.123',
    ];

    /** @var array<string, string|false> what each variable held before the test */
    private array $before = [];

    protected function setUp(): void
    {
        foreach (self::ENV as $key => $value) {
            $this->before[$key] = getenv($key);
            putenv("{$key}={$value}");
        }
    }

    protected function tearDown(): void
    {
        // Put back what was there, or its absence (review, dev#392).
        foreach ($this->before as $key => $value) {
            putenv($value === false ? $key : "{$key}={$value}");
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
        self::assertNull(PageHosts::forModule('Num'), 'tenant.123 reads as an address: no URL carries it as a host name');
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

    /** Review, dev#392: two tenants' '/' are two pages; a change opens its own tenant's, with its own route's file. */
    #[Test]
    public function two_tenants_on_one_path_are_two_pages(): void
    {
        $routes = [
            ['path' => '/', 'module' => 'Site', 'file' => 'src/modules/Site/Home.php'],
            ['path' => '/', 'module' => 'Docs', 'file' => 'src/modules/Docs/Home.php'],
        ];
        $docs = new ChangedFile('src/modules/Docs/src/Application/View/templates/pages/home.html.twig', ChangedFile::KIND_TEMPLATE);
        $site = new ChangedFile('src/modules/Site/src/Application/Static/css/site.css', ChangedFile::KIND_STYLESHEET);

        $one = PageCheckTargets::of([$docs], VerificationPlan::SCOPE_STANDARD, $routes);
        self::assertSame([['/', 'docs.example.test', 'src/modules/Docs/Home.php']], array_map(self::page(...), $one));
        self::assertSame('page:docs.example.test/', $one[0]->id);

        $both = PageCheckTargets::of([$docs, $site], VerificationPlan::SCOPE_STANDARD, $routes);
        self::assertSame([
            ['/', 'docs.example.test', 'src/modules/Docs/Home.php'],
            ['/', 'example.test', 'src/modules/Site/Home.php'],
        ], array_map(self::page(...), $both));
        self::assertSame([[$docs->path], [$site->path]], array_map(static fn (VerificationTarget $t): array => $t->triggeredBy, $both), 'each page answers only for its own change');
    }

    /** Review, dev#392: what the browser filed for another host is no evidence for this page. */
    #[Test]
    public function a_result_filed_for_another_host_is_not_this_pages(): void
    {
        $root = sys_get_temp_dir() . '/page-host-' . bin2hex(random_bytes(4));
        mkdir("{$root}/var/run/verify-e2e/run-1/pages", 0777, true);
        try {
            // What the other host saw: a redirect off site, which settlement would act on if it read it.
            $view = ['status' => 200, 'html' => true, 'findings' => [], 'stylesheets' => [], 'firstStatus' => 302, 'landed' => 'https://other.example/'];
            $modes = ['light' => $view, 'dark' => $view];
            file_put_contents("{$root}/var/run/verify-e2e/run-1/pages/" . PageCheckResult::fileName('/', 'example.test'), json_encode(['path' => '/', 'origin' => 'http://localhost:9502', 'host' => 'docs.example.test', 'openedAt' => microtime(true), 'modes' => $modes]));
            $target = new VerificationTarget(VerificationTarget::TYPE_PAGE, 'page:example.test/', 'test', [], commandInput: ['path' => '/', 'declared_in' => '', 'host' => 'example.test']);

            $result = (new PageCheckResult($root, 'run-1'))->check($target);

            self::assertSame(VerificationResult::STATUS_INCOMPLETE, $result->status);
            self::assertSame('/ was NOT opened on example.test: the page check filed it for another host', $result->signal);

            // Settlement reads the same file: a foreign host gives it nothing to settle with.
            $settled = (new PageCheckResult($root, 'run-1'))->settle([new VerificationResult($target, VerificationResult::STATUS_INCOMPLETE, 1, 'sent off site')]);
            self::assertSame(VerificationResult::STATUS_INCOMPLETE, $settled[0]->status);
            self::assertSame('sent off site', $settled[0]->signal);
        } finally {
            exec('rm -rf ' . escapeshellarg($root));
        }
    }

    /** @return array{string, string, string} */
    private static function page(VerificationTarget $target): array
    {
        return [(string) $target->commandInput['path'], (string) ($target->commandInput['host'] ?? ''), (string) $target->commandInput['declared_in']];
    }
}
