<?php

declare(strict_types=1);

namespace {{moduleNs}}\Application\Ui\Form;

use {{moduleNs}}\Application\Service\{{appClass}}App;
use {{moduleNs}}\Application\Service\{{itemsClass}};
use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\ExecutionScoped;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Tool\PartOfApp;
use Semitexa\PlatformUi\Application\Service\Field\UiFieldSet;
use Semitexa\PlatformUi\Application\Service\Submit\UiFormFieldsInterface;
use Semitexa\PlatformUi\Application\Service\Submit\UiFormSubmitActionInterface;
use Semitexa\PlatformUi\Attribute\AsFormSubmitAction;
use Semitexa\PlatformUi\Domain\Model\Event\UiFormSubmitActionContext;
use Semitexa\PlatformUi\Domain\Model\Event\UiFormSubmitActionResult;
use Semitexa\PlatformUi\Domain\Model\Field\Field;

/**
 * The button behind "Add" in the {{appTitle}} window. Its fields are declared
 * here once: the partial renders them, the server checks their rules before
 * handle() runs, and handle() hands the title to {{itemsClass}}::add(), the
 * same call {{toolClass}} makes.
 *
 * #[PartOfApp]: a form comes by platform-ui's address, not the app's, so this is
 * what stops an open window from writing once the site has turned the app off.
 */
#[AsService]
#[ExecutionScoped]
#[AsFormSubmitAction(self::NAME)]
#[PartOfApp({{appClass}}App::class)]
final class {{formClass}} implements UiFormSubmitActionInterface, UiFormFieldsInterface
{
    public const NAME = '{{actionName}}';

    #[InjectAsReadonly]
    protected {{itemsClass}} $items;

    public function name(): string
    {
        return self::NAME;
    }

    public function fields(): array
    {
        return [
            Field::text('title')->required()->rule(['maxLength', {{itemsClass}}::MAX_TITLE]),
        ];
    }

    public function handle(UiFormSubmitActionContext $context): UiFormSubmitActionResult
    {
        $title = (new UiFieldSet($this->fields()))->cast($context->values)['title'] ?? '';
        try {
            $this->items->add(is_string($title) ? $title : '');
        } catch (\InvalidArgumentException $e) {
            return UiFormSubmitActionResult::rejected('Not added.')->withFieldErrors(['title' => $e->getMessage()]);
        } catch (\DomainException $e) {
            // The product's limits refused it: their reason, for the person.
            return UiFormSubmitActionResult::rejected($e->getMessage());
        }

        return UiFormSubmitActionResult::accepted('Added.')->resettingForm();
    }
}
