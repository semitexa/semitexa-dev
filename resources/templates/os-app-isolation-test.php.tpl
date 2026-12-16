<?php

declare(strict_types=1);

namespace {{testNamespace}};

use {{moduleNs}}\Application\Service\{{itemsClass}};
use {{moduleNs}}\Application\Service\{{toolClass}};
use {{moduleNs}}\Application\Ui\Form\{{formClass}};
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Tenant\DefaultTenantContextStore;
use Semitexa\Core\Tool\ToolCall;
use Semitexa\Orm\Domain\Model\ConnectionConfig;
use Semitexa\Orm\OrmManager;
use Semitexa\PlatformUi\Domain\Model\Event\UiFormSubmitActionContext;
use Semitexa\PlatformUi\Domain\Model\Event\UiFormSubmitResult;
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

    private {{itemsClass}} $items;

    protected function setUp(): void
    {
        $orm = new OrmManager(config: new ConnectionConfig(driver: 'sqlite', sqliteMemory: true));
        $orm->getAdapter()->execute(
            'CREATE TABLE {{table}} (id TEXT PRIMARY KEY, tenant_id TEXT, owner_id TEXT NOT NULL, title TEXT NOT NULL, created_at TEXT NOT NULL)',
        );
        $this->items = self::createWithDependencies({{itemsClass}}::class, [
            'orm' => $orm,
            'tenantContextStore' => new DefaultTenantContextStore(),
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
}
