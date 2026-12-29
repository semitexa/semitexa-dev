<?php

declare(strict_types=1);

namespace {{testNamespace}};

use {{moduleNs}}\Application\Service\{{appClass}}App;
use {{moduleNs}}\Application\Service\{{itemsClass}};
use {{moduleNs}}\Application\Service\{{toolClass}};
use {{moduleNs}}\Application\Ui\Form\{{formClass}};
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Limit\AllowEverythingLimits;
use Semitexa\Core\Limit\LimitDecision;
use Semitexa\Core\Limit\LimitRequest;
use Semitexa\Core\Limit\LimitsInterface;
use Semitexa\Core\Tenant\DefaultTenantContextStore;
use Semitexa\Core\Tool\AppAccessInterface;
use Semitexa\Core\Tool\AppCatalog;
use Semitexa\Core\Tool\AppSiteState;
use Semitexa\Core\Tool\ToolCall;
use Semitexa\Orm\Domain\Model\ConnectionConfig;
use Semitexa\Orm\OrmManager;
use Semitexa\PlatformUi\Application\Service\Access\UiAppAccess;
use Semitexa\PlatformUi\Domain\Model\Event\UiFormSubmitActionContext;
use Semitexa\PlatformUi\Domain\Model\Event\UiFormSubmitResult;
use Semitexa\Platform\User\Application\Service\AccountUsage;
use Semitexa\Platform\User\Application\Service\CurrentAppAccess;
use Semitexa\Platform\User\Application\Service\RequestSite;
use Semitexa\Testing\Traits\ActsAsAccount;
use Semitexa\Testing\Traits\BuildsContainerManagedObjects;

/**
 * Two accounts of one site: each reads only its own {{itemsLabel}}, and the
 * form's button and the tool create the same row, owned by the caller.
 * Remove #[OwnerScoped] from the resource and this test fails.
 */
final class {{appClass}}IsolationTest extends TestCase
{
    use ActsAsAccount;
    use BuildsContainerManagedObjects;

    private OrmManager $orm;

    private {{itemsClass}} $items;

    protected function setUp(): void
    {
        $this->orm = new OrmManager(config: new ConnectionConfig(driver: 'sqlite', sqliteMemory: true));
        $this->orm->getAdapter()->execute(
            'CREATE TABLE {{table}} (id TEXT PRIMARY KEY, tenant_id TEXT, owner_id TEXT NOT NULL, title TEXT NOT NULL, created_at TEXT NOT NULL)',
        );
        $this->items = $this->items(new AllowEverythingLimits());
    }

    private function items(LimitsInterface $limits): {{itemsClass}}
    {
        return self::createWithDependencies({{itemsClass}}::class, [
            'orm' => $this->orm,
            'tenantContextStore' => new DefaultTenantContextStore(),
            'limits' => $limits,
            'usage' => self::createWithDependencies(AccountUsage::class, ['orm' => $this->orm]),
        ]);
    }

    #[Test]
    public function one_account_never_reads_another_s_{{itemsSnake}}(): void
    {
        $this->asAccount('anna', fn (): object => $this->items->add('Anna\'s'));
        $this->asAccount('bohdan', fn (): object => $this->items->add('Bohdan\'s'));

        self::assertSame(['Anna\'s'], $this->asAccount('anna', fn (): array => $this->items->titles()));
        self::assertSame(['Bohdan\'s'], $this->asAccount('bohdan', fn (): array => $this->items->titles()));
        self::assertSame([], $this->asAccount('carol', fn (): array => $this->items->titles()));
    }

    #[Test]
    public function the_button_and_the_tool_add_the_same_row_for_the_caller(): void
    {
        $form = self::createWithDependencies({{formClass}}::class, ['items' => $this->items]);
        $tool = self::createWithDependencies({{toolClass}}::class, ['items' => $this->items]);

        $clicked = $this->asAccount('anna', fn () => $form->handle(new UiFormSubmitActionContext(
            'uci_form_test_0001',
            {{formClass}}::NAME,
            'ui_evt_x',
            ['title' => 'By the button'],
            [],
            UiFormSubmitResult::fromFieldResults([]),
        )));
        $called = $this->asAccount('anna', fn () => $tool->call(['title' => 'By the tool'], new ToolCall('web')));

        self::assertTrue($clicked->accepted, $clicked->message);
        self::assertFalse($called->isError, $called->text);
        self::assertEqualsCanonicalizing(['By the button', 'By the tool'], $this->asAccount('anna', fn (): array => $this->items->titles()));
        self::assertSame([], $this->asAccount('bohdan', fn (): array => $this->items->titles()), 'the caller owns both');
    }

    #[Test]
    public function a_blank_title_is_refused_by_both(): void
    {
        $tool = self::createWithDependencies({{toolClass}}::class, ['items' => $this->items]);

        self::assertTrue($this->asAccount('anna', fn () => $tool->call(['title' => '  '], new ToolCall('web')))->isError);
        self::assertSame([], $this->asAccount('anna', fn (): array => $this->items->titles()));
    }

    #[Test]
    public function a_limit_that_refuses_adds_nothing_and_both_say_why(): void
    {
        $refusing = new class implements LimitsInterface {
            public function check(LimitRequest $request): LimitDecision
            {
                return LimitDecision::refuse('You have added all the {{itemsLabel}} your plan allows.');
            }
        };
        $items = $this->items($refusing);
        $form = self::createWithDependencies({{formClass}}::class, ['items' => $items]);
        $tool = self::createWithDependencies({{toolClass}}::class, ['items' => $items]);

        $clicked = $this->asAccount('anna', fn () => $form->handle(new UiFormSubmitActionContext(
            'uci_form_test_0002',
            {{formClass}}::NAME,
            'ui_evt_y',
            ['title' => 'One too many'],
            [],
            UiFormSubmitResult::fromFieldResults([]),
        )));
        $called = $this->asAccount('anna', fn () => $tool->call(['title' => 'One too many'], new ToolCall('web')));

        self::assertFalse($clicked->accepted);
        self::assertStringContainsString('your plan allows', $clicked->message);
        self::assertTrue($called->isError);
        self::assertStringContainsString('your plan allows', $called->text);
        self::assertSame([], $this->asAccount('anna', fn (): array => $this->items->titles()), 'nothing was added');
    }

    /** A window opened before that keeps its form, and the assistant its tools: neither may write any more. */
    #[Test]
    public function when_the_site_turns_the_app_off_the_form_and_the_tool_go_with_it(): void
    {
        $off = new class implements AppAccessInterface {
            public function siteState(string $app, string $tenantId): AppSiteState
            {
                return AppSiteState::Off;
            }

            public function granted(string $app, string $tenantId, string $accountId): bool
            {
                return false;
            }
        };
        $apps = new AppCatalog(classes: [{{appClass}}App::class]);
        CurrentAppAccess::useCatalog($apps);
        UiAppAccess::use(self::createWithDependencies(CurrentAppAccess::class, ['access' => $off, 'site' => new RequestSite()]));
        try {
            self::assertTrue(UiAppAccess::refuses({{formClass}}::class), 'platform-ui asks this before it runs the form');
            self::assertSame('{{appClass}}', $apps->appOf({{formClass}}::class), 'and refuses one of an app it does not know, too');
            self::assertSame('{{appClass}}', $apps->appOf({{toolClass}}::class), 'the console asks the site about the app of a tool');
        } finally {
            UiAppAccess::use(null);
            CurrentAppAccess::useCatalog(null);
        }
    }
}
