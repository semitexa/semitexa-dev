<?php

declare(strict_types=1);

namespace Semitexa\Dev\Tests\Unit\Ai\Verify\PageCheck;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Discovery\AttributeDiscovery;
use Semitexa\Core\ModuleRegistry;
use Semitexa\Dev\Application\Service\Ai\Verify\ChangedFile;
use Semitexa\Dev\Application\Service\Ai\Verify\PageCheckResult;
use Semitexa\Dev\Application\Service\Ai\Verify\PageCheckTargets;
use Semitexa\Dev\Application\Service\Ai\Verify\PageHosts;
use Semitexa\Dev\Application\Service\Ai\Verify\PageRoutes;
use Semitexa\Dev\Application\Service\Ai\Verify\PageUsers;
use Semitexa\Dev\Application\Service\Ai\Verify\VerificationPlan;
use Semitexa\Dev\Application\Service\Ai\Verify\VerificationResult;
use Semitexa\Dev\Application\Service\Ai\Verify\VerificationTarget;

/**
 * A changed template of a page behind a sign-in was opened by nobody and nobody said so, and an agent made such a page
 * public to have it seen (tk-guard-page-check-guest-protected). With no account the check opens it as a guest.
 */
final class GuestOfAProtectedPageTest extends TestCase
{
    use AmbientTenants;

    private const RUN = '/var/run/verify-e2e/run-1';
    private const REFUSED = ['status' => 401, 'ended' => 401, 'html' => true, 'empty' => false, 'trace' => false, 'sent' => '/account', 'landed' => '/account', 'findings' => [], 'stylesheets' => []];
    private const SENT = ['status' => 200, 'ended' => 200, 'sent' => '/sign-in', 'landed' => '/sign-in'] + self::REFUSED;

    private string $root;

    protected function setUp(): void
    {
        $this->setAmbientTenantsAside();
        $this->root = sys_get_temp_dir() . '/page-guest-' . bin2hex(random_bytes(4));
        mkdir($this->root . self::RUN . '/pages', 0777, true);
        mkdir(\dirname($this->root . '/' . self::template('account')), 0777, true);
        foreach (['account', 'home', 'card'] as $name) {
            file_put_contents($this->root . '/' . self::template($name), $name === 'card' ? '<b></b>' : "{% include '@project-layouts-Shop/pages/card.html.twig' %}");
        }
    }

    protected function tearDown(): void
    {
        putenv('TENANT_SHOP_MODULES');
        putenv('TENANT_SHOP_DOMAIN');
        $this->putAmbientTenantsBack();
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    #[Test]
    public function a_protected_page_whose_template_changed_is_opened_as_a_guest(): void
    {
        $targets = $this->targets('account', [self::route('/account'), self::route('/', 'public', 'home')]);

        self::assertSame(["/", "/account\t\tguest"], self::lines($targets), 'the pages of the module are opened as before, and that one as a guest');
        self::assertSame([self::template('account')], $targets[1]->triggeredBy);
        self::assertStringContainsString('opened as a guest', $targets[1]->reason);

        // One that is shown by both: the public page shows the change, the other one how a guest is met.
        self::assertSame(["/", "/account\t\tguest"], self::lines($this->targets('card', [self::route('/account'), self::route('/', 'public', 'home')])));
        self::assertSame(["/"], self::lines($this->targets('home', [self::route('/account'), self::route('/', 'public', 'home')])), 'a protected page that does not show the template is left alone');
    }

    #[Test]
    public function with_an_account_it_is_a_page_like_any_other(): void
    {
        self::assertSame(["/account"], self::lines($this->targets('account', [self::route('/account')], signedIn: true)));
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function noPages(): iterable
    {
        yield 'one with a record in its address' => [self::route('/orders/{id}')];
        yield 'one that acts when it is opened' => [self::route('/account/delete')];
        yield 'one for a machine' => [self::route('/hook', 'service')];
        yield 'one that gives no page' => [['produces' => ['application/json']] + self::route('/account.json')];
        yield 'an API' => [self::route('/api/account')];
        yield 'one that takes a form only' => [['methods' => ['POST']] + self::route('/account')];
    }

    /** @param array<string, mixed> $route */
    #[Test]
    #[DataProvider('noPages')]
    public function what_no_guest_opens_in_a_browser_is_not_opened(array $route): void
    {
        self::assertSame([], self::lines($this->targets('account', [$route])));
    }

    #[Test]
    public function a_few_stand_for_all_and_a_page_the_router_gives_away_is_none(): void
    {
        $routes = array_map(static fn (string $path): array => self::route($path), ['/account/orders/old', '/account/orders', '/billing', '/account', '/account/cards']);
        self::assertSame(["/account\t\tguest", "/billing\t\tguest", "/account/cards\t\tguest"], self::lines($this->targets('account', $routes)));

        $given = $this->targets('account', [['class' => 'Site'] + self::route('/account', 'public', ''), self::route('/account')]);
        self::assertSame([], array_filter($given, static fn (VerificationTarget $target): bool => isset($target->commandInput['guest'])), 'the router gives the address to another page');
    }

    #[Test]
    public function it_is_opened_on_the_host_of_its_tenant(): void
    {
        putenv('TENANT_SHOP_MODULES=Shop');
        putenv('TENANT_SHOP_DOMAIN=shop.test');

        $targets = $this->targets('account', [self::route('/account')]);
        self::assertSame(["/account\tshop.test\tguest"], self::lines($targets));
        self::assertSame('page:shop.test/account', $targets[0]->id);
    }

    /** An address the project names says by itself that it is behind a sign-in: once is enough. */
    #[Test]
    public function a_page_the_project_names_is_not_told_of_twice(): void
    {
        $targets = $this->targets('account', [self::route('/account')], named: ['/account']);

        self::assertCount(1, $targets);
        self::assertStringContainsString('it is behind a sign-in: set CMS_E2E_EMAIL', (string) $targets[0]->commandInput['unopened']);
    }

    /** A package's page that only a signed-in person sees is none of its own to look at a stylesheet on. */
    #[Test]
    public function a_package_with_protected_pages_alone_is_looked_at_where_it_is_used(): void
    {
        $routes = [['path' => '/kit', 'module' => 'semitexa-kit', 'guest' => true], ['path' => '/', 'module' => 'Shop', 'template' => '@project-layouts-Shop/pages/home.html.twig']];
        mkdir($this->root . '/packages/semitexa-kit/src/Application/Static', 0777, true);
        file_put_contents($this->root . '/packages/semitexa-kit/src/Application/Static/assets.json', '{"module": "kit"}');
        file_put_contents($this->root . '/' . self::template('home'), "<link href=\"{{ asset('css/kit.css', 'kit') }}\">");

        self::assertSame(['/'], (new PageUsers($this->root, $routes))->builtOn('packages/semitexa-kit/src/Application/Static/css/kit.css'));
    }

    /** @return iterable<string, array{array<string, mixed>|null, string, string}> */
    public static function answers(): iterable
    {
        $guest = '/account is behind a sign-in, and a guest is met there in light and dark (';
        $wrong = '/account is behind a sign-in, and a guest who opens it is not asked to sign in — light: ';
        yield 'its sign-in, in place' => [self::REFUSED, VerificationResult::STATUS_PASS, $guest . 'HTTP 401 with a page). The change itself was NOT seen: set CMS_E2E_EMAIL and CMS_E2E_PASSWORD'];
        yield 'sent to the sign-in' => [self::SENT, VerificationResult::STATUS_PASS, $guest . 'sent to /sign-in). The change itself was NOT seen'];
        yield 'sent to the sign-in of another site' => [['sent' => 'https://id.example.test/login', 'landed' => 'https://id.example.test/login/start'] + self::SENT, VerificationResult::STATUS_PASS, $guest . 'sent to https://id.example.test/login)'];
        yield 'its refusal, whose script sends them on' => [['landed' => '/sign-in', 'ended' => 200] + self::REFUSED, VerificationResult::STATUS_PASS, $guest . 'HTTP 401 with a page)'];
        yield 'its refusal, whose script sends them to an error' => [['landed' => '/sign-in', 'ended' => 500] + self::REFUSED, VerificationResult::STATUS_FAIL, $wrong . 'HTTP 401, whose script sent them to /sign-in, which answers HTTP 500'];
        yield 'its refusal, whose script sends them to nothing' => [['landed' => '/sign-in', 'ended' => 200, 'empty' => true] + self::REFUSED, VerificationResult::STATUS_FAIL, $wrong . 'sent to /sign-in, where there is no page to read'];
        yield 'its refusal, which loads itself again and is an error' => [['ended' => 500] + self::REFUSED, VerificationResult::STATUS_FAIL, $wrong . 'HTTP 401, whose script loaded it again, which answers HTTP 500'];
        yield 'its refusal, which loads itself again and is the page' => [['ended' => 200] + self::REFUSED, VerificationResult::STATUS_FAIL, $wrong . 'HTTP 401, whose script brought them to the page itself'];
        yield 'its refusal, which loads itself again and is another one' => [['ended' => 403] + self::REFUSED, VerificationResult::STATUS_PASS, $guest . 'HTTP 401 with a page)'];
        yield 'sent to a sign-in that brings them back to the page' => [['landed' => '/account'] + self::SENT, VerificationResult::STATUS_FAIL, $wrong . 'HTTP 200, whose script brought them to the page itself'];
        yield 'sent to a sign-in that brings them back to a refusal' => [['landed' => '/account', 'ended' => 401] + self::SENT, VerificationResult::STATUS_FAIL, $wrong . 'HTTP 200, whose script sent them to /account, which answers HTTP 401'];
        yield 'sent to a sign-in that loads itself again and is an error' => [['ended' => 500] + self::SENT, VerificationResult::STATUS_FAIL, $wrong . 'HTTP 200, whose script loaded it again, which answers HTTP 500'];
        yield 'refused by a gate of its own' => [['status' => 403] + self::REFUSED, VerificationResult::STATUS_PASS, $guest . 'HTTP 403 with a page)'];
        yield 'a stack trace' => [['trace' => true] + self::REFUSED, VerificationResult::STATUS_FAIL, $wrong . "HTTP 401 that shows a file and a line of the server's code"];
        yield 'a stack trace where they were sent' => [['trace' => true] + self::SENT, VerificationResult::STATUS_FAIL, $wrong . "HTTP 200 that shows a file and a line of the server's code"];
        yield 'the page itself' => [['status' => 200] + self::REFUSED, VerificationResult::STATUS_FAIL, $wrong . 'HTTP 200: they got the page itself'];
        yield 'the page, and a script that sends them on' => [['sent' => '/account'] + self::SENT, VerificationResult::STATUS_FAIL, $wrong . 'HTTP 200: they got the page, and only its script sent them to /sign-in'];
        yield 'the page, after a slash' => [['status' => 200, 'sent' => '/account/', 'landed' => '/account/'] + self::REFUSED, VerificationResult::STATUS_FAIL, $wrong . 'HTTP 200: they got the page itself'];
        yield 'a bare 401' => [['html' => false] + self::REFUSED, VerificationResult::STATUS_FAIL, $wrong . 'a bare HTTP 401, no page a person can read'];
        yield 'an empty 401' => [['empty' => true] + self::REFUSED, VerificationResult::STATUS_FAIL, $wrong . 'a bare HTTP 401, no page a person can read'];
        yield 'sent to nothing' => [['html' => false] + self::SENT, VerificationResult::STATUS_FAIL, $wrong . 'sent to /sign-in, where there is no page to read'];
        yield 'sent to a sign-in that is not there' => [['status' => 404] + self::SENT, VerificationResult::STATUS_FAIL, $wrong . 'sent to /sign-in, which answers HTTP 404'];
        yield 'an error' => [['status' => 500] + self::REFUSED, VerificationResult::STATUS_FAIL, $wrong . 'HTTP 500'];
        yield 'no such page' => [['status' => 404] + self::REFUSED, VerificationResult::STATUS_FAIL, $wrong . 'HTTP 404'];
        yield 'no answer' => [['status' => 0, 'error' => 'net::ERR_CONNECTION_REFUSED'], VerificationResult::STATUS_INCOMPLETE, '/account was NOT checked as a guest: could not be reached in light: net::ERR_CONNECTION_REFUSED; could not be reached in dark'];
        yield 'nothing filed' => [null, VerificationResult::STATUS_INCOMPLETE, '/account was NOT checked as a guest: not opened in light; not opened in dark'];
        foreach (['status', 'ended', 'html', 'empty', 'trace', 'sent', 'landed'] as $key) {
            yield "a result with no {$key}" => [array_diff_key(self::REFUSED, [$key => 1]), VerificationResult::STATUS_INCOMPLETE, '/account was NOT checked as a guest: a malformed result in light; a malformed result in dark'];
        }
    }

    /** @param array<string, mixed>|null $view what both modes saw */
    #[Test]
    #[DataProvider('answers')]
    public function a_guest_is_asked_to_sign_in_and_given_nothing_else(?array $view, string $verdict, string $says): void
    {
        $result = $this->check(['light' => $view, 'dark' => $view]);

        self::assertSame($verdict, $result->status, $result->signal);
        self::assertStringStartsWith($says, str_replace('; dark: ', ';', $result->signal));
        self::assertTrue($result->required);
        self::assertSame($verdict === VerificationResult::STATUS_PASS ? [] : [self::template('account')], $result->target->triggeredBy, 'a pass is no look at the change');
    }

    #[Test]
    public function one_mode_is_enough_to_fail_and_not_to_pass(): void
    {
        self::assertSame(VerificationResult::STATUS_FAIL, $this->check(['light' => self::REFUSED, 'dark' => ['trace' => true] + self::REFUSED])->status);
        self::assertSame(VerificationResult::STATUS_FAIL, $this->check(['light' => ['trace' => true] + self::REFUSED, 'dark' => null])->status);
        self::assertSame(VerificationResult::STATUS_INCOMPLETE, $this->check(['light' => self::REFUSED, 'dark' => null])->status);
        self::assertStringContainsString('(HTTP 401 with a page; sent to /sign-in)', $this->check(['light' => self::REFUSED, 'dark' => self::SENT])->signal);
    }

    /** A page made a moment ago: the server that runs has never read it. */
    #[Test]
    public function a_server_behind_the_change_is_said_to_be_so(): void
    {
        file_put_contents($this->root . '/AccountPayload.php', '<?php');
        file_put_contents($this->root . '/var/run/semitexa.pid', '1');
        touch($this->root . '/var/run/semitexa.pid', time() - 60);
        $gone = ['status' => 404] + self::REFUSED;

        $result = $this->check(['light' => $gone, 'dark' => $gone], $this->root . '/AccountPayload.php');
        self::assertSame(VerificationResult::STATUS_INCOMPLETE, $result->status, $result->signal);
        self::assertStringContainsString('Restart it (bin/semitexa server:restart app)', $result->signal);
    }

    /** @param array<string, array<string, mixed>|null> $modes */
    private function check(array $modes, string $declaredIn = ''): VerificationResult
    {
        file_put_contents($this->root . self::RUN . '/pages/' . PageCheckResult::fileName('/account'), json_encode(['path' => '/account', 'origin' => 'http://localhost:9502', 'openedAt' => microtime(true), 'modes' => array_filter($modes)]));
        $target = new VerificationTarget(VerificationTarget::TYPE_PAGE, 'page:/account', 'test', [self::template('account')], commandInput: ['path' => '/account', 'declared_in' => $declaredIn, 'guest' => true]);
        $check = new PageCheckResult($this->root, 'run-1');

        return $check->settle([$check->check($target)])[0];
    }

    private static function template(string $name): string
    {
        return "src/modules/Shop/src/Application/View/templates/pages/{$name}.html.twig";
    }

    /** @return array<string, mixed> a route as discovery gives it, with the template its page renders */
    private static function route(string $path, string $access = 'protected', string $page = 'account'): array
    {
        return ['class' => 'Shop', 'path' => $path, 'methods' => ['GET'], 'accessType' => $access, 'page' => $page];
    }

    /**
     * @param list<array<string, mixed>> $routes
     * @param list<string> $named
     * @return list<VerificationTarget> for a change of the template
     */
    private function targets(string $template, array $routes, bool $signedIn = false, array $named = []): array
    {
        $modules = $this->createStub(ModuleRegistry::class);
        $modules->method('getModuleNameForClass')->willReturnCallback(static fn (string $class): string => $class);
        $discovery = $this->createStub(AttributeDiscovery::class);
        $discovery->method('getEnrichedRoutes')->willReturn($routes);
        // A stand-in payload has no resource to read the template from.
        $page = array_column($routes, 'page', 'path');
        $listed = array_map(static fn (array $route): array => ['template' => ($page[$route['path']] ?? '') === '' ? '' : "@project-layouts-Shop/pages/{$page[$route['path']]}.html.twig"] + $route, PageRoutes::of($discovery, $modules, $signedIn, $named));

        return PageCheckTargets::of([new ChangedFile(self::template($template), ChangedFile::KIND_TEMPLATE)], VerificationPlan::SCOPE_STANDARD, $listed, new PageUsers($this->root, $listed));
    }

    /**
     * @param array<VerificationTarget> $targets
     * @return list<string> what the runner is given
     */
    private static function lines(array $targets): array
    {
        return array_map(static fn (VerificationTarget $target): string => PageHosts::line($target), array_values(array_filter($targets, PageCheckTargets::isOpened(...))));
    }
}
