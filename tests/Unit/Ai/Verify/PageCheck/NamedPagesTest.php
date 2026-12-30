<?php

declare(strict_types=1);

namespace Semitexa\Dev\Tests\Unit\Ai\Verify\PageCheck;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Discovery\AttributeDiscovery;
use Semitexa\Core\ModuleRegistry;
use Semitexa\Dev\Application\Service\Ai\Verify\ChangedFile;
use Semitexa\Dev\Application\Service\Ai\Verify\NamedPages;
use Semitexa\Dev\Application\Service\Ai\Verify\PageCheckResult;
use Semitexa\Dev\Application\Service\Ai\Verify\PageCheckTargets;
use Semitexa\Dev\Application\Service\Ai\Verify\PageRoutes;
use Semitexa\Dev\Application\Service\Ai\Verify\PageUsers;
use Semitexa\Dev\Application\Service\Ai\Verify\VerificationPlan;
use Semitexa\Dev\Application\Service\Ai\Verify\VerificationResult;
use Semitexa\Dev\Application\Service\Ai\Verify\VerificationTarget;
use Semitexa\Dev\Tests\Unit\Ai\Verify\PageCheck\Fixture\PlainResource;
use Semitexa\Dev\Tests\Unit\Ai\Verify\PageCheck\Fixture\QueuePageResource;

/**
 * REGRESSION (tk-verify-opens-a-page-with-its-record): the content editor opens only with ?ref=…, so ai:verify opened
 * the list beside it and never the editor. Its white-on-white toolbar passed twice.
 */
final class NamedPagesTest extends TestCase
{
    use AmbientTenants;

    private const string EDITOR = 'src/modules/News/src/Application/View/templates/pages/editor.html.twig';
    private const string ARTICLE = 'src/modules/News/src/Application/View/templates/pages/article.html.twig';
    private const string TEASER = 'src/modules/News/src/Application/View/templates/partials/teaser.html.twig';
    private const string STYLES = 'src/modules/News/src/Application/Static/css/editor.css';

    private string $root;

    protected function setUp(): void
    {
        $this->setAmbientTenantsAside();
        $this->root = sys_get_temp_dir() . '/named-pages-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/var/run/verify-e2e/run-1/pages', 0777, true);
        foreach ([self::EDITOR => '<html></html>', self::ARTICLE => "{% include '@project-layouts-News/partials/teaser.html.twig' %}", self::TEASER => '<b></b>'] as $file => $content) {
            is_dir(\dirname("{$this->root}/{$file}")) || mkdir(\dirname("{$this->root}/{$file}"), 0777, true);
            file_put_contents("{$this->root}/{$file}", $content);
        }
    }

    protected function tearDown(): void
    {
        try {
            exec('rm -rf ' . escapeshellarg($this->root));
        } finally {
            $this->putAmbientTenantsBack();
        }
    }

    #[Test]
    public function the_project_names_them_in_its_composer_json(): void
    {
        self::assertSame([], NamedPages::of($this->root), 'no composer.json');
        file_put_contents($this->root . '/composer.json', '{"extra": {"semitexa": {"registry": {}}}}');
        self::assertSame([], NamedPages::of($this->root), 'none named');
        $this->nameInComposerJson(['/editor?ref=1', '/news/first', '/editor?ref=1', 7, null]);
        self::assertSame(['/editor?ref=1', '/news/first', '7', 'null'], NamedPages::of($this->root), 'each once; what is no text is kept, to be refused');
        $this->nameInComposerJson('/editor?ref=1');
        self::assertSame(['/editor?ref=1'], NamedPages::of($this->root), 'one, with no list around it');
    }

    /** Read as a file that names nothing, a run would pass without the pages it names. */
    #[Test]
    #[TestWith([false])]
    #[TestWith([true])] // to a file that is gone, or in a directory that may not be entered
    public function a_composer_json_that_cannot_be_read_stops_the_check(bool $linked): void
    {
        $linked ? symlink('kept/elsewhere/composer.json', $this->root . '/composer.json') : file_put_contents($this->root . '/composer.json', '{"extra": ');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('/composer.json cannot be read as JSON, so the pages it names for the check are not known.');
        NamedPages::of($this->root);
    }

    #[Test]
    #[TestWith(['/', true])]
    #[TestWith(['/editor?ref=pages:home&lang=uk', true])]
    #[TestWith(['/новини/перша', true])]
    #[TestWith(['/news/%D0%B0?q=a+b', true])]
    #[TestWith(['', false])]
    #[TestWith(['editor', false])]
    #[TestWith(['https://example.com/', false])]
    #[TestWith(['//example.com/', false])]
    #[TestWith(['/\\example.com/', false])]
    #[TestWith(["/a\n/b", false])]
    #[TestWith(["/a\n", false])]
    #[TestWith(["/a\thost", false])]
    #[TestWith(['/a b', false])]
    #[TestWith(['/news/{slug}', false])]
    #[TestWith(['/news#top', false])]
    #[TestWith(['7', false])]
    #[TestWith(['/.well-known/a..b/...?next=/../c', true])]
    #[TestWith(['/news/../logout', false])]
    #[TestWith(['/news/%2E%2e/logout', false])]
    #[TestWith(['/news/./first', false])]
    #[TestWith(['/news/..?q=1', false])]
    public function only_a_path_of_this_site_is_an_address(string $address, bool $usable): void
    {
        self::assertSame($usable, NamedPages::malformed($address) === null);
    }

    /** The editor opened with a record, beside the list, for a template both render. */
    #[Test]
    public function a_page_is_opened_at_the_address_named_for_it(): void
    {
        $this->nameInComposerJson(['/editor?ref=1']);

        self::assertSame(['/editor?ref=1', '/editor'], $this->opened([self::EDITOR]));
        self::assertSame([true, false], array_map(static fn (VerificationTarget $t): bool => ($t->commandInput['named'] ?? false) === true, $this->targets([self::EDITOR])), 'its 404 is read as a missing record');
        self::assertSame([], $this->unopened([self::EDITOR]));
    }

    #[Test]
    public function a_page_with_a_parameter_is_opened_at_the_address_named_for_it(): void
    {
        $this->nameInComposerJson(['/news/first']);

        self::assertSame(['/news/first'], $this->opened([self::ARTICLE]), 'chosen by its template, so no fallback page beside it');
        self::assertSame(['/news/first'], $this->opened([self::TEASER]), 'and by what its template includes');
        self::assertSame(['/editor'], $this->opened([self::EDITOR]), 'and not for a template it does not render');
        self::assertSame([], $this->unopened([self::ARTICLE]));
    }

    /** Said, since a pass of the module's other pages read as if this one had been looked at; and it blocks nobody. */
    #[Test]
    public function a_page_that_needs_a_record_and_has_none_named_is_said_not_to_be_opened(): void
    {
        [$target] = $this->unopened([self::ARTICLE, self::TEASER]);
        $result = (new PageCheckResult($this->root, 'run-1'))->check($target);

        self::assertSame([VerificationResult::STATUS_SKIPPED, false], [$result->status, $result->required]);
        self::assertSame('/news/{slug} was NOT opened: it renders article.html.twig, teaser.html.twig, and its address needs a record. Name one that exists here in composer.json, extra.semitexa.verify.pages', $result->signal);
        self::assertContains('/editor', $this->opened([self::ARTICLE]), 'the module\'s other pages are opened, as before');
        self::assertSame([], $this->unopened([self::EDITOR]), 'nothing is said of a template it does not render');
        self::assertSame([], $this->unopened([self::ARTICLE], VerificationPlan::SCOPE_MINIMAL));
    }

    /** @return iterable<string, array{string, bool, string}> */
    public static function addressesNoPageAnswersAt(): iterable
    {
        yield 'no such route' => ['/nothing/here/at-all', true, 'no GET route answers there'];
        yield 'not an address' => ['news/first', true, 'it has to be a path of this site'];
        yield 'it acts when opened' => ['/news/first/delete', true, 'no page the check opens'];
        yield 'it gives JSON' => ['/news.json', true, 'no page the check opens'];
        yield 'an API address' => ['/api/status', true, 'no page the check opens'];
        yield 'only a POST' => ['/news/save/now', true, 'no GET route answers there'];
        yield 'reached by name only' => ['/feed', true, 'no GET route answers there'];
        yield 'a requirement it does not meet' => ['/archive/first', true, 'no GET route answers there'];
        yield 'behind a sign-in, with no account' => ['/desk?tab=2', false, 'set CMS_E2E_EMAIL and CMS_E2E_PASSWORD'];
    }

    /** Whoever named it believes that page is checked: a typing mistake must not pass for a look at it. */
    #[Test]
    #[\PHPUnit\Framework\Attributes\DataProvider('addressesNoPageAnswersAt')]
    public function a_named_address_no_page_answers_at_is_told_and_not_opened(string $address, bool $blocks, string $why): void
    {
        $this->nameInComposerJson([$address]);
        [$target] = $this->unopened([self::EDITOR]);
        $result = (new PageCheckResult($this->root, 'run-1'))->check($target);

        self::assertSame($blocks ? [VerificationResult::STATUS_INCOMPLETE, true] : [VerificationResult::STATUS_SKIPPED, false], [$result->status, $result->required]);
        self::assertStringStartsWith("{$address} was NOT opened: composer.json, extra.semitexa.verify.pages names it, and ", $result->signal);
        self::assertStringContainsString($why, $result->signal);
        self::assertSame(['/editor'], $this->opened([self::EDITOR]), 'the browser is not sent there');
        self::assertSame(['/editor', '/news/archive'], $this->opened(['src/theme.css']), 'nor for a file that opens every page of the project');
        self::assertSame([], $this->unopened(['src/modules/News/src/News.php']), 'a change no page shows opens none, and asks for none');
    }

    #[Test]
    public function a_changed_composer_json_is_told_at_once_what_is_wrong_with_it(): void
    {
        $this->nameInComposerJson(['/nothing/here/at-all', '/news/first']);

        self::assertSame([['/nothing/here/at-all', ['composer.json']]], array_map(static fn (VerificationTarget $t): array => [self::pathOf($t), $t->triggeredBy], $this->unopened(['composer.json'])));
    }

    #[Test]
    public function with_an_account_a_protected_page_is_opened_at_its_address(): void
    {
        $this->nameInComposerJson(['/desk?tab=2']);
        $all = array_column($this->routes(signedIn: true), 'path');

        self::assertContains('/desk?tab=2', $all);
        self::assertSame([], array_filter($this->routes(signedIn: true), static fn (array $r): bool => isset($r['problem'])));
    }

    /** As the router takes it: a route for this very path before one whose parameter would match it. */
    #[Test]
    public function the_route_that_answers_is_the_routers_choice(): void
    {
        $this->nameInComposerJson(['/news/archive?year=2026', '/archive/2026']);
        $named = array_values(array_filter($this->routes(), static fn (array $r): bool => $r['named'] ?? false));

        self::assertSame([['/news/archive?year=2026', self::module('pages/archive.html.twig')], ['/archive/2026', self::module('pages/year.html.twig')]], array_map(static fn (array $r): array => [$r['path'], $r['template']], $named));

        // Of several that match, the first: listed with the file that declares it.
        $discovery = $this->createStub(AttributeDiscovery::class);
        $discovery->method('getEnrichedRoutes')->willReturn([
            ['class' => PlainResource::class] + self::route('/news/{slug}', ''),
            ['class' => QueuePageResource::class] + self::route('/news/{id}', ''),
        ]);
        $listed = array_values(array_filter(PageRoutes::of($discovery, null, named: ['/news/first']), static fn (array $r): bool => $r['path'] === '/news/first'));
        self::assertSame([(new \ReflectionClass(PlainResource::class))->getFileName()], array_column($listed, 'file'));
    }

    /** Eight pages at most, and eight named ones besides: neither takes the other's place, and a named one left out is said. */
    #[Test]
    public function named_pages_are_counted_by_themselves(): void
    {
        $more = [...array_map(static fn (int $i): array => self::route("/p{$i}", 'pages/other.html.twig'), range(1, PageCheckTargets::LIMIT)), self::route('/a/very/deep/page/with/a/{what}', 'pages/other.html.twig')];
        $before = $this->opened([self::STYLES], $more);
        $this->nameInComposerJson(['/a/very/deep/page/with/a/record?id=1']);
        self::assertCount(PageCheckTargets::LIMIT, $before);
        self::assertSame(['/a/very/deep/page/with/a/record?id=1', ...$before], $this->opened([self::STYLES], $more));

        $this->nameInComposerJson(array_map(static fn (int $i): string => "/news/{$i}", range(1, PageCheckTargets::LIMIT + 2)));
        $targets = $this->targets([self::ARTICLE]);
        [$left] = $unopened = array_values(array_filter($targets, static fn (VerificationTarget $t): bool => !PageCheckTargets::isOpened($t)));
        $result = (new PageCheckResult($this->root, 'run-1'))->check($left);
        self::assertSame([PageCheckTargets::LIMIT, 2], [count($targets) - count($unopened), count($unopened)]);
        self::assertSame([VerificationResult::STATUS_SKIPPED, false], [$result->status, $result->required]);
        self::assertStringEndsWith(' was NOT opened: composer.json, extra.semitexa.verify.pages names it, and one run opens the first 8 of the named pages a change shows on', $result->signal);
    }

    /** Naming a page that needs no record must not cost it the look it had without a name (review, dev#426). */
    #[Test]
    public function a_named_page_over_the_limit_is_opened_as_any_other_when_it_is_one(): void
    {
        $more = [self::route('/zz', 'pages/other.html.twig'), self::route('/q/{which}', 'pages/other.html.twig')];
        $short = array_map(static fn (int $i): array => self::route("/{$i}", 'pages/other.html.twig'), range(1, PageCheckTargets::LIMIT));
        $this->nameInComposerJson([...array_map(static fn (int $i): string => "/{$i}", range(1, PageCheckTargets::LIMIT)), '/zz', '/q/1']);
        $targets = $this->targets([self::STYLES], more: [...$short, ...$more]);
        $opened = array_values(array_filter($targets, PageCheckTargets::isOpened(...)));

        self::assertSame(['/1', '/2', '/3', '/4', '/5', '/6', '/7', '/8', '/zz', '/editor', '/news/archive'], array_map(self::pathOf(...), $opened));
        self::assertSame([...array_fill(0, PageCheckTargets::LIMIT, true), false, false, false], array_map(static fn (VerificationTarget $t): bool => ($t->commandInput['named'] ?? false) === true, $opened));
        self::assertSame(['/q/1'], array_map(self::pathOf(...), array_values(array_filter($targets, static fn (VerificationTarget $t): bool => !PageCheckTargets::isOpened($t)))), 'one that is a page only by its record is said to be left out');
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function landings(): iterable
    {
        yield 'as asked' => ['/editor?ref=1', '/editor?ref=1', true];
        yield 'an empty query is none' => ['/editor?', '/editor', true];
        yield 'letters the browser writes in bytes' => ['/новини?q=перша', '/%D0%BD%D0%BE%D0%B2%D0%B8%D0%BD%D0%B8?q=%D0%BF%D0%B5%D1%80%D1%88%D0%B0', true];
        yield 'a slash at the end' => ['/editor?ref=1', '/editor/?ref=1', true];
        yield 'another record' => ['/editor?ref=1', '/editor?ref=2', false];
        yield 'no record' => ['/editor?ref=1', '/editor', false];
        yield 'a value cut in two' => ['/editor?ref=a%26b=c', '/editor?ref=a&b=c', false];
        yield 'a plus read as a space' => ['/editor?ref=a%2Bb', '/editor?ref=a+b', false];
        yield 'a part of the path cut in two' => ['/news/a%2Fb', '/news/a/b', false];
        yield 'names in another order' => ['/editor?a=1&b[y]=2&b[x]=3', '/editor?b[x]=3&b[y]=2&a=1', true];
        yield 'two spellings of one name, the other one last' => ['/editor?a.b=1&a_b=2', '/editor?a_b=2&a.b=1', false];
        yield 'values of a list in another order' => ['/editor?a[]=1&a[]=2', '/editor?a[]=2&a[]=1', false];
        yield 'a value that only looks equal' => ['/editor?ref=1', '/editor?ref=01', false];
    }

    /** A redirect that changes what the application is asked for shows another record (review, dev#426). */
    #[Test]
    #[\PHPUnit\Framework\Attributes\DataProvider('landings')]
    public function the_page_seen_is_the_one_asked_for_by_what_the_application_reads(string $asked, string $landed, bool $same): void
    {
        $this->seen($asked, 200, [], landed: $landed);
        self::assertSame($same ? VerificationResult::STATUS_PASS : VerificationResult::STATUS_INCOMPLETE, $this->check($asked, [self::ARTICLE], named: true)->status);

        $this->seen($asked, 200, [], landed: $landed, firstStatus: 302);
        $moved = $this->check($asked, [self::ARTICLE], named: true);
        self::assertSame($same ? VerificationResult::STATUS_PASS : VerificationResult::STATUS_INCOMPLETE, $moved->status);
        self::assertStringStartsWith($same ? "{$asked} opened in light and dark" : "{$asked} answers 302 to {$landed}, checked there", $moved->signal);
    }

    /** What the other page shows is not the record that was named, though it loads the changed stylesheet (review, dev#426). */
    #[Test]
    public function a_named_address_that_moves_to_another_record_is_not_looked_at(): void
    {
        $styles = ['/assets/News/css/editor.css'];
        $this->seen('/editor?ref=1', 200, [], landed: '/editor?ref=2', firstStatus: 302, stylesheets: $styles);
        $this->seen('/editor', 200, [], stylesheets: $styles);
        $named = $this->check('/editor?ref=1', [self::STYLES], named: true);
        $shown = $this->check('/editor', [self::STYLES], named: false);

        self::assertSame([VerificationResult::STATUS_INCOMPLETE, true], [$named->status, $named->required]);
        self::assertSame('/editor?ref=1 answers 302 to /editor?ref=2, checked there in light and dark: no finding, and that is another address than composer.json, extra.semitexa.verify.pages names', $named->signal);
        self::assertSame(VerificationResult::STATUS_PASS, $shown->status);
        self::assertSame($named, (new PageCheckResult($this->root, 'run-1'))->settle([$named, $shown])[0], 'nor does another page that shows the change make up for it');
        $this->seen('/editor?ref=1', 200, [], landed: '/editor?ref=2', firstStatus: 302);
        $unstyled = $this->check('/editor?ref=1', [self::STYLES], named: true);
        self::assertSame([$unstyled, true], [(new PageCheckResult($this->root, 'run-1'))->settle([$unstyled, $shown])[0], $unstyled->required], 'whatever the page it moved to loads');

        $this->seen('/editor?ref=1', 200, [], landed: '/editor?ref=2', firstStatus: 302, stylesheets: $styles);
        $plain = $this->check('/editor?ref=1', [self::STYLES], named: false);
        self::assertSame([VerificationResult::STATUS_SKIPPED, false], [$plain->status, $plain->required], 'a page nobody named may move, as before');
        $this->seen('/editor?ref=1', 200, [], landed: '/login', firstStatus: 302, stylesheets: $styles, signIn: 'needed');
        $behind = $this->check('/editor?ref=1', [self::STYLES], named: true);
        self::assertSame([VerificationResult::STATUS_SKIPPED, false], [$behind->status, $behind->required], 'behind a sign-in with no account to give, as before');
    }

    /** Two tenants, a page each at one address that needs a record: neither is lost behind the other (review, dev#426). */
    #[Test]
    public function a_page_that_needs_a_record_is_said_for_each_tenant(): void
    {
        foreach (['ONE', 'TWO'] as $tenant) {
            putenv("TENANT_{$tenant}_MODULES={$tenant}");
            putenv("TENANT_{$tenant}_DOMAIN=" . strtolower($tenant) . '.test');
        }
        try {
            $routes = $files = [];
            foreach (['ONE', 'TWO'] as $module) {
                $files[] = $file = "src/modules/{$module}/src/Application/View/templates/pages/{$module}.html.twig";
                mkdir(\dirname("{$this->root}/{$file}"), 0777, true);
                file_put_contents("{$this->root}/{$file}", '<html></html>');
                $routes[] = ['path' => '/shared/{slug}', 'module' => $module, 'template' => "@project-layouts-{$module}/pages/{$module}.html.twig"];
            }
            $changed = array_map(static fn (string $file): ChangedFile => new ChangedFile($file, ChangedFile::KIND_TEMPLATE), $files);
            $targets = PageCheckTargets::of($changed, VerificationPlan::SCOPE_STANDARD, $routes, new PageUsers($this->root, $routes));

            self::assertSame([['page:one.test/shared/{slug}', [$files[0]], false], ['page:two.test/shared/{slug}', [$files[1]], false]], array_map(static fn (VerificationTarget $t): array => [$t->id, $t->triggeredBy, $t->commandInput['blocks'] ?? null], $targets));
        } finally {
            foreach (['ONE', 'TWO'] as $tenant) {
                putenv("TENANT_{$tenant}_MODULES");
                putenv("TENANT_{$tenant}_DOMAIN");
            }
        }
    }

    /** One address, a site of several tenants: each host's answer is its own, and is not lost behind another's. */
    #[Test]
    public function what_a_host_answers_is_said_of_that_host(): void
    {
        foreach (['ONE', 'TWO', 'THREE'] as $tenant) {
            putenv("TENANT_{$tenant}_MODULES={$tenant}");
            putenv("TENANT_{$tenant}_DOMAIN=" . strtolower($tenant) . '.test');
        }
        try {
            $modules = $this->createStub(ModuleRegistry::class);
            $modules->method('getModuleNameForClass')->willReturnCallback(static fn (string $class): string => $class);
            $discovery = $this->createStub(AttributeDiscovery::class);
            $discovery->method('getEnrichedRoutes')->willReturn([
                ['class' => 'ONE', 'tenantScopes' => ['one']] + self::route('/news/{slug}', ''),
                ['class' => 'TWO', 'tenantScopes' => ['two'], 'accessType' => 'protected'] + self::route('/news/{slug}', ''),
                ['class' => 'THREE', 'tenantScopes' => ['three'], 'produces' => ['application/json']] + self::route('/news/{slug}', ''),
            ]);
            $said = static function (bool $signedIn) use ($discovery, $modules): array {
                $named = array_values(array_filter(PageRoutes::of($discovery, $modules, $signedIn, ['/news/first']), static fn (array $r): bool => $r['path'] === '/news/first'));
                $targets = PageCheckTargets::of([new ChangedFile('composer.json', ChangedFile::KIND_NON_PHP)], VerificationPlan::SCOPE_STANDARD, $named);

                return [array_column(array_filter($named, static fn (array $r): bool => $r['named'] ?? false), 'module'), array_map(static fn (VerificationTarget $t): array => [$t->id, strstr(is_string($t->commandInput['unopened'] ?? null) ? $t->commandInput['unopened'] : '', ' was NOT opened: ', true), $t->commandInput['blocks'] ?? null], $targets)];
            };

            self::assertSame([['ONE'], [['page:two.test/news/first', '/news/first on two.test', false], ['page:three.test/news/first', '/news/first on three.test', false]]], $said(false));
            self::assertSame([['ONE', 'TWO'], [['page:three.test/news/first', '/news/first on three.test', false]]], $said(true));
        } finally {
            foreach (['ONE', 'TWO', 'THREE'] as $tenant) {
                putenv("TENANT_{$tenant}_MODULES");
                putenv("TENANT_{$tenant}_DOMAIN");
            }
        }
    }

    /** A page that gives rows or nothing is no page a person reads: skipped where the check found it, and put right where the project named it. */
    #[Test]
    public function a_named_address_that_gives_no_page_is_no_look_at_one(): void
    {
        $this->seen('/news/first', 200, [], html: false);
        $named = $this->check('/news/first', [self::ARTICLE], named: true);
        $plain = $this->check('/news/first', [self::ARTICLE], named: false);

        self::assertSame([VerificationResult::STATUS_INCOMPLETE, true], [$named->status, $named->required]);
        self::assertSame('/news/first is not an HTML page: nothing a person reads (composer.json, extra.semitexa.verify.pages names it)', $named->signal);
        self::assertSame([VerificationResult::STATUS_SKIPPED, false], [$plain->status, $plain->required]);
    }

    /** Another database holds other records: a 404 there says nothing of the change, and is no look at the page. */
    #[Test]
    public function a_named_record_that_is_not_here_is_no_failure_of_the_change_and_no_pass(): void
    {
        $this->seen('/news/first', 404, ['console: Failed to load resource']);
        $named = $this->check('/news/first', [self::ARTICLE], named: true);
        $plain = $this->check('/news/first', [self::ARTICLE], named: false);

        self::assertSame([VerificationResult::STATUS_INCOMPLETE, true], [$named->status, $named->required]);
        self::assertStringContainsString('the record it names is not in this database, or the change took the page away', $named->signal);
        self::assertSame(VerificationResult::STATUS_FAIL, $plain->status, 'a page with no record in its address that answers 404 is broken, as before');

        $this->seen('/news/first', 500, []);
        self::assertSame(VerificationResult::STATUS_FAIL, $this->check('/news/first', [self::ARTICLE], named: true)->status);
        $this->seen('/news/first', 200, ['color-contrast x3']);
        self::assertSame(VerificationResult::STATUS_FAIL, $this->check('/news/first', [self::ARTICLE], named: true)->status, 'the white toolbar on a white page');
        $this->seen('/news/first', 200, []);
        self::assertSame(VerificationResult::STATUS_PASS, $this->check('/news/first', [self::ARTICLE], named: true)->status);
    }

    /** How to name one is told where no page showed the stylesheet, and not to a project that has named one for it. */
    #[Test]
    public function how_to_name_a_page_is_told_where_it_would_help(): void
    {
        $this->seen('/editor', 200, []);
        $this->seen('/editor?ref=1', 200, ['color-contrast x3']);
        $list = $this->check('/editor', [self::STYLES], named: false);
        $settle = fn (VerificationResult ...$results): string => (new PageCheckResult($this->root, 'run-1'))->settle(array_values($results))[0]->signal;

        self::assertStringEndsWith('no other opened page showed editor.css. A page that needs a record in its address is opened once composer.json, extra.semitexa.verify.pages names one', $settle($list));
        self::assertStringEndsWith('no other opened page showed editor.css', $settle($list, $this->check('/editor?ref=1', [self::STYLES], named: true)));
    }

    /** A page with a parameter cannot be opened, so it is no reason to stop looking for pages that can. */
    #[Test]
    public function a_package_with_only_pages_that_need_a_record_still_opens_the_pages_built_on_it(): void
    {
        $kit = 'packages/semitexa-kit/src/Application/';
        foreach (['packages/semitexa-kit/composer.json' => '{"extra": {"semitexa-module": {"name": "Kit", "template_alias": "project-layouts-Kit"}}}', self::EDITOR => "{% extends '@project-layouts-Kit/layouts/base.html.twig' %}"] as $file => $content) {
            is_dir(\dirname("{$this->root}/{$file}")) || mkdir(\dirname("{$this->root}/{$file}"), 0777, true);
            file_put_contents("{$this->root}/{$file}", $content);
        }
        $routes = [
            ['path' => '/kit/{id}', 'module' => 'semitexa-kit', 'template' => ''],
            ['path' => '/editor', 'module' => 'News', 'template' => self::module('pages/editor.html.twig')],
        ];

        self::assertSame(['/editor'], (new PageUsers($this->root, $routes))->builtOn($kit . 'Static/css/kit.css'));
        self::assertSame(['/editor'], (new PageUsers($this->root, [...$routes, ['path' => '/kit/first', 'module' => 'semitexa-kit', 'template' => '', 'problem' => 'it is behind a sign-in']]))->builtOn($kit . 'Static/css/kit.css'), 'nor is a named one that is not opened');
        self::assertSame([], (new PageUsers($this->root, [...$routes, ['path' => '/kit/first', 'module' => 'semitexa-kit', 'template' => '']]))->builtOn($kit . 'Static/css/kit.css'), 'it has a page of its own to open');
    }

    #[Test]
    public function the_plan_opens_pages_only_when_the_browser_is_sent_to_one(): void
    {
        $plan = static fn (VerificationTarget ...$targets): VerificationPlan => new VerificationPlan(VerificationPlan::SCOPE_STANDARD, VerificationPlan::SCOPE_STANDARD, [], array_values($targets));
        $this->nameInComposerJson(['/nothing/here/at-all']);

        self::assertFalse($plan(...$this->unopened([self::EDITOR]))->opensPages());
        self::assertTrue($plan(...$this->targets([self::EDITOR]))->opensPages());
    }

    /** @param list<mixed>|string $pages */
    private function nameInComposerJson(array|string $pages): void
    {
        file_put_contents($this->root . '/composer.json', json_encode(['extra' => ['semitexa' => ['verify' => ['pages' => $pages]]]], JSON_THROW_ON_ERROR));
    }

    private static function module(string $template): string
    {
        return '@project-layouts-News/' . $template;
    }

    /** @return array<string, mixed> a route as discovery gives it, its resource naming the template */
    private static function route(string $path, string $template): array
    {
        return ['path' => $path, 'methods' => ['GET'], 'accessType' => 'public', 'template' => self::module($template)];
    }

    /**
     * What PageRoutes lists for the module. The template is put in afterwards: here no resource class names it.
     *
     * @param list<array<string, mixed>> $more
     * @return list<array{path: string, module: string, file: string, template: string, slots: list<string>, sources: list<string>, named?: true, problem?: string, blocks?: bool}>
     */
    private function routes(array $more = [], bool $signedIn = false): array
    {
        $all = [
            self::route('/editor', 'pages/editor.html.twig'),
            self::route('/news/{slug}', 'pages/article.html.twig'),
            self::route('/news/archive', 'pages/archive.html.twig'),
            ['requirements' => ['year' => '\d{4}']] + self::route('/archive/{year}', 'pages/year.html.twig'),
            self::route('/news/{slug}/delete', 'pages/gone.html.twig'),
            ['produces' => ['application/json']] + self::route('/news.json', 'pages/none.html.twig'),
            self::route('/api/status', 'pages/none.html.twig'),
            ['methods' => ['POST']] + self::route('/news/save/{what}', 'pages/none.html.twig'),
            ['exposure' => 'hug'] + self::route('/feed', 'pages/none.html.twig'),
            ['accessType' => 'protected'] + self::route('/desk', 'pages/desk.html.twig'),
            ...$more,
        ];
        $discovery = $this->createStub(AttributeDiscovery::class);
        $discovery->method('getEnrichedRoutes')->willReturn($all);
        $listed = PageRoutes::of($discovery, null, $signedIn, NamedPages::of($this->root));

        return array_map(static function (array $listed) use ($all): array {
            $route = isset($listed['problem']) ? [] : (NamedPages::answering(NamedPages::pathOf($listed['path']), $all)[0] ?? array_values(array_filter($all, static fn (array $r): bool => $r['path'] === $listed['path']))[0]);

            $listed['module'] = isset($listed['problem']) ? '' : 'News';
            $listed['template'] = is_string($route['template'] ?? null) ? $route['template'] : '';
            $listed['file'] = is_string($route['path'] ?? null) ? $route['path'] : '';

            return $listed;
        }, $listed);
    }

    /**
     * @param list<string> $files
     * @param list<array<string, mixed>> $more
     * @return list<VerificationTarget>
     */
    private function targets(array $files, string $scope = VerificationPlan::SCOPE_STANDARD, array $more = []): array
    {
        $routes = $this->routes($more);
        $kind = static fn (string $file): string => match (pathinfo($file, PATHINFO_EXTENSION)) {
            'twig' => ChangedFile::KIND_TEMPLATE,
            'css' => ChangedFile::KIND_STYLESHEET,
            default => ChangedFile::KIND_NON_PHP,
        };

        return PageCheckTargets::of(array_map(static fn (string $file): ChangedFile => new ChangedFile($file, $kind($file)), $files), $scope, $routes, new PageUsers($this->root, $routes));
    }

    /**
     * @param list<string> $files
     * @param list<array<string, mixed>> $more
     * @return list<string>
     */
    private function opened(array $files, array $more = []): array
    {
        return array_map(self::pathOf(...), array_values(array_filter($this->targets($files, more: $more), PageCheckTargets::isOpened(...))));
    }

    /**
     * @param list<string> $files
     * @return list<VerificationTarget>
     */
    private function unopened(array $files, string $scope = VerificationPlan::SCOPE_STANDARD): array
    {
        return array_values(array_filter($this->targets($files, $scope), static fn (VerificationTarget $t): bool => !PageCheckTargets::isOpened($t)));
    }

    private static function pathOf(VerificationTarget $target): string
    {
        $path = $target->commandInput['path'] ?? null;

        return is_string($path) ? $path : self::fail('a page target names its path');
    }

    /**
     * @param list<string> $findings
     * @param list<string> $stylesheets
     */
    private function seen(string $path, int $status, array $findings, bool $html = true, ?string $landed = null, ?int $firstStatus = null, array $stylesheets = [], ?string $signIn = null): void
    {
        $view = ['status' => $status, 'html' => $html, 'findings' => $findings, 'stylesheets' => $stylesheets] + ($signIn !== null ? ['signIn' => $signIn] : []) + ($landed !== null ? ['landed' => $landed] : []) + ($firstStatus !== null ? ['firstStatus' => $firstStatus] : []);
        file_put_contents($this->root . '/var/run/verify-e2e/run-1/pages/' . PageCheckResult::fileName($path), json_encode(['path' => $path, 'origin' => 'http://localhost:9502', 'openedAt' => microtime(true), 'modes' => ['light' => $view, 'dark' => $view]], JSON_THROW_ON_ERROR));
    }

    /** @param list<string> $triggers */
    private function check(string $path, array $triggers, bool $named): VerificationResult
    {
        return (new PageCheckResult($this->root, 'run-1'))->check(new VerificationTarget(VerificationTarget::TYPE_PAGE, "page:{$path}", 'test', $triggers, commandInput: ['path' => $path, 'declared_in' => ''] + ($named ? ['named' => true] : [])));
    }
}
