<?php

declare(strict_types=1);

namespace Semitexa\Dev\Tests\Unit\Ai\Verify\PageCheck;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Contract\ServedPerSiteInterface;
use Semitexa\Core\Discovery\AttributeDiscovery;
use Semitexa\Core\ModuleRegistry;
use Semitexa\Dev\Application\Service\Ai\Verify\ChangedFile;
use Semitexa\Dev\Application\Service\Ai\Verify\NamedPages;
use Semitexa\Dev\Application\Service\Ai\Verify\PageCheckTargets;
use Semitexa\Dev\Application\Service\Ai\Verify\PageHosts;
use Semitexa\Dev\Application\Service\Ai\Verify\PageRoutes;
use Semitexa\Dev\Application\Service\Ai\Verify\PageUsers;
use Semitexa\Dev\Application\Service\Ai\Verify\VerificationPlan;
use Semitexa\Dev\Application\Service\Ai\Verify\VerificationTarget;

/**
 * Two routes may have one address, and the router takes one of them on each host. The check opened the address for
 * either, so a change of the page nobody gets passed on the look of the other one
 * (tk-verify-asks-the-router-which-page-answers).
 */
final class PageTheRouterGivesTest extends TestCase implements ServedPerSiteInterface
{
    use AmbientTenants;

    private const ENV = [
        'TENANT_SHOP_MODULES' => 'Shop',
        'TENANT_SHOP_DOMAIN' => 'shop.test',
        'TENANT_CLUB_MODULES' => 'Club',
        'TENANCY_BASE_DOMAIN' => 'sites.test',
        'PLAYWRIGHT_PUBLIC_URL' => '',
        'PLAYWRIGHT_BASE_URL' => 'http://127.0.0.1:9502',
    ];

    /** @var array<string, string|false> */
    private array $before = [];

    protected function setUp(): void
    {
        $this->setAmbientTenantsAside();
        foreach (self::ENV as $name => $value) {
            $this->before[$name] = getenv($name);
            putenv("{$name}={$value}");
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->before as $name => $value) {
            putenv($value === false ? $name : "{$name}={$value}");
        }
        $this->putAmbientTenantsBack();
    }

    /** Stands for a payload that this site does not serve. */
    public static function isServedOn(string $tenantId): bool
    {
        return false;
    }

    /** @return iterable<string, array{string|null, string|null}> */
    public static function hosts(): iterable
    {
        yield 'the domain of a tenant' => ['shop.test', 'shop'];
        yield 'one of several of a tenant' => ['club-two.test', 'club'];
        yield 'under the base domain' => ['club.sites.test', 'club'];
        yield 'two labels under it' => ['a.club.sites.test', null];
        yield 'the base domain itself' => ['sites.test', ''];
        yield 'the base URL, an address' => [null, ''];
        yield 'a name of the network' => ['localhost', ''];
        yield 'a site the environment does not know' => ['elsewhere.test', null];
    }

    #[Test]
    #[DataProvider('hosts')]
    public function a_host_is_whose_the_environment_says(?string $host, ?string $tenant): void
    {
        putenv('TENANT_CLUB_DOMAINS=club-one.test, Club-Two.test');
        try {
            self::assertSame($tenant, PageHosts::tenantOf($host));
        } finally {
            putenv('TENANT_CLUB_DOMAINS');
        }
    }

    #[Test]
    public function the_page_the_router_gives_there_is_opened_and_the_other_is_said_not_to_be(): void
    {
        $routes = [self::route('Site', '/'), self::route('Blog', '/'), self::route('Blog', '/blog'), self::route('Shop', '/', ['shop'])];

        self::assertSame(['page:/'], $this->opened($routes, 'Site'));
        self::assertSame(['page:shop.test/'], $this->opened($routes, 'Shop'), 'on its own host its tenant\'s route goes first');
        self::assertSame(['page:/blog'], $this->opened($routes, 'Blog'));
        self::assertSame(['/ was NOT opened: it would show page.css, but the router gives that address to Site'], $this->unopened($routes, 'Blog'));
        self::assertSame([], $this->unopened($routes, 'Site'));
        self::assertSame([], $this->unopened($routes, 'Shop'));
    }

    /** The base URL may be a tenant's own host: its route goes first there. */
    #[Test]
    public function on_a_tenants_base_url_its_route_goes_before_one_of_every_site(): void
    {
        $routes = [self::route('Site', '/'), self::route('Shop', '/', ['shop'])];
        putenv('PLAYWRIGHT_BASE_URL=http://shop.test');

        self::assertSame(['page:shop.test/'], $this->opened($routes, 'Shop'));
        self::assertSame([], $this->opened($routes, 'Site'));
        self::assertSame(['/ was NOT opened: it would show page.css, but the router gives that address to Shop'], $this->unopened($routes, 'Site'));
        // Named, it is that one page, listed once.
        self::assertSame([['Shop', null]], $this->named($routes, '/'));
    }

    #[Test]
    public function a_page_of_a_tenant_with_no_known_address_is_not_opened_on_another_site(): void
    {
        $routes = [self::route('Club', '/members', ['club'])];
        $why = 'it answers only for club, and no address here is known as theirs: set TENANT_CLUB_DOMAIN';

        self::assertSame([], $this->opened($routes, 'Club'));
        self::assertSame(["/members was NOT opened: it would show page.css, but {$why}"], $this->unopened($routes, 'Club'));
        self::assertSame([['', $why]], $this->named($routes, '/members'));

        putenv('PLAYWRIGHT_BASE_URL=http://club.sites.test');
        self::assertSame(['page:/members'], $this->opened($routes, 'Club'), 'the base URL is that tenant\'s');
        putenv('PLAYWRIGHT_BASE_URL=http://elsewhere.test');
        self::assertSame(['page:/members'], $this->opened($routes, 'Club'), 'whose the base URL is, is not known here: opened, as before');
        self::assertSame([['Club', null]], $this->named($routes, '/members'));
    }

    #[Test]
    public function a_payload_this_site_does_not_serve_is_no_page_of_it(): void
    {
        $routes = [['class' => self::class] + self::route('Site', '/connect')];

        self::assertSame([], $this->opened($routes, self::class));
        self::assertSame(['/connect was NOT opened: it would show page.css, but its payload is not served on this site (isServedOn())'], $this->unopened($routes, self::class));
    }

    /** No record named for it would open it: the address of every record is another route's. */
    #[Test]
    public function a_page_with_a_parameter_that_nobody_gets_asks_for_no_record(): void
    {
        $root = sys_get_temp_dir() . '/page-given-' . bin2hex(random_bytes(4));
        $template = static fn (string $module): string => "src/modules/{$module}/src/Application/View/templates/pages/one.html.twig";
        $routes = array_map(static fn (array $route): array => ['template' => "@project-layouts-{$route['module']}/pages/one.html.twig"] + $route, $this->listed([self::route('Site', '/news/{slug}'), self::route('Blog', '/news/{slug}')]));
        $said = static fn (string $module): array => array_map(static fn (VerificationTarget $t): mixed => $t->commandInput['unopened'] ?? null, PageCheckTargets::of([new ChangedFile($template($module), ChangedFile::KIND_TEMPLATE)], VerificationPlan::SCOPE_STANDARD, $routes, new PageUsers($root, $routes)));
        try {
            foreach (['Site', 'Blog'] as $module) {
                mkdir(\dirname("{$root}/{$template($module)}"), 0777, true);
                file_put_contents("{$root}/{$template($module)}", '<b></b>');
            }

            self::assertSame(['/news/{slug} was NOT opened: it renders one.html.twig, and its address needs a record. Name one that exists here in ' . NamedPages::SETTING], $said('Site'));
            self::assertSame(['/news/{slug} was NOT opened: it would show one.html.twig, but the router gives that address to Site'], $said('Blog'));
        } finally {
            exec('rm -rf ' . escapeshellarg($root));
        }
    }

    /** With no page of its own known, a file is looked at on the project's pages: those the router gives. */
    #[Test]
    public function a_files_fallback_is_a_page_somebody_gets(): void
    {
        $routes = [self::route('Site', '/'), self::route('Blog', '/')];
        $targets = PageCheckTargets::of([new ChangedFile('packages/semitexa-theme/src/Application/Static/css/page.css', ChangedFile::KIND_STYLESHEET)], VerificationPlan::SCOPE_STANDARD, $this->listed($routes));

        self::assertSame(['page:/'], array_map(static fn (VerificationTarget $t): string => $t->id, $targets));
        self::assertTrue(PageCheckTargets::isOpened($targets[0]));
    }

    /**
     * @param list<string> $tenants
     * @return array<string, mixed> a route as discovery gives it, its class named after its module
     */
    private static function route(string $module, string $path, array $tenants = []): array
    {
        return ['class' => $module, 'path' => $path, 'methods' => ['GET'], 'accessType' => 'public', 'tenantScopes' => $tenants];
    }

    /**
     * @param list<array<string, mixed>> $routes
     * @param list<string> $named
     * @return list<array{path: string, module: string, file: string, template: string, slots: list<string>, sources: list<string>, named?: true, hidden?: string, problem?: string, blocks?: bool}>
     */
    private function listed(array $routes, array $named = []): array
    {
        $modules = $this->createStub(ModuleRegistry::class);
        $modules->method('getModuleNameForClass')->willReturnCallback(static fn (string $class): string => $class);
        $discovery = $this->createStub(AttributeDiscovery::class);
        $discovery->method('getEnrichedRoutes')->willReturn($routes);

        return PageRoutes::of($discovery, $modules, named: $named);
    }

    /**
     * @param list<array<string, mixed>> $routes
     * @return list<VerificationTarget> for a changed stylesheet of the module
     */
    private function targets(array $routes, string $module): array
    {
        return PageCheckTargets::of([new ChangedFile("src/modules/{$module}/src/Application/Static/css/page.css", ChangedFile::KIND_STYLESHEET)], VerificationPlan::SCOPE_STANDARD, $this->listed($routes));
    }

    /**
     * @param list<array<string, mixed>> $routes
     * @return list<string>
     */
    private function opened(array $routes, string $module): array
    {
        return array_values(array_map(static fn (VerificationTarget $t): string => $t->id, array_filter($this->targets($routes, $module), PageCheckTargets::isOpened(...))));
    }

    /**
     * @param list<array<string, mixed>> $routes
     * @return list<mixed>
     */
    private function unopened(array $routes, string $module): array
    {
        return array_values(array_map(static fn (VerificationTarget $t): mixed => $t->commandInput['unopened'] ?? null, array_filter($this->targets($routes, $module), static fn (VerificationTarget $t): bool => !PageCheckTargets::isOpened($t))));
    }

    /**
     * @param list<array<string, mixed>> $routes
     * @return list<array{string, string|null}> whose page the named address is, and why not
     */
    private function named(array $routes, string $address): array
    {
        $listed = array_values(array_filter($this->listed($routes, [$address]), static fn (array $r): bool => ($r['named'] ?? false) || isset($r['problem'])));

        return array_map(static fn (array $r): array => [$r['module'], $r['problem'] ?? null], $listed);
    }
}
