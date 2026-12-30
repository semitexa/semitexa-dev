<?php

declare(strict_types=1);

namespace Semitexa\Dev\Tests\Unit\Ai\Verify;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Attribute\TransportType;
use Semitexa\Dev\Application\Service\Ai\Verify\ChangedFile;
use Semitexa\Dev\Application\Service\Ai\Verify\PageCheckResult;
use Semitexa\Dev\Application\Service\Ai\Verify\VerifyReportSerializer;
use Semitexa\Dev\Application\Service\Ai\Verify\PageCheckTargets;
use Semitexa\Dev\Application\Service\Ai\Verify\PageRoutes;
use Semitexa\Dev\Application\Service\Ai\Verify\VerificationPlan;
use Semitexa\Dev\Application\Service\Ai\Verify\VerificationResult;
use Semitexa\Dev\Application\Service\Ai\Verify\VerificationTarget;
use Semitexa\Dev\Tests\Unit\Ai\Verify\PageCheck\Fixture\PlainResource;
use Semitexa\Dev\Tests\Unit\Ai\Verify\PageCheck\Fixture\QueuePageResource;

/**
 * A changed template or stylesheet names the pages it shows on, and each page
 * is judged by what the host's browser saw in light AND dark.
 *
 * REGRESSION (2026-11-07). A base layout linked no skin, and an invented token
 * put light text on white in dark mode; every test passed and no check opened
 * the page. The light run of that page passed: dark is what failed.
 */
final class PageCheckVerificationTest extends TestCase
{
    private const ROUTES = [
        ['path' => '/', 'module' => 'Guestbook'],
        ['path' => '/guestbook', 'module' => 'Guestbook'],
        ['path' => '/guestbook/{id}', 'module' => 'Guestbook'],
        ['path' => '/about', 'module' => 'Site'],
        ['path' => '/demo', 'module' => 'semitexa-demo'],
        ['path' => '/__observatory', 'module' => 'semitexa-dev'],
        ['path' => '/api/entries', 'module' => 'Guestbook'],
    ];

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/page-check-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/var/run/verify-e2e/run-1/pages', 0777, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    #[Test]
    public function a_module_template_opens_that_modules_pages_only(): void
    {
        self::assertSame(['/', '/guestbook'], $this->paths('src/modules/Guestbook/src/Application/View/templates/pages/home.html.twig', ChangedFile::KIND_TEMPLATE));
    }

    #[Test]
    public function the_theme_opens_the_projects_pages_and_not_another_packages(): void
    {
        self::assertSame(['/', '/about', '/guestbook'], $this->paths('packages/semitexa-theme/src/Application/Static/css/layouts.css', ChangedFile::KIND_STYLESHEET));
    }

    /** REGRESSION (review dev#216): six other modules' pages passed for a demo template none of them renders. */
    #[Test]
    public function a_package_with_pages_of_its_own_opens_only_those(): void
    {
        self::assertSame(['/demo'], $this->paths('vendor/semitexa/demo/src/Application/View/templates/home.html.twig', ChangedFile::KIND_TEMPLATE));
        self::assertSame(['/demo'], $this->paths('packages/semitexa-demo/src/Application/Static/css/demo.css', ChangedFile::KIND_STYLESHEET));
    }

    /** REGRESSION (review dev#216): JSON endpoints took the cap, and a GET that signs in timed out on every run. */
    #[Test]
    public function only_a_route_that_renders_a_page_and_does_nothing_is_opened(): void
    {
        $page = ['path' => '/shop', 'methods' => ['GET'], 'accessType' => 'public'];
        self::assertTrue(PageRoutes::isPage($page));
        self::assertTrue(PageRoutes::isPage($page + ['produces' => ['text/html', 'application/json']]));
        self::assertFalse(PageRoutes::isPage(['produces' => ['application/json']] + $page), 'an API');
        foreach (['/auth/google/start', '/logout', '/reactive-ai/submit', '/newsletter/unsubscribe'] as $action) {
            self::assertFalse(PageRoutes::isPage(['path' => $action] + $page), "{$action} acts when opened");
        }
        self::assertFalse(PageRoutes::isPage(['accessType' => 'protected'] + $page));
        self::assertTrue(PageRoutes::isPage(['accessType' => 'protected'] + $page, signedIn: true), 'the check has an account');
        self::assertFalse(PageRoutes::isPage(['accessType' => 'service'] + $page, signedIn: true), 'a machine reads it, not an account');
        self::assertFalse(PageRoutes::isPage(['methods' => ['POST']] + $page));
        self::assertTrue(PageRoutes::isPage($page + ['transport' => 'http']), 'plain HTTP is a page');
        self::assertTrue(PageRoutes::isPage($page + ['transport' => TransportType::Http]), 'plain HTTP, as the enum');
        foreach (['sse', 'stream', TransportType::Sse, TransportType::Stream] as $transport) {
            self::assertFalse(PageRoutes::isPage($page + ['transport' => $transport]), 'a route that streams is no page: ' . (is_string($transport) ? $transport : $transport->value));
            self::assertFalse(PageRoutes::isPage($page + ['transport' => $transport, 'produces' => ['text/html']]), 'even when it says it produces html');
        }
    }

    /** tk-verify-never-opens-a-changed-sign-in-page: taken for an action by its name, the form was never looked at. */
    #[Test]
    #[TestWith(['/os/login'])]
    #[TestWith(['/log-in'])]
    #[TestWith(['/account/signin/'])]
    public function a_sign_in_path_is_a_page_when_it_renders_a_template(string $path): void
    {
        $route = ['path' => $path, 'methods' => ['GET'], 'accessType' => 'public'];

        self::assertTrue(PageRoutes::isPage($route + ['responseClass' => QueuePageResource::class]), 'a form');
        self::assertTrue(PageRoutes::isPage($route + ['responseWith' => QueuePageResource::class]), 'a form, as plain discovery names it');
        self::assertFalse(PageRoutes::isPage($route + ['responseClass' => PlainResource::class]), 'it sends the visitor on to another site');
        self::assertFalse(PageRoutes::isPage($route), 'nothing says that it shows anything');
        self::assertFalse(PageRoutes::isPage(['path' => '/logout', 'responseClass' => QueuePageResource::class] + $route), 'signing out acts, whatever it renders');
    }

    /**
     * tk-page-check-opens-collection-feeds: a public feed's route declares no
     * produces, so it was opened as a page, and its source's own refusal read
     * as "HTTP 403" on a consumer's team directory and activity feeds.
     */
    #[Test]
    public function a_collection_feed_is_not_opened_as_a_page(): void
    {
        $feed = new #[\Semitexa\Crud\Attribute\AsCollectionFeed(path: '/team/directory', name: 'team.directory', source: \stdClass::class, access: \Semitexa\Core\Auth\PayloadAccessType::Public, reason: 'test')] class {
        };
        $route = ['path' => '/team/directory', 'methods' => ['GET'], 'accessType' => 'public'];

        self::assertTrue(PageRoutes::isPage($route + ['class' => \stdClass::class]), 'the same route on a plain class is a page');
        self::assertFalse(PageRoutes::isPage($route + ['class' => $feed::class]), 'a feed answers rows, not a page');
    }

    /** Since crud#13 a feed says who may read it in its attribute's name: those are feeds too. */
    #[Test]
    public function a_feed_named_protected_or_public_is_not_opened_as_a_page(): void
    {
        $protected = new #[\Semitexa\Crud\Attribute\AsProtectedFeed(path: '/team/members', name: 'team.members', model: \stdClass::class)] class {
        };
        $public = new #[\Semitexa\Crud\Attribute\AsPublicFeed(path: '/prices', name: 'prices', reason: 'the public price list', model: \stdClass::class)] class {
        };
        $route = ['methods' => ['GET'], 'accessType' => 'public'];

        self::assertSame(
            ['protected' => false, 'public' => false, 'plain' => true],
            [
                'protected' => PageRoutes::isPage($route + ['path' => '/team/members', 'class' => $protected::class]),
                'public' => PageRoutes::isPage($route + ['path' => '/prices', 'class' => $public::class]),
                'plain' => PageRoutes::isPage($route + ['path' => '/prices', 'class' => \stdClass::class]),
            ],
        );
    }

    #[Test]
    public function a_non_html_error_fails_rather_than_being_skipped(): void
    {
        file_put_contents($this->root . '/var/run/verify-e2e/run-1/pages/' . PageCheckResult::fileName('/broken'), json_encode(['origin' => 'http://localhost:9502', 'path' => '/broken', 'modes' => ['light' => ['status' => 500, 'html' => false, 'findings' => [], 'stylesheets' => []], 'dark' => ['status' => 500, 'html' => false, 'findings' => [], 'stylesheets' => []]]]));

        self::assertSame(VerificationResult::STATUS_FAIL, $this->check('/broken', 'run-1')->status);
    }

    /** REGRESSION (review dev#216): a finding in light was dropped because dark could not be reached. */
    #[Test]
    public function a_finding_in_one_mode_fails_even_when_the_other_was_not_reached(): void
    {
        $this->seen('/half', ['light' => [500, ['color-contrast x2']], 'dark' => [0, []]]);

        $result = $this->check('/half', 'run-1');
        self::assertSame(VerificationResult::STATUS_FAIL, $result->status);
        self::assertStringContainsString('light: HTTP 500', (string) $result->signal);
        self::assertStringContainsString('could not be reached in dark', (string) $result->signal);
    }

    /** REGRESSION (review dev#216): a bare status passed with no evidence of any check. */
    #[Test]
    public function a_result_that_does_not_say_what_was_checked_is_no_pass(): void
    {
        file_put_contents($this->root . '/var/run/verify-e2e/run-1/pages/' . PageCheckResult::fileName('/bare'), json_encode(['origin' => 'http://localhost:9502', 'path' => '/bare', 'modes' => ['light' => ['status' => 200], 'dark' => ['status' => 200]]]));

        $result = $this->check('/bare', 'run-1');
        self::assertSame(VerificationResult::STATUS_INCOMPLETE, $result->status);
        self::assertStringContainsString('malformed', (string) $result->signal);
    }

    /** REGRESSION (review dev#216): a page sent to a clean sign-in page passed for a template it never showed. */
    #[Test]
    public function a_page_that_redirected_elsewhere_is_no_pass(): void
    {
        $view = ['status' => 200, 'html' => true, 'findings' => [], 'stylesheets' => [], 'landed' => '/login'];
        file_put_contents($this->root . '/var/run/verify-e2e/run-1/pages/' . PageCheckResult::fileName('/account'), json_encode(['origin' => 'http://localhost:9502', 'path' => '/account', 'modes' => ['light' => $view, 'dark' => $view]]));

        $result = $this->check('/account', 'run-1');
        self::assertSame(VerificationResult::STATUS_INCOMPLETE, $result->status);
        self::assertStringContainsString('redirected to /login', (string) $result->signal);
    }

    /** tk-verify-pages-behind-a-sign-in: the result says what the check needs to open the page. */
    #[Test]
    #[TestWith(['needed', '/account was NOT checked: redirected to /login in light (a sign-in form: set CMS_E2E_EMAIL and CMS_E2E_PASSWORD to an account of this site, and the check signs in)'])]
    #[TestWith(['refused', '/account was NOT checked: redirected to /login in light (it did not let the account of CMS_E2E_EMAIL in)'])]
    #[TestWith(['unsafe', '/account was NOT checked: redirected to /login in light (a sign-in form the account of CMS_E2E_EMAIL was not sent to: it has to POST to this same origin, over https or on this machine)'])]
    public function a_page_behind_a_sign_in_says_how_to_have_it_checked(string $signIn, string $says): void
    {
        $view = ['status' => 200, 'html' => true, 'findings' => [], 'stylesheets' => [], 'landed' => '/login', 'signIn' => $signIn];
        file_put_contents($this->root . '/var/run/verify-e2e/run-1/pages/' . PageCheckResult::fileName('/account'), json_encode(['origin' => 'http://localhost:9502', 'path' => '/account', 'modes' => ['light' => $view, 'dark' => $view]]));

        $result = $this->check('/account', 'run-1');
        self::assertSame(VerificationResult::STATUS_INCOMPLETE, $result->status);
        self::assertStringStartsWith($says, (string) $result->signal);
    }

    /** Review, dev#403: the page asked for may ask itself, with no redirect to tell it by. */
    #[Test]
    public function a_page_that_still_asks_to_sign_in_at_its_own_address_is_not_checked(): void
    {
        $view = ['status' => 200, 'html' => true, 'findings' => [], 'stylesheets' => [], 'landed' => '/account', 'signIn' => 'refused'];
        foreach (['refused' => VerificationResult::STATUS_INCOMPLETE, 'done' => VerificationResult::STATUS_PASS] as $signIn => $status) {
            $modes = ['light' => ['signIn' => $signIn] + $view, 'dark' => ['signIn' => $signIn] + $view];
            file_put_contents($this->root . '/var/run/verify-e2e/run-1/pages/' . PageCheckResult::fileName('/account'), json_encode(['origin' => 'http://localhost:9502', 'path' => '/account', 'modes' => $modes]));
            $result = $this->check('/account', 'run-1');
            self::assertSame($status, $result->status, $signIn);
            self::assertStringStartsWith($signIn === 'refused'
                ? '/account was NOT checked: asks to sign in, in light (it did not let the account of CMS_E2E_EMAIL in)'
                : '/account opened in light and dark: no contrast, label or skin finding', (string) $result->signal);
        }
    }

    /**
     * tk-page-check-intentional-redirect (found by a consumer whose home moved to /gallery, 302):
     * a route whose own first answer is a 3xx to the same page of this site in both modes, where
     * that page was checked and has no finding, is skipped, not required, and never a pass.
     */
    #[Test]
    public function a_deliberate_redirect_to_a_clean_page_is_a_skip_that_does_not_block(): void
    {
        $view = ['status' => 200, 'firstStatus' => 302, 'html' => true, 'findings' => [], 'stylesheets' => [], 'landed' => '/gallery'];
        file_put_contents($this->root . '/var/run/verify-e2e/run-1/pages/' . PageCheckResult::fileName('/'), json_encode(['origin' => 'http://localhost:9502', 'path' => '/', 'modes' => ['light' => $view, 'dark' => $view]]));

        $result = $this->check('/', 'run-1');
        self::assertSame(VerificationResult::STATUS_SKIPPED, $result->status);
        self::assertFalse($result->required);
        self::assertSame('/ answers 302 to /gallery, checked there in light and dark: no finding', $result->signal);

        // Review, dev#403: to a sign-in form with no account given, it also says how to be opened.
        $view = ['signIn' => 'needed'] + $view;
        file_put_contents($this->root . '/var/run/verify-e2e/run-1/pages/' . PageCheckResult::fileName('/'), json_encode(['origin' => 'http://localhost:9502', 'path' => '/', 'modes' => ['light' => $view, 'dark' => $view]]));
        $result = $this->check('/', 'run-1');
        self::assertFalse($result->required);
        self::assertSame('/ answers 302 to /gallery, checked there in light and dark: no finding; to have the page itself opened, set CMS_E2E_EMAIL and CMS_E2E_PASSWORD to an account of this site', $result->signal);
    }

    /** tk-verify-signed-in-pages-edges: only the template changed, the page it was opened for is another one now, and the skip let it through unseen. */
    #[Test]
    public function a_redirect_does_not_show_the_template_the_page_was_opened_for(): void
    {
        $template = 'src/modules/Site/src/Application/View/templates/pages/home.html.twig';
        $view = ['status' => 200, 'firstStatus' => 302, 'html' => true, 'findings' => [], 'stylesheets' => [], 'landed' => '/gallery'];
        file_put_contents($this->root . '/var/run/verify-e2e/run-1/pages/' . PageCheckResult::fileName('/'), json_encode(['origin' => 'http://localhost:9502', 'path' => '/', 'modes' => ['light' => $view, 'dark' => $view]]));
        $result = $this->check('/', 'run-1', [$template]);
        self::assertSame([VerificationResult::STATUS_INCOMPLETE, true], [$result->status, $result->required]);
        self::assertSame('/ answers 302 to /gallery, checked there in light and dark: no finding, which does not say that home.html.twig was shown', $result->signal);

        // With no account given for a sign-in the page is no fault of the change, as before.
        $view = ['signIn' => 'needed'] + $view;
        file_put_contents($this->root . '/var/run/verify-e2e/run-1/pages/' . PageCheckResult::fileName('/'), json_encode(['origin' => 'http://localhost:9502', 'path' => '/', 'modes' => ['light' => $view, 'dark' => $view]]));
        self::assertFalse($this->check('/', 'run-1', [$template])->required);
    }

    /**
     * tk-verify-signed-in-pages-edges: every protected page may be chosen, and one the account has no access to is not
     * broken by the change.
     *
     * @param list<string> $findings
     */
    #[Test]
    #[TestWith([403, 'done', '/users', VerificationResult::STATUS_INCOMPLETE, '/users was NOT checked: HTTP 403 in light (the account of CMS_E2E_EMAIL may not open it: give the check one that may); HTTP 403 in dark (the account of CMS_E2E_EMAIL may not open it: give the check one that may)'])]
    #[TestWith([403, null, '/users', VerificationResult::STATUS_FAIL, '/users — light: HTTP 403; dark: HTTP 403'])]
    #[TestWith([404, 'done', '/users', VerificationResult::STATUS_FAIL, '/users — light: HTTP 404; dark: HTTP 404'])]
    #[TestWith([401, 'refused', '/login', VerificationResult::STATUS_INCOMPLETE, '/users was NOT checked: redirected to /login in light (it did not let the account of CMS_E2E_EMAIL in); redirected to /login in dark (it did not let the account of CMS_E2E_EMAIL in)'])]
    #[TestWith([401, 'refused', '/users', VerificationResult::STATUS_INCOMPLETE, '/users was NOT checked: asks to sign in, in light (it did not let the account of CMS_E2E_EMAIL in); asks to sign in, in dark (it did not let the account of CMS_E2E_EMAIL in)', ['html-has-lang x1']])]
    #[TestWith([401, null, '/users', VerificationResult::STATUS_FAIL, '/users — light: HTTP 401; dark: HTTP 401'])]
    #[TestWith([500, 'refused', '/users', VerificationResult::STATUS_FAIL, '/users — asks to sign in, in light (it did not let the account of CMS_E2E_EMAIL in); asks to sign in, in dark (it did not let the account of CMS_E2E_EMAIL in); light: HTTP 500; dark: HTTP 500'])]
    public function what_the_accounts_sign_in_or_rights_kept_from_view_is_no_failure_of_the_change(int $status, ?string $signIn, string $landed, string $verdict, string $says, array $findings = []): void
    {
        $view = ['status' => $status, 'html' => true, 'findings' => $findings, 'stylesheets' => [], 'landed' => $landed, 'signIn' => $signIn];
        file_put_contents($this->root . '/var/run/verify-e2e/run-1/pages/' . PageCheckResult::fileName('/users'), json_encode(['origin' => 'http://localhost:9502', 'path' => '/users', 'modes' => ['light' => $view, 'dark' => $view]]));

        $result = $this->check('/users', 'run-1');
        self::assertSame([$verdict, $says], [$result->status, $result->signal]);
    }

    /** Each condition that makes a redirect deliberate, broken one at a time: it stays required. */
    #[Test]
    public function a_redirect_that_is_not_shown_to_be_deliberate_stays_required(): void
    {
        $good = ['status' => 200, 'firstStatus' => 302, 'html' => true, 'findings' => [], 'stylesheets' => [], 'landed' => '/gallery'];
        $cases = [
            'a bounce by script (first answer 200)' => [['firstStatus' => 200] + $good, $good],
            'no first answer recorded' => [array_diff_key($good, ['firstStatus' => true]), $good],
            'another landing in dark' => [$good, ['landed' => '/elsewhere'] + $good],
            'another site' => [['landed' => 'https://other.example/'] + $good, ['landed' => 'https://other.example/'] + $good],
            'a finding on the landing page' => [['findings' => ['color-contrast x2']] + $good, $good],
            'a sign-in that refused the account' => [['signIn' => 'refused'] + $good, ['signIn' => 'refused'] + $good],
            'a sign-in the account was not typed into' => [['signIn' => 'unsafe'] + $good, ['signIn' => 'unsafe'] + $good],
            'an error on the landing page' => [['status' => 500] + $good, ['status' => 500] + $good],
        ];
        foreach ($cases as $name => [$light, $dark]) {
            file_put_contents($this->root . '/var/run/verify-e2e/run-1/pages/' . PageCheckResult::fileName('/'), json_encode(['origin' => 'http://localhost:9502', 'path' => '/', 'modes' => ['light' => $light, 'dark' => $dark]]));
            $result = $this->check('/', 'run-1');
            self::assertTrue($result->required, $name);
            self::assertContains($result->status, [VerificationResult::STATUS_INCOMPLETE, VerificationResult::STATUS_FAIL], $name);
        }

        // A changed stylesheet the landing page does not load is not shown there.
        file_put_contents($this->root . '/var/run/verify-e2e/run-1/pages/' . PageCheckResult::fileName('/'), json_encode(['origin' => 'http://localhost:9502', 'path' => '/', 'modes' => ['light' => $good, 'dark' => $good]]));
        self::assertTrue($this->check('/', 'run-1', ['packages/semitexa-platform-ui/src/Application/Static/css/components.css'])->required);

        // Review, dev#263: every changed stylesheet, each on its own; one of two loaded is not enough,
        // and a template beside them does not wave the check through.
        $components = 'packages/semitexa-platform-ui/src/Application/Static/css/components.css';
        $layouts = 'packages/semitexa-theme/src/Application/Static/css/layouts.css';
        $loadsComponents = ['stylesheets' => ['http://localhost/' . $components]] + $good;
        file_put_contents($this->root . '/var/run/verify-e2e/run-1/pages/' . PageCheckResult::fileName('/'), json_encode(['origin' => 'http://localhost:9502', 'path' => '/', 'modes' => ['light' => $loadsComponents, 'dark' => $loadsComponents]]));
        self::assertTrue($this->check('/', 'run-1', [$components, $layouts])->required, 'one of two changed stylesheets loaded');
        self::assertTrue($this->check('/', 'run-1', [$components, $layouts, 'src/modules/Gallery/src/Application/View/templates/pages/gallery.html.twig'])->required, 'a template beside them');
        self::assertFalse($this->check('/', 'run-1', [$components])->required, 'every changed stylesheet loaded: the skip holds');
        self::assertTrue($this->check('/', 'run-1', [$components, 'src/modules/Gallery/src/Application/View/templates/pages/gallery.html.twig'])->required, 'but nothing says the template was shown');
    }

    /** REGRESSION (review dev#216): a finding beside a redirect in the other mode must keep both */
    #[Test]
    public function a_finding_and_a_redirect_are_both_reported(): void
    {
        $light = ['status' => 200, 'html' => true, 'findings' => ['color-contrast x3'], 'stylesheets' => [], 'landed' => '/shop'];
        $dark = ['status' => 200, 'html' => true, 'findings' => [], 'stylesheets' => [], 'landed' => '/shop?view=other'];
        file_put_contents($this->root . '/var/run/verify-e2e/run-1/pages/' . PageCheckResult::fileName('/shop'), json_encode(['origin' => 'http://localhost:9502', 'path' => '/shop', 'modes' => ['light' => $light, 'dark' => $dark]]));

        $result = $this->check('/shop', 'run-1');
        self::assertSame(VerificationResult::STATUS_FAIL, $result->status);
        self::assertStringContainsString('light: color-contrast x3', (string) $result->signal);
        self::assertStringContainsString('redirected to /shop?view=other in dark', (string) $result->signal, 'the same path with another query is another page');
    }

    /** REGRESSION (independent review): an error page loads no stylesheet, and that read as "does not load". */
    #[Test]
    public function an_error_page_fails_even_when_only_a_stylesheet_changed(): void
    {
        $this->seen('/err', ['light' => [200, []], 'dark' => [500, []]], []);

        $result = $this->check('/err', 'run-1', ['packages/semitexa-platform-ui/src/Application/Static/css/components.css']);
        self::assertSame(VerificationResult::STATUS_FAIL, $result->status);
        self::assertStringContainsString('dark: HTTP 500', (string) $result->signal);
    }

    #[Test]
    public function a_status_that_is_not_a_number_is_a_malformed_result(): void
    {
        $view = ['status' => '200', 'html' => true, 'findings' => [], 'stylesheets' => []];
        file_put_contents($this->root . '/var/run/verify-e2e/run-1/pages/' . PageCheckResult::fileName('/s'), json_encode(['origin' => 'http://localhost:9502', 'path' => '/s', 'modes' => ['light' => $view, 'dark' => $view]]));

        self::assertStringContainsString('malformed', (string) $this->check('/s', 'run-1')->signal);
    }

    #[Test]
    public function a_spec_that_died_points_at_its_log(): void
    {
        file_put_contents($this->root . '/var/run/verify-e2e/run-1/pages.log', "Running 3 tests\nTest timeout of 60000ms exceeded.\n");

        self::assertStringContainsString('Test timeout of 60000ms exceeded.', (string) $this->check('/gone', 'run-1')->signal);
    }

    #[Test]
    public function only_a_page_a_browser_can_open_as_it_is(): void
    {
        $all = $this->paths('src/Application/View/templates/layout.html.twig', ChangedFile::KIND_TEMPLATE);
        self::assertSame(['/', '/about', '/guestbook'], $all, 'the project\'s pages, and only those a browser can open');

        self::assertNotContains('/guestbook/{id}', $all, 'a parameter it cannot fill');
        self::assertNotContains('/__observatory', $all, 'a dev surface');
        self::assertNotContains('/api/entries', $all, 'an API');
    }

    #[Test]
    public function php_a_deleted_file_and_minimal_scope_open_nothing(): void
    {
        self::assertSame([], $this->paths('src/modules/Guestbook/src/Application/Handler/Home.php', ChangedFile::KIND_HANDLER));
        self::assertSame([], PageCheckTargets::of([new ChangedFile('src/modules/Guestbook/x.css', ChangedFile::KIND_STYLESHEET, ChangedFile::STATUS_DELETED)], VerificationPlan::SCOPE_STANDARD, self::ROUTES));
        self::assertSame([], PageCheckTargets::of([new ChangedFile('src/modules/Guestbook/x.css', ChangedFile::KIND_STYLESHEET)], VerificationPlan::SCOPE_MINIMAL, self::ROUTES));
    }

    #[Test]
    public function the_pages_are_capped(): void
    {
        $routes = array_map(static fn (int $i): array => ['path' => "/p{$i}", 'module' => 'Site'], range(1, 20));

        self::assertCount(PageCheckTargets::LIMIT, PageCheckTargets::of([new ChangedFile('src/x.css', ChangedFile::KIND_STYLESHEET)], VerificationPlan::SCOPE_STANDARD, $routes));
    }

    #[Test]
    public function dark_alone_failing_fails_the_page_and_names_the_mode(): void
    {
        $this->seen('/guestbook', ['light' => [200, []], 'dark' => [200, ['color-contrast x65']]]);

        $result = $this->check('/guestbook', 'run-1');

        self::assertSame(VerificationResult::STATUS_FAIL, $result->status);
        self::assertStringContainsString('dark: color-contrast x65', (string) $result->signal);
        self::assertStringNotContainsString('light:', (string) $result->signal);
    }

    #[Test]
    public function a_clean_page_in_both_modes_passes(): void
    {
        $this->seen('/guestbook', ['light' => [200, []], 'dark' => [200, []]]);

        self::assertSame(VerificationResult::STATUS_PASS, $this->check('/guestbook', 'run-1')->status);
    }

    #[Test]
    public function a_server_error_fails_and_an_unreachable_page_is_incomplete(): void
    {
        $this->seen('/a', ['light' => [500, []], 'dark' => [500, []]]);
        $this->seen('/b', ['light' => [0, []], 'dark' => [0, []]]);

        self::assertSame(VerificationResult::STATUS_FAIL, $this->check('/a', 'run-1')->status);
        $unreachable = $this->check('/b', 'run-1');
        self::assertSame(VerificationResult::STATUS_INCOMPLETE, $unreachable->status);
        self::assertStringContainsString('could not be reached', (string) $unreachable->signal);
    }

    /**
     * 404 in both modes for a route declared in a file changed since the server
     * started: the server is behind, not the page broken (tk-page-check-stale-route).
     * A Guard run read the bare "HTTP 404" as a failure and restarted around every
     * verify after it. Without that evidence a 404 stays a failure: an existing
     * route that answers 404 is one (review, dev#226).
     */
    #[Test]
    public function a_404_is_a_server_behind_only_when_the_route_changed_since_it_started(): void
    {
        is_dir($this->root . '/var/run') || mkdir($this->root . '/var/run', 0777, true);
        touch($this->root . '/var/run/semitexa.pid', time() - 60);
        $new = $this->root . '/NewPayload.php';
        $old = $this->root . '/OldPayload.php';
        touch($new, time());
        touch($old, time() - 3600);
        foreach (['/guard', '/old', '/half', '/gone'] as $p) {
            $modes = $p === '/half' ? ['light' => [404, []], 'dark' => [0, []]] : ['light' => [404, []], 'dark' => [404, []]];
            $this->seen($p, $modes);
        }

        $stale = $this->check('/guard', 'run-1', [], $new);
        self::assertSame(VerificationResult::STATUS_INCOMPLETE, $stale->status);
        // New or edited: the server answers from the file as it was at its start.
        self::assertStringContainsString('the server answers from the code before that change', (string) $stale->signal);
        self::assertStringContainsString('bin/semitexa server:restart app', (string) $stale->signal);
        // Declared before the server started: it answers 404 as it is.
        self::assertSame(VerificationResult::STATUS_FAIL, $this->check('/old', 'run-1', [], $old)->status);
        // One mode unreached: the 404 seen is reported, not explained away.
        self::assertSame(VerificationResult::STATUS_FAIL, $this->check('/half', 'run-1', [], $new)->status);
        // No file to compare: no evidence.
        self::assertSame(VerificationResult::STATUS_FAIL, $this->check('/gone', 'run-1')->status);
    }

    /**
     * A page a site has not switched on answers 404 with a page of its own; its payload says so
     * (`// verify:accept-not-found <why>`) and the page is judged as it is shown
     * (tk-page-check-deliberate-not-found, found on /os/signup while registration is closed).
     */
    #[Test]
    public function a_404_the_payload_declares_is_judged_as_the_page_it_shows(): void
    {
        is_dir($this->root . '/var/run') || mkdir($this->root . '/var/run', 0777, true);
        touch($this->root . '/var/run/semitexa.pid', time() - 60);
        $declared = $this->root . '/SignUpPayload.php';
        file_put_contents($declared, "<?php\n// verify:accept-not-found 404 until the site opens registration\nfinal class SignUpPayload {}\n");
        touch($declared, time() - 3600);
        $undeclared = $this->root . '/OtherPayload.php';
        file_put_contents($undeclared, "<?php\nfinal class OtherPayload {}\n");
        touch($undeclared, time() - 3600);
        $own = 'console: Failed to load resource: the server responded with a status of 404 (Not Found)';
        $this->seen('/signup', ['light' => [404, [$own]], 'dark' => [404, [$own]]]);
        $this->seen('/missing-css', ['light' => [404, [$own, $own]], 'dark' => [404, [$own]]]);
        $this->seen('/contrast', ['light' => [404, [$own, 'color-contrast x2']], 'dark' => [404, [$own]]]);

        $accepted = $this->check('/signup', 'run-1', [], $declared);
        self::assertSame(VerificationResult::STATUS_PASS, $accepted->status);
        self::assertStringContainsString('answers 404 by design (404 until the site opens registration)', (string) $accepted->signal);
        // At another address by the application's own reading, "a=1" for the value of "a", it is another page's answer (review, dev#426).
        $this->seen('/signup?a%3D1', ['light' => [404, [$own]], 'dark' => [404, [$own]]], landed: '/signup?a=1');
        self::assertSame(VerificationResult::STATUS_FAIL, $this->check('/signup?a%3D1', 'run-1', [], $declared)->status);
        $this->seen('/signup?a%3D1', ['light' => [404, [$own]], 'dark' => [404, [$own]]], landed: '/signup/?a%3D1');
        self::assertSame(VerificationResult::STATUS_PASS, $this->check('/signup?a%3D1', 'run-1', [], $declared)->status);
        // The same answer without the line is the failure it may be.
        self::assertSame(VerificationResult::STATUS_FAIL, $this->check('/signup', 'run-1', [], $undeclared)->status);
        // A line with no reason of its own is no declaration: not the next line, not padding (review, dev#388).
        foreach (["// verify:accept-not-found\nfinal class SignUpPayload {}\n", '// verify:accept-not-found x' . str_repeat(' ', 25) . "\n"] as $i => $line) {
            $bare = $this->root . "/Bare{$i}Payload.php";
            file_put_contents($bare, "<?php\n" . $line);
            touch($bare, time() - 3600);
            self::assertSame(VerificationResult::STATUS_FAIL, $this->check('/signup', 'run-1', [], $bare)->status, "declaration {$i}");
        }
        // A marker inside a /* block */ or a string is no declaration (review, dev#388).
        foreach (["/*\n// verify:accept-not-found 404 until the site opens registration\n*/\nfinal class X {}\n", "\$x = '\n// verify:accept-not-found 404 until the site opens registration\n';\n", "\$x = 1; // verify:accept-not-found 404 until the site opens registration\n"] as $i => $body) {
            $hidden = $this->root . "/Hidden{$i}Payload.php";
            file_put_contents($hidden, "<?php\n" . $body);
            touch($hidden, time() - 3600);
            self::assertSame(VerificationResult::STATUS_FAIL, $this->check('/signup', 'run-1', [], $hidden)->status, "hidden {$i}");
        }
        // A changed file that chose the page, saved after the browser looked: no credit for its new bytes.
        $template = $this->root . '/signup.html.twig';
        file_put_contents($template, '<p>closed</p>');
        touch($template, time() - 3600);
        $passed = $this->check('/signup', 'run-1', [$template], $declared);
        self::assertSame(VerificationResult::STATUS_PASS, $passed->status);
        // The page's verdict only: a 404 may render another template than the one that chose it,
        // so the changed template is not counted as checked (review, dev#388).
        self::assertSame([], $passed->target->triggeredBy);
        // A changed file that cannot be read is no evidence either.
        chmod($template, 0);
        if (!is_readable($template)) {
            self::assertSame(VerificationResult::STATUS_FAIL, $this->check('/signup', 'run-1', [$template], $declared)->status);
        }
        chmod($template, 0644);
        touch($template, time() + 5);
        self::assertSame(VerificationResult::STATUS_FAIL, $this->check('/signup', 'run-1', [$template], $declared)->status);
        // A comment of UTF-8 letters before the line is no reason to lose it: 0x85 is no line end (review, dev#388).
        $cyrillic = $this->root . '/CyrillicPayload.php';
        file_put_contents($cyrillic, "<?php\n// х\n// verify:accept-not-found 404 until the site opens registration\nfinal class X {}\n");
        touch($cyrillic, time() - 3600);
        self::assertSame(VerificationResult::STATUS_PASS, $this->check('/signup', 'run-1', [], $cyrillic)->status);
        // A CRLF file declares it as well.
        $crlf = $this->root . '/CrlfPayload.php';
        file_put_contents($crlf, "<?php\r\n// verify:accept-not-found the sign-up page answers 404 until the site opens it\r\nfinal class X {}\r\n");
        touch($crlf, time() - 3600);
        self::assertSame(VerificationResult::STATUS_PASS, $this->check('/signup', 'run-1', [], $crlf)->status);
        // Opened on a configured public URL: maybe another instance, whose answers the local file cannot vouch for.
        $this->seen('/signup', ['light' => [404, [$own]], 'dark' => [404, [$own]]], null, 'https://staging.example.com');
        self::assertSame(VerificationResult::STATUS_FAIL, $this->check('/signup', 'run-1', [], $declared)->status);
        $this->seen('/signup', ['light' => [404, [$own]], 'dark' => [404, [$own]]]);
        // A server started after the browser's first request: it never gave every answer (review, dev#388).
        $this->seen('/signup', ['light' => [404, [$own]], 'dark' => [404, [$own]]], null, 'http://localhost:9502', (float) (time() - 120));
        self::assertSame(VerificationResult::STATUS_FAIL, $this->check('/signup', 'run-1', [], $declared)->status);
        // In the second the server started: a start late in that second may follow the request (review, dev#388).
        clearstatcache();
        $this->seen('/signup', ['light' => [404, [$own]], 'dark' => [404, [$own]]], null, 'http://localhost:9502', (int) filemtime($this->root . '/var/run/semitexa.pid') + 0.2);
        self::assertSame(VerificationResult::STATUS_FAIL, $this->check('/signup', 'run-1', [], $declared)->status);
        $this->seen('/signup', ['light' => [404, [$own]], 'dark' => [404, [$own]]]);
        // Saved in the second the server started: no evidence it was loaded.
        clearstatcache();
        touch($declared, (int) filemtime($this->root . '/var/run/semitexa.pid'));
        self::assertSame(VerificationResult::STATUS_FAIL, $this->check('/signup', 'run-1', [], $declared)->status);
        touch($declared, time() - 3600);
        // A second 404 is something else missing, and a finding is a finding.
        self::assertSame(VerificationResult::STATUS_FAIL, $this->check('/missing-css', 'run-1', [], $declared)->status);
        self::assertSame(VerificationResult::STATUS_FAIL, $this->check('/contrast', 'run-1', [], $declared)->status);
        // Changed since the server started: the server is behind, whatever the line says.
        touch($declared, time());
        self::assertSame(VerificationResult::STATUS_INCOMPLETE, $this->check('/signup', 'run-1', [], $declared)->status);
        // No server start to compare with: no evidence the line is about what answered.
        touch($declared, time() - 3600);
        unlink($this->root . '/var/run/semitexa.pid');
        self::assertSame(VerificationResult::STATUS_FAIL, $this->check('/signup', 'run-1', [], $declared)->status);
    }

    #[Test]
    public function the_restart_note_does_not_say_a_restart_could_change_nothing_when_pages_were_opened(): void
    {
        $report = new \Semitexa\Dev\Application\Service\Ai\Verify\VerifyReportSerializer();

        $withPages = $report->restartAdvice([], true)['note'];
        self::assertStringNotContainsString('none would have changed this result', $withPages);
        self::assertStringContainsString('the page checks: they open the running server', $withPages);
        self::assertStringContainsString('none would have changed this result', $report->restartAdvice([])['note']);
    }

    #[Test]
    public function a_page_seen_in_one_mode_only_is_not_a_pass(): void
    {
        file_put_contents($this->root . '/var/run/verify-e2e/run-1/pages/' . PageCheckResult::fileName('/x'), json_encode(['origin' => 'http://localhost:9502', 'path' => '/x', 'modes' => ['light' => ['status' => 200, 'html' => true, 'findings' => [], 'stylesheets' => []]]]));

        self::assertSame(VerificationResult::STATUS_INCOMPLETE, $this->check('/x', 'run-1')->status);
    }

    #[Test]
    public function without_a_host_run_or_a_result_it_is_incomplete_and_says_why(): void
    {
        self::assertStringContainsString('not started by bin/semitexa ai:verify', (string) $this->check('/x', null)->signal);

        file_put_contents($this->root . '/var/run/verify-e2e/run-1/pages.txt', "the page check filed nothing\n");
        $missing = $this->check('/x', 'run-1');
        self::assertSame(VerificationResult::STATUS_INCOMPLETE, $missing->status);
        self::assertStringContainsString('the page check filed nothing', (string) $missing->signal);
    }

    #[Test]
    public function a_response_that_is_not_html_is_skipped(): void
    {
        file_put_contents($this->root . '/var/run/verify-e2e/run-1/pages/' . PageCheckResult::fileName('/feed'), json_encode(['origin' => 'http://localhost:9502', 'path' => '/feed', 'modes' => ['light' => ['status' => 200, 'html' => false, 'findings' => [], 'stylesheets' => []], 'dark' => ['status' => 200, 'html' => false, 'findings' => [], 'stylesheets' => []]]]));

        self::assertSame(VerificationResult::STATUS_SKIPPED, $this->check('/feed', 'run-1')->status);
    }

    /**
     * Review, dev#256: a fragment only on positive evidence. <html> and the doctype are optional in
     * HTML, so a page without them is still a page and still checked. The spec's own patterns,
     * read out of it and run here (PCRE reads them as JS does).
     */
    #[Test]
    public function only_a_response_that_opens_with_an_element_and_holds_no_document_is_a_fragment(): void
    {
        $spec = (string) file_get_contents(dirname(__DIR__, 4) . '/resources/page-check/page-check.spec.ts');
        if (preg_match('~function isFragment\(body: string\): boolean \{\n\s+const start = body\.replace\(/(.+?)/, \'\'\);\n\s+return /(.+?)/i\.test\(start\)\n\s+&& !/(.+?)/i\.test\(body\);~', $spec, $m) !== 1) {
            self::fail('isFragment as written');
        }
        $isFragment = static function (string $body) use ($m): bool {
            $start = (string) preg_replace('~' . $m[1] . '~', '', $body);

            return preg_match('~' . $m[2] . '~i', $start) === 1 && preg_match('~' . $m[3] . '~i', $body) !== 1;
        };

        foreach (['<div class="cards"><a href="/x">Flat</a></div>', "<!-- cards -->\n<li>Flat</li>", '<template id="t"><p>x</p></template>'] as $partial) {
            self::assertTrue($isFragment($partial), $partial);
        }
        foreach (['<!doctype html><html lang="uk"><title>x</title>', '<title>Shop</title><input name="q">', '<html><p>x', 'Shop', '', '<body><p>x</p></body>', '<head><title>x</title></head><div>'] as $page) {
            self::assertFalse($isFragment($page), "a page, checked as one: {$page}");
        }
    }

    /** tk-page-check-split-host-and-fragments: /gallery/cards, rendered into a chat, failed for having no title or lang. */
    #[Test]
    public function an_html_fragment_is_skipped_and_said_to_be_one(): void
    {
        $view = ['status' => 200, 'html' => false, 'fragment' => true, 'findings' => [], 'stylesheets' => []];
        file_put_contents($this->root . '/var/run/verify-e2e/run-1/pages/' . PageCheckResult::fileName('/gallery/cards'), json_encode(['origin' => 'http://localhost:9502', 'path' => '/gallery/cards', 'modes' => ['light' => $view, 'dark' => $view]]));

        $result = $this->check('/gallery/cards', 'run-1');
        self::assertSame(VerificationResult::STATUS_SKIPPED, $result->status);
        self::assertStringContainsString('an HTML fragment, not a page', (string) $result->signal);
    }

    /**
     * tk-page-check-no-content (found by ../apartmens): /gallery/cards without ids answers 204, and
     * Chromium aborts a navigation to one, so the page was "could not be reached" and its task stayed
     * blocked. The spec asks again without a browser and files the 204 it gets.
     */
    #[Test]
    public function a_no_content_answer_is_skipped_and_said_to_be_one(): void
    {
        $view = ['status' => 204, 'html' => false, 'noContent' => true, 'findings' => [], 'stylesheets' => []];
        file_put_contents($this->root . '/var/run/verify-e2e/run-1/pages/' . PageCheckResult::fileName('/gallery/cards'), json_encode(['origin' => 'http://localhost:9502', 'path' => '/gallery/cards', 'modes' => ['light' => $view, 'dark' => $view]]));

        $result = $this->check('/gallery/cards', 'run-1');
        self::assertSame(VerificationResult::STATUS_SKIPPED, $result->status);
        self::assertStringContainsString('answers No Content', (string) $result->signal);
    }

    /** No Content is said only of a 204 or 205 in both modes; a 200 that claims it is a non-HTML answer. */
    #[Test]
    public function no_content_is_said_only_of_a_204_or_205(): void
    {
        $claimed = ['status' => 200, 'html' => false, 'noContent' => true, 'findings' => [], 'stylesheets' => []];
        file_put_contents($this->root . '/var/run/verify-e2e/run-1/pages/' . PageCheckResult::fileName('/feed'), json_encode(['origin' => 'http://localhost:9502', 'path' => '/feed', 'modes' => ['light' => $claimed, 'dark' => ['status' => 205] + $claimed]]));

        $result = $this->check('/feed', 'run-1');
        self::assertSame(VerificationResult::STATUS_SKIPPED, $result->status);
        self::assertStringContainsString('is not an HTML page', (string) $result->signal);
    }

    /**
     * Review, dev#260: No Content in light and a page in dark is no skip. The stylesheet changed and
     * light never loaded it, so this page was not checked, whatever dark showed.
     */
    #[Test]
    public function no_content_in_one_mode_and_a_page_in_the_other_is_not_skipped(): void
    {
        $css = 'packages/semitexa-platform-ui/src/Application/Static/css/components.css';
        $page = ['status' => 200, 'html' => true, 'findings' => [], 'stylesheets' => ['http://localhost/' . $css]];
        foreach ([[], [$css]] as $triggers) {
            file_put_contents($this->root . '/var/run/verify-e2e/run-1/pages/' . PageCheckResult::fileName('/mixed'), json_encode(['origin' => 'http://localhost:9502', 'path' => '/mixed', 'modes' => [
                'light' => ['status' => 204, 'html' => false, 'noContent' => true, 'findings' => [], 'stylesheets' => []],
                'dark' => $page,
            ]]));

            $result = $this->check('/mixed', 'run-1', $triggers);
            self::assertSame(VerificationResult::STATUS_INCOMPLETE, $result->status, 'no skip and no pass: ' . (json_encode($triggers) ?: ''));
            self::assertStringContainsString('not an HTML page in light while it was one in the other mode', (string) $result->signal);
        }
    }

    /** Independent review, dev#260: No Content in light and dark not reached says "not reached", not "a page". */
    #[Test]
    public function no_content_beside_a_mode_not_reached_is_reported_as_not_reached(): void
    {
        file_put_contents($this->root . '/var/run/verify-e2e/run-1/pages/' . PageCheckResult::fileName('/half'), json_encode(['origin' => 'http://localhost:9502', 'path' => '/half', 'modes' => [
            'light' => ['status' => 204, 'html' => false, 'noContent' => true, 'findings' => [], 'stylesheets' => []],
            'dark' => ['status' => 0, 'html' => true, 'findings' => [], 'stylesheets' => [], 'error' => 'net::ERR_CONNECTION_RESET'],
        ]]));

        $result = $this->check('/half', 'run-1');
        self::assertSame(VerificationResult::STATUS_INCOMPLETE, $result->status);
        self::assertStringContainsString('could not be reached in dark', (string) $result->signal);
        self::assertStringNotContainsString('while it was one in the other mode', (string) $result->signal);
    }

    /**
     * tk-verify-skipped-page-incomplete (found by ../apartmens after dev#260): a route that proved to
     * be no page was a required skip, so the run stayed incomplete with every other check green and
     * nothing anyone could fix. It is skipped, and not required; a page that is one is still required.
     */
    #[Test]
    public function a_route_that_is_no_page_does_not_leave_the_run_incomplete(): void
    {
        $views = [
            '/gallery/cards' => ['status' => 204, 'html' => false, 'noContent' => true, 'findings' => [], 'stylesheets' => []],
            '/cards' => ['status' => 200, 'html' => false, 'fragment' => true, 'findings' => [], 'stylesheets' => []],
            '/feed' => ['status' => 200, 'html' => false, 'findings' => [], 'stylesheets' => []],
        ];
        foreach ($views as $path => $view) {
            file_put_contents($this->root . '/var/run/verify-e2e/run-1/pages/' . PageCheckResult::fileName($path), json_encode(['origin' => 'http://localhost:9502', 'path' => $path, 'modes' => ['light' => $view, 'dark' => $view]]));
            $result = $this->check($path, 'run-1');
            self::assertSame(VerificationResult::STATUS_SKIPPED, $result->status, $path);
            self::assertFalse($result->required, "{$path} is no page: its skip must not make the run incomplete");
        }

        // The run as the report counts it: one other check passed, the no-page skip beside it.
        $passed = new VerificationResult($this->check('/gallery/cards', 'run-1')->target, VerificationResult::STATUS_PASS, 0, 'lint passed');
        self::assertTrue((new VerifyReportSerializer())->completed([$passed, $this->check('/gallery/cards', 'run-1')]));

        // Review, dev#262: /shop redirected to a non-HTML /feed is not /shop answering; still required.
        $redirected = ['status' => 200, 'html' => false, 'findings' => [], 'stylesheets' => [], 'landed' => '/feed'];
        file_put_contents($this->root . '/var/run/verify-e2e/run-1/pages/' . PageCheckResult::fileName('/shop'), json_encode(['origin' => 'http://localhost:9502', 'path' => '/shop', 'modes' => ['light' => $redirected, 'dark' => $redirected]]));
        $toFeed = $this->check('/shop', 'run-1');
        self::assertSame(VerificationResult::STATUS_INCOMPLETE, $toFeed->status);
        self::assertTrue($toFeed->required);
        self::assertStringContainsString('redirected to /feed', (string) $toFeed->signal);

        // A page that is one, not reached, is still required and still incomplete.
        file_put_contents($this->root . '/var/run/verify-e2e/run-1/pages/' . PageCheckResult::fileName('/shop'), json_encode(['origin' => 'http://localhost:9502', 'path' => '/shop', 'modes' => ['light' => ['status' => 0, 'html' => true, 'findings' => [], 'stylesheets' => [], 'error' => 'reset'], 'dark' => ['status' => 0, 'html' => true, 'findings' => [], 'stylesheets' => [], 'error' => 'reset']]]));
        $unreached = $this->check('/shop', 'run-1');
        self::assertTrue($unreached->required);
        self::assertFalse((new VerifyReportSerializer())->completed([$passed, $unreached]));
    }

    /** Review, dev#403: the account is typed only behind these, in this order; each was tried in the runner against a site that breaks it. */
    #[Test]
    public function the_spec_types_the_account_only_after_it_has_checked_where_it_goes(): void
    {
        // verify:accept-test-change the addresses and the sign-in are files of their own now, which the pictures of a change use too (tk-preview-visual-snapshots)
        [$spec, $pages, $signIn] = array_map(static fn (string $file): string => (string) file_get_contents(dirname(__DIR__, 4) . "/resources/page-check/{$file}"), ['page-check.spec.ts', 'pages.ts', 'sign-in.ts']);
        self::assertStringContainsString('await open(page, opened, base, ', $spec);
        self::assertStringContainsString('.filter((e) => new URL(e.path, base).origin === new URL(base).origin)', $pages, '//other.example/x is no page of this site');

        $at = -1;
        foreach ([
            "if (form.method !== 'post' || new URL(form.to).origin !== opened.origin || !await privateWay(opened, base)) return 'unsafe';",
            'form.fields[form.password][1] = PASSWORD;',
            'await send(new URL(form.to), base, {',
            "if (answer.status >= 400) return 'refused';",
            'await keepCookie(context, line, new URL(form.to));',
            "!from.hostname.endsWith('.' + site))) return;",
        ] as $step) {
            self::assertSame(1, substr_count($signIn, $step), $step);
            self::assertGreaterThan($at, strpos($signIn, $step), $step);
            $at = (int) strpos($signIn, $step);
        }
        self::assertSame(0, preg_match('~\.(fill|pressSequentially)\(|keyboard~', $spec . $pages . $signIn), 'nothing is typed into a page: its own code could take it anywhere');
    }

    /** The spec's own fallback: only a 204 or 205 its request got is filed as No Content. */
    #[Test]
    public function the_spec_files_no_content_only_for_what_its_own_request_got(): void
    {
        $spec = (string) file_get_contents(dirname(__DIR__, 4) . '/resources/page-check/page-check.spec.ts');
        // Only an aborted navigation is asked again (independent review, dev#260).
        self::assertMatchesRegularExpression("~const answered = String\\(e\\)\\.includes\\('net::ERR_ABORTED'\\)\\s+(?:\\s*//[^\\n]*)?\\s+\\? await context\\.request\\.get\\(new URL\\(path, base\\)\\.href, \\{ maxRedirects: 0, headers: host !== '' \\? \\{ Host: opened\\.host \\} : \\{\\} \\}\\)[^\\n]*\\n\\s+: 0;~", $spec);
        self::assertStringContainsString('modes[mode] = answered === 204 || answered === 205', $spec);
        self::assertStringContainsString('{ status: answered, html: false, noContent: true, findings: [], stylesheets: [] }', $spec);
    }

    /** @return iterable<string, array{array{shown?: mixed, chosen?: mixed}, array{shown?: mixed, chosen?: mixed}, list<string>, string}> */
    public static function modesOfItsOwn(): iterable
    {
        yield 'each in its turn' => [['shown' => 'light', 'chosen' => null], ['shown' => 'dark', 'chosen' => 'light'], [], '/os opened in light and dark: no contrast, label or skin finding'];
        yield 'a page that names no mode' => [['shown' => null], ['shown' => null], [], '/os opened in light and dark: no contrast, label or skin finding'];
        yield 'a site of one mode' => [['shown' => 'dark', 'chosen' => null], ['shown' => 'dark', 'chosen' => null], [], '/os opened in light and dark, and showed its dark mode both times: no contrast, label or skin finding'];
        yield 'a site of one mode with a finding' => [['shown' => 'dark', 'chosen' => null], ['shown' => 'dark', 'chosen' => null], ['color-contrast x3'], '/os — light: color-contrast x3 (it showed its dark mode both times)'];
        yield 'a script that goes against the browser' => [['shown' => 'light', 'chosen' => 'dark'], ['shown' => 'dark', 'chosen' => 'light'], ['color-contrast x3'], '/os — light: color-contrast x3 (in light its script had chosen dark, and in dark its script had chosen light)'];
        yield 'a finding in the mode nobody had chosen' => [['shown' => 'light', 'chosen' => 'dark'], ['shown' => 'dark', 'chosen' => null], ['color-contrast x3'], '/os — light: color-contrast x3 (in light its script had chosen dark; a site with that mode alone names it in the page: <html data-skin-mode="dark">)'];
        yield 'neither is a mode' => [['shown' => ['x'], 'chosen' => 'sepia'], ['shown' => ['x'], 'chosen' => 3], ['color-contrast x3'], '/os — light: color-contrast x3'];
    }

    /**
     * tk-verify-sees-one-mode-twice-with-an-account-theme: the account's saved theme, or the hour, chose one mode for
     * both openings, and the result said "opened in light and dark". The spec holds the mode it asks for now
     * (resources/page-check/mode.ts); a page whose own HTML names one keeps it, and that is said.
     *
     * @param array{shown?: mixed, chosen?: mixed} $light
     * @param array{shown?: mixed, chosen?: mixed} $dark
     * @param list<string> $found
     */
    #[Test]
    #[DataProvider('modesOfItsOwn')]
    public function a_page_seen_in_one_mode_twice_is_said_to_be_so(array $light, array $dark, array $found, string $says): void
    {
        $view = ['status' => 200, 'html' => true, 'stylesheets' => []];
        file_put_contents($this->root . '/var/run/verify-e2e/run-1/pages/' . PageCheckResult::fileName('/os'), json_encode(['origin' => 'http://localhost:9502', 'path' => '/os', 'modes' => ['light' => ['findings' => $found] + $light + $view, 'dark' => ['findings' => []] + $dark + $view]]));

        self::assertSame($says, $this->check('/os', 'run-1')->signal);
    }

    /** Review, dev#256: /shop redirected to a fragment is not /shop checked. */
    #[Test]
    public function a_fragment_reached_by_a_redirect_is_not_the_page_asked_for(): void
    {
        $view = ['status' => 200, 'html' => false, 'fragment' => true, 'findings' => [], 'stylesheets' => [], 'landed' => '/gallery/cards'];
        file_put_contents($this->root . '/var/run/verify-e2e/run-1/pages/' . PageCheckResult::fileName('/shop'), json_encode(['origin' => 'http://localhost:9502', 'path' => '/shop', 'modes' => ['light' => $view, 'dark' => $view]]));

        $result = $this->check('/shop', 'run-1');
        self::assertSame(VerificationResult::STATUS_INCOMPLETE, $result->status);
        self::assertStringContainsString('redirected to /gallery/cards', (string) $result->signal);
    }

    /**
     * REGRESSION (first live run, 2026-11-07). The 07.11 bug put back into
     * theme-demo.css passed on /theme-demo: that page never loads theme-demo.css,
     * so its clean view said nothing about the change.
     */
    #[Test]
    public function a_page_that_does_not_load_the_changed_stylesheet_is_no_pass(): void
    {
        $css = 'src/modules/ThemeDemo/src/Application/Static/css/theme-demo.css';
        $this->seen('/theme-demo', ['light' => [200, []], 'dark' => [200, []]], ['http://localhost/assets/skins/default/tokens.css']);

        $result = $this->check('/theme-demo', 'run-1', [$css]);
        self::assertSame(VerificationResult::STATUS_INCOMPLETE, $result->status);
        self::assertStringContainsString('does not load theme-demo.css', (string) $result->signal);

        $this->seen('/theme-demo', ['light' => [200, []], 'dark' => [200, ['color-contrast x9']]], ['http://localhost/assets/theme-demo/css/theme-demo.css?v=1']);
        self::assertSame(VerificationResult::STATUS_FAIL, $this->check('/theme-demo', 'run-1', [$css])->status, 'loaded: judged');
        self::assertSame(VerificationResult::STATUS_FAIL, $this->check('/theme-demo', 'run-1', [$css, 'src/modules/ThemeDemo/x.html.twig'])->status, 'a template changed too: the page can show it');

        // REGRESSION (review dev#216): loaded in one mode only is not loaded; another module's file of the same name is not this one.
        $platform = 'packages/semitexa-platform-ui/src/Application/Static/css/components.css';
        $this->seen('/both', ['light' => [200, []], 'dark' => [200, []]]);
        $both = json_decode((string) file_get_contents($this->root . '/var/run/verify-e2e/run-1/pages/' . PageCheckResult::fileName('/both')), true);
        foreach (['light', 'dark'] as $mode) {
            $one = $both;
            $one['modes'][$mode]['stylesheets'] = ['http://localhost/assets/platform-ui/css/components.css?v=1'];
            file_put_contents($this->root . '/var/run/verify-e2e/run-1/pages/' . PageCheckResult::fileName('/both'), json_encode($one));
            self::assertSame(VerificationResult::STATUS_INCOMPLETE, $this->check('/both', 'run-1', [$platform])->status, "only {$mode} loaded it");
        }
        $this->seen('/other', ['light' => [200, []], 'dark' => [200, []]], ['http://localhost/assets/shop/components.css']);
        self::assertSame(VerificationResult::STATUS_INCOMPLETE, $this->check('/other', 'run-1', [$platform])->status, 'a components.css of another directory');
        $this->seen('/skin', ['light' => [200, []], 'dark' => [200, []]], ['http://localhost/assets/skins/default/tokens.css']);
        self::assertSame(VerificationResult::STATUS_PASS, $this->check('/skin', 'run-1', ['packages/semitexa-theme/src/Application/Static/css/skins/default/tokens.css'])->status, 'a skin served from /assets/skins/');
    }

    /**
     * tk-page-check-stylesheet-credit-by-origin: a stylesheet at the changed one's path, served by
     * another host (a CDN, another site), is another file; only the app the page was opened on
     * earns the credit.
     */
    #[Test]
    public function a_stylesheet_from_another_host_is_not_the_changed_one(): void
    {
        $css = 'src/modules/ThemeDemo/src/Application/Static/css/theme-demo.css';
        $this->seen('/cdn', ['light' => [200, []], 'dark' => [200, []]], ['https://cdn.example.net/assets/theme-demo/css/theme-demo.css']);
        $result = $this->check('/cdn', 'run-1', [$css]);
        self::assertSame(VerificationResult::STATUS_INCOMPLETE, $result->status);
        self::assertStringContainsString('does not load theme-demo.css', (string) $result->signal);

        $this->seen('/own', ['light' => [200, []], 'dark' => [200, []]], ['http://LOCALHOST:9502/assets/theme-demo/css/theme-demo.css?v=2']);
        self::assertSame(VerificationResult::STATUS_PASS, $this->check('/own', 'run-1', [$css])->status, 'the base URL\'s own host, in any case');
    }

    /**
     * The spec writes what PageCheckResult reads; neither runs the other. A name changed on
     * one side alone would read as "the host filed nothing" on every page. The launcher's
     * side (bin/semitexa) is pinned in semitexa-ultimate, beside the copy it ships, so this
     * suite needs no installer checkout (review dev#216).
     */
    #[Test]
    public function the_spec_and_the_reader_agree(): void
    {
        // verify:accept-test-change the bin/semitexa assertions moved to semitexa-ultimate PageCheckLauncherTest, beside the copy it ships
        $package = dirname(__DIR__, 4);
        $spec = (string) file_get_contents($package . '/resources/page-check/page-check.spec.ts');
        $config = (string) file_get_contents($package . '/resources/page-check/playwright.config.ts');
        $opens = (string) file_get_contents($package . '/resources/page-check/pages.ts') . (string) file_get_contents($package . '/resources/page-check/sign-in.ts');

        foreach (['PAGE_CHECK_PAGES', 'PAGE_CHECK_OUT'] as $env) {
            self::assertStringContainsString("process.env.{$env}", $spec);
        }
        self::assertStringContainsString("createHash('sha256').update(host !== '' ? `\${host}\\t\${path}` : path).digest('hex')", $spec, 'the file name PageCheckResult::fileName() reads');
        self::assertSame(hash('sha256', "a.test\t/") . '.json', PageCheckResult::fileName('/', 'a.test'), 'per host for a tenant page (review, dev#392)');
        self::assertSame(hash('sha256', '/') . '.json', PageCheckResult::fileName('/'));
        self::assertStringContainsString('`${file}.json`', $spec);
        self::assertStringContainsString("['light', 'dark']", $spec, 'both modes, as PageCheckResult::MODES');
        self::assertSame(['light', 'dark'], PageCheckResult::MODES);
        self::assertMatchesRegularExpression('~addInitScript\(keepMode, mode\);\s+const page = await context\.newPage\(\);~', $spec, 'before the first page of the context');
        self::assertStringContainsString('screenshot: html ? screenshot : undefined, shown, chosen };', $spec, 'what PageModes reads');
        foreach (['status', 'html', 'findings', 'stylesheets', 'landed'] as $key) {
            self::assertMatchesRegularExpression('/\b' . $key . '\b/', $spec, "the spec writes {$key}");
        }
        self::assertStringContainsString("testMatch: ['page-check.spec.ts']", $config, 'the config runs this spec and none of the project');
        // tk-page-check-split-host-and-fragments: the public site when the project declares one, and fragments are no pages.
        self::assertStringContainsString("process.env.PLAYWRIGHT_PUBLIC_URL || process.env.PLAYWRIGHT_BASE_URL", $spec);
        // idea-verify-page-check-needs-tenant-origin: a tenant's page is opened on its host, which resolves to the base URL's server.
        self::assertStringContainsString('page.goto(opened.href', $opens);
        self::assertStringContainsString('const url = new URL(path, base);', $opens);
        // Only the checked endpoint, host and port, is mapped (review, dev#392).
        self::assertStringContainsString("--host-resolver-rules=\${hosts.map((h) => `MAP \${h}:\${port} \${baseUrl.hostname}`).join(', ')}", $opens);
        self::assertStringContainsString("const port = baseUrl.port !== '' ? baseUrl.port : (baseUrl.protocol === 'https:' ? '443' : '80');", $opens);
        self::assertStringContainsString('modes[mode] = { status, html, fragment, findings, stylesheets, landed', $spec, 'the spec writes fragment into the result PageCheckResult reads (review, dev#256)');
        self::assertStringContainsString("findings.push('an empty HTML response')", $spec, 'an empty page is a finding, not a skip');
        self::assertStringNotContainsString('response!.text().catch', $spec, 'an unreadable body is an error, not a non-HTML answer');
        self::assertStringContainsString('(v.html || v.fragment === true) && v.landed', $spec, 'a redirect is reported for a fragment too');
    }

    /** @return list<string> */
    private function paths(string $file, string $kind): array
    {
        return array_map(
            static fn (VerificationTarget $t): string => (string) $t->commandInput['path'],
            PageCheckTargets::of([new ChangedFile($file, $kind)], VerificationPlan::SCOPE_STANDARD, self::ROUTES),
        );
    }

    /**
     * @param array<string, array{int, list<string>}> $modes
     * @param list<string>|null $stylesheets what the page loaded
     */
    private function seen(string $path, array $modes, ?array $stylesheets = null, string $origin = 'http://localhost:9502', ?float $openedAt = null, ?string $landed = null): void
    {
        $out = [];
        foreach ($modes as $mode => [$status, $findings]) {
            $out[$mode] = ['status' => $status, 'html' => true, 'findings' => $findings, 'stylesheets' => $stylesheets ?? []] + ($status === 0 ? ['error' => 'net::ERR_CONNECTION_REFUSED'] : []) + ($landed !== null ? ['landed' => $landed] : []);
        }
        file_put_contents($this->root . '/var/run/verify-e2e/run-1/pages/' . PageCheckResult::fileName($path), json_encode(['path' => $path, 'origin' => $origin, 'openedAt' => $openedAt ?? microtime(true), 'modes' => $out]));
    }

    /** @param list<string> $triggers the changed files that chose the page */
    private function check(string $path, ?string $run, array $triggers = [], string $declaredIn = ''): VerificationResult
    {
        $target = new VerificationTarget(VerificationTarget::TYPE_PAGE, "page:{$path}", 'test', $triggers, commandInput: ['path' => $path, 'declared_in' => $declaredIn]);

        return (new PageCheckResult($this->root, $run))->check($target);
    }
}
