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
    use AmbientTenants;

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
        'TENANT_HEX_MODULES' => 'Shared',
        'TENANT_HEX_DOMAIN' => 'tenant.0x123',
        'TENANT_OK_MODULES' => 'Shared',
        'TENANT_OK_DOMAIN' => 'shared.example.test',
        'TENANT_HEXONLY_MODULES' => 'HexOnly',
        'TENANT_HEXONLY_DOMAIN' => 'tenant.0x1F',
        'TENANT_AADDR_MODULES' => 'Mixed, IpOnly',
        'TENANT_AADDR_DOMAIN' => '10.0.0.5',
        'TENANT_ZNAME_MODULES' => 'Mixed',
        'TENANT_ZNAME_DOMAIN' => 'mixed.example.test',
        'TENANT_IPA_MODULES' => 'TwoAddresses',
        'TENANT_IPA_DOMAIN' => '10.0.0.7',
        'TENANT_IPB_MODULES' => 'TwoAddresses',
        'TENANT_IPB_DOMAIN' => '127.0.0.1',
        // Review, dev#397: what a second parser made of 0x1000…0 and 127.0.0.09, so a regression is caught.
        'TENANT_IPC_MODULES' => 'TwoAddresses',
        'TENANT_IPC_DOMAIN' => '0.0.0.0',
        'TENANT_IPD_MODULES' => 'TwoAddresses',
        'TENANT_IPD_DOMAIN' => '127.0.0.9',
        'PLAYWRIGHT_PUBLIC_URL' => '',
        'PLAYWRIGHT_BASE_URL' => 'http://127.0.0.1:9502',
    ];

    /** @var array<string, string|false> what each variable held before the test */
    private array $before = [];

    protected function setUp(): void
    {
        $this->setAmbientTenantsAside();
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
        $this->putAmbientTenantsBack();
    }

    #[Test]
    public function a_module_is_opened_on_the_host_of_the_tenant_that_serves_it(): void
    {
        self::assertSame('example.test', PageHosts::forModule('semitexa-site'));
        self::assertSame('docs.example.test', PageHosts::forModule('Docs'));
        self::assertSame('docs.example.test', PageHosts::forModule('semitexa-demo'));
        self::assertNull(PageHosts::forModule('Guestbook'), 'no tenant names it: the base URL');
        self::assertNull(PageHosts::forModule('Bare'), 'its tenant has no domain');
        self::assertSame('odd.test?--no-sandbox', PageHosts::forModule('Odd'), 'kept as the tenant\'s, with nothing but a host name\'s characters');
        self::assertFalse(PageHosts::usable('odd.test?--no-sandbox'));
        self::assertNull(PageHosts::forModule(''));
        // tk-page-check-stylesheet-credit-by-origin: a canonical IPv4 literal is that address already.
        self::assertTrue(PageHosts::usable('127.0.0.1'));
        self::assertTrue(PageHosts::usable('10.20.30.255'));
        self::assertFalse(PageHosts::usable('127.1'), 'not canonical: a URL rewrites it');
        self::assertFalse(PageHosts::usable('010.0.0.1'), 'a leading zero reads as octal');
        self::assertFalse(PageHosts::usable('256.0.0.1'));
        self::assertSame('mixed.example.test', PageHosts::forModule('Mixed'), 'a host name before an address, whatever the tenant order (review, dev#395)');
        self::assertSame('10.0.0.5', PageHosts::forModule('IpOnly'), 'an address when it is all there is');
        // tk-page-check-ip-tenant-matching-base-host: the spec opens only the address the base URL is on.
        self::assertSame('127.0.0.1', PageHosts::forModule('TwoAddresses'), 'of two addresses, the base URL\'s, though it comes second by id');
        putenv('PLAYWRIGHT_BASE_URL=http://10.0.0.7:9502');
        self::assertSame('10.0.0.7', PageHosts::forModule('TwoAddresses'));
        putenv('PLAYWRIGHT_BASE_URL=http://localhost:9502');
        self::assertSame('10.0.0.7', PageHosts::forModule('TwoAddresses'), 'neither is the base URL\'s: the first by id, left incomplete by the spec');
        putenv('PLAYWRIGHT_PUBLIC_URL=http://127.0.0.1:8080');
        self::assertSame('127.0.0.1', PageHosts::forModule('TwoAddresses'), 'the public URL wins over the base URL, as in the spec');
        putenv('PLAYWRIGHT_PUBLIC_URL=0');
        putenv('PLAYWRIGHT_BASE_URL=http://127.0.0.1:9502');
        self::assertSame('10.0.0.7', PageHosts::forModule('TwoAddresses'), "a public URL of '0' is set, as the spec's || reads it: no URL, the first by id");
        putenv('PLAYWRIGHT_PUBLIC_URL=');
        // Review, dev#397: one URL form, read the same by PHP and by new URL(); any other is no host.
        foreach ([' http://127.0.0.1:9502 ', 'https://127.0.0.1', 'http://127.0.0.1:65535', 'http://127.0.0.1:9502/path?x=1#top'] as $base) {
            putenv('PLAYWRIGHT_BASE_URL=' . $base);
            self::assertSame('127.0.0.1', PageHosts::forModule('TwoAddresses'), $base);
        }
        foreach (['http://127.1:9502', 'http://0x7f.0.0.1:9502', 'http://127.0.0.09:9502', 'http://0x10000000000000000:9502', 'http://%31%32%37.0.0.1:9502', 'http://10.0.0.9\\@127.0.0.1:9502', 'http://u@127.0.0.1:9502', 'http://127.0.0.1:99999', 'http://127.0.0.1:9502\\x'] as $base) {
            putenv('PLAYWRIGHT_BASE_URL=' . $base);
            self::assertSame('10.0.0.7', PageHosts::forModule('TwoAddresses'), $base . ' is not the one form: the first by id, as before');
        }
        self::assertSame('tenant.123', PageHosts::forModule('Num'));
        self::assertFalse(PageHosts::usable('tenant.123'), 'tenant.123 reads as an address: no URL carries it as a host name');
        self::assertTrue(PageHosts::usable('docs.example.test'));
        self::assertFalse(PageHosts::usable('tenant.0x123'), 'a hex last label is an address to a URL too');
        self::assertTrue(PageHosts::usable('tenant.0xbox'), 'not hex: a name');
        self::assertSame('shared.example.test', PageHosts::forModule('Shared'), 'a tenant with a usable domain is chosen over one without');
        self::assertSame('tenant.0x1f', PageHosts::forModule('HexOnly'), 'with none usable, the page stays the tenant\'s');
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

    /** Review, dev#392: a tenant's page whose domain no URL carries is never passed on the base page. */
    #[Test]
    public function a_tenant_page_on_an_unusable_domain_stays_incomplete_even_when_the_base_page_is_clean(): void
    {
        $targets = PageCheckTargets::of([new ChangedFile('src/x.css', ChangedFile::KIND_STYLESHEET)], VerificationPlan::SCOPE_STANDARD, [['path' => '/', 'module' => 'Num']]);
        self::assertSame(['page:tenant.123/'], array_map(static fn (VerificationTarget $t): string => $t->id, $targets));
        self::assertSame(["/\ttenant.123"], array_map(PageHosts::line(...), $targets));

        $root = sys_get_temp_dir() . '/page-host-' . bin2hex(random_bytes(4));
        mkdir("{$root}/var/run/verify-e2e/run-1/pages", 0777, true);
        try {
            // A clean base page, and a clean result even filed under the tenant's name.
            $view = ['status' => 200, 'html' => true, 'findings' => [], 'stylesheets' => []];
            foreach (['' => '', 'tenant.123' => 'tenant.123'] as $file => $host) {
                file_put_contents("{$root}/var/run/verify-e2e/run-1/pages/" . PageCheckResult::fileName('/', $file), json_encode(['path' => '/', 'origin' => 'http://localhost:9502', 'host' => $host, 'openedAt' => microtime(true), 'modes' => ['light' => $view, 'dark' => $view]]));
            }

            $result = (new PageCheckResult($root, 'run-1'))->check($targets[0]);

            self::assertSame(VerificationResult::STATUS_INCOMPLETE, $result->status);
            self::assertSame("/ was NOT opened: its tenant's domain tenant.123 is not a host name a URL can carry; fix TENANT_<ID>_DOMAIN", $result->signal);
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
