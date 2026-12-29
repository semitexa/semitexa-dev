<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Service\Generation\Builder;

use Semitexa\Dev\Application\Service\Generation\Contract\NameInflectorInterface;
use Semitexa\Dev\Application\Service\Generation\Contract\TemplateResolverInterface;
use Semitexa\Dev\Application\Service\Generation\Data\FileType;
use Semitexa\Dev\Application\Service\Generation\Data\GenerationPlan;
use Semitexa\Dev\Application\Service\Generation\Data\PlannedFile;
use Semitexa\Dev\Application\Service\Generation\Support\GenerationInput;
use Semitexa\Dev\Application\Service\Generation\Support\ModuleNamespace;
use Semitexa\Dev\Application\Service\Generation\Support\TemplateRenderer;

/**
 * make:os-app — an app of the OS console that is safe for strangers by
 * construction: owner-scoped data, a member audience, a window built from
 * platform-ui (a form and a live grid, no fetch of its own), and one action
 * behind both the form's button and a tool. It ships with the two-account
 * isolation test and a page check, so the safe shape is what is copied.
 */
final class OsAppPlanBuilder
{
    /** MySQL's identifier limit: the table and its index name must fit. */
    private const MAX_IDENTIFIER = 64;

    /** core's AsLimitKey::isValidKey() takes keys up to this many bytes (checked here, so semitexa/dev keeps its core floor). */
    private const MAX_LIMIT_KEY = 100;

    public function __construct(
        private readonly NameInflectorInterface $inflector,
        private readonly TemplateResolverInterface $templateResolver,
        private readonly TemplateRenderer $renderer,
    ) {}

    /**
     * @param array{module: string, name: string, item?: ?string, title?: ?string, icon?: ?string, noTest?: bool, dryRun: bool} $params
     */
    public function build(array $params): GenerationPlan
    {
        $module = GenerationInput::valid(GenerationInput::IDENTIFIER, $this->inflector->toStudly($params['module']), 'The module');
        $moduleNs = ModuleNamespace::of($module);
        $app = GenerationInput::valid(GenerationInput::IDENTIFIER, $this->inflector->toStudly($params['name']), 'The app name');
        if (in_array(strtolower($app), ['as', 'partof'], true)) {
            throw new \InvalidArgumentException("The app cannot be named {$app}: its class would be {$app}App, as the attribute of Semitexa\\Core\\Tool that the app's own files carry. Choose another --name.");
        }
        $item = GenerationInput::valid(GenerationInput::IDENTIFIER, $this->inflector->toStudly($params['item'] ?? 'Item'), 'The item name');
        $slug = $this->inflector->toKebab($app);
        $itemKebab = $this->inflector->toKebab($item);
        $itemLabel = str_replace('-', ' ', $itemKebab);
        $itemsLabel = $itemLabel . 's';
        $appTitle = trim((string) ($params['title'] ?? '')) !== '' ? trim((string) $params['title']) : ucfirst(str_replace('-', ' ', $slug));
        if (!mb_check_encoding($appTitle, 'UTF-8')) {
            throw new \InvalidArgumentException('--title is not valid UTF-8.');
        }
        $table = str_replace('-', '_', $slug . '_' . $itemKebab) . 's';
        $indexName = 'idx_' . $table . '_owner';
        if (strlen($indexName) > self::MAX_IDENTIFIER) {
            throw new \InvalidArgumentException(sprintf('The table name %s is too long for its index (%d characters at most): choose a shorter app or item name.', $table, self::MAX_IDENTIFIER - 10));
        }
        $itemsClass = $app . $item . 's';
        $formClass = 'Add' . $app . $item . 'Form';
        $toolClass = 'Add' . $app . $item . 'Tool';
        $formPartial = 'add-' . $slug . '-' . $itemKebab . '-form';
        $feedPath = '/os/app/' . $slug . '/' . $itemKebab . 's';
        $entry = '/os/app/' . $slug;
        $moduleKebab = $this->inflector->toKebab($module);
        $limitKey = $moduleKebab . '.' . $slug . '.' . str_replace('-', '_', $itemKebab) . 's.created';
        if (strlen($limitKey) > self::MAX_LIMIT_KEY) {
            throw new \InvalidArgumentException(sprintf('The limit key %s is too long (%d bytes at most): choose a shorter module, app or item name.', $limitKey, self::MAX_LIMIT_KEY));
        }
        $icon = trim((string) ($params['icon'] ?? '')) !== '' ? trim((string) $params['icon']) : 'box';

        $vars = [
            'module' => $module,
            'moduleNs' => $moduleNs,
            'appClass' => $app,
            'appTitle' => self::commentSafe($appTitle), // only ever inside a comment
            'appTitlePhp' => GenerationInput::phpString($appTitle),
            'appTitleTwig' => GenerationInput::twigString($appTitle),
            'testNameJs' => (string) json_encode(sprintf('%s: %s %s added with the form appears in the grid', $appTitle, self::article($itemLabel), $itemLabel), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'iconPhp' => GenerationInput::phpString($icon),
            'appSummary' => GenerationInput::phpString(sprintf('Open %s: your %s, and a form to add one.', $appTitle, $itemsLabel)),
            'appUseWhen' => GenerationInput::phpString(sprintf('The person wants to open %s or see their %s.', $appTitle, $itemsLabel)),
            'slug' => $slug,
            'entry' => $entry,
            'itemLabel' => $itemLabel,
            'itemsLabel' => $itemsLabel,
            'itemsSnake' => str_replace('-', '_', $itemKebab) . 's',
            'resourceClass' => $app . $item . 'Resource',
            'itemsClass' => $itemsClass,
            'formClass' => $formClass,
            'formTitle' => GenerationInput::twigString('Add ' . self::article($itemLabel) . ' ' . $itemLabel),
            'formPartial' => $formPartial,
            'toolClass' => $toolClass,
            'toolName' => $slug . '-add-' . $itemKebab,
            'toolTitle' => GenerationInput::phpString(sprintf('Add %s %s to %s', self::article($itemLabel), $itemLabel, $appTitle)),
            'toolSummary' => GenerationInput::phpString(sprintf('Add %s %s to the person\'s %s.', self::article($itemLabel), $itemLabel, $appTitle)),
            'toolUseWhen' => GenerationInput::phpString(sprintf('The person wants to add %s %s to %s. Put it in `title`.', self::article($itemLabel), $itemLabel, $appTitle)),
            'toolAvoidWhen' => GenerationInput::phpString(sprintf('The person wants to see their %s: open the %s app instead.', $itemsLabel, $appTitle)),
            'actionName' => $moduleKebab . '.' . $slug . '.add-' . $itemKebab,
            'limitKey' => $limitKey,
            'limitSummary' => GenerationInput::phpString(sprintf('%s an account adds in %s.', ucfirst($itemsLabel), $appTitle)),
            'table' => $table,
            'indexName' => $indexName,
            'feedPath' => $feedPath,
            'feedName' => $moduleKebab . '.' . $slug . '.' . $itemKebab . 's',
            'urlState' => substr(str_replace('-', '', $slug), 0, 8),
            'emptyMessage' => GenerationInput::twigString(sprintf('No %s yet. Add one above.', $itemsLabel)),
            'testNamespace' => "App\\Tests\\Modules\\{$module}\\Unit",
        ];

        $src = "src/modules/{$module}/src/Application";
        $php = fn (string $template, string $path): PlannedFile => new PlannedFile($path, $this->render($template, $vars, true), FileType::PhpClass);
        $files = [
            $php('os-app-resource.php.tpl', "{$src}/Db/MySQL/Model/{$app}{$item}Resource.php"),
            $php('os-app-service.php.tpl', "{$src}/Service/{$itemsClass}.php"),
            $php('os-app-form.php.tpl', "{$src}/Ui/Form/{$formClass}.php"),
            $php('os-app-tool.php.tpl', "{$src}/Service/{$toolClass}.php"),
            $php('os-app-app.php.tpl', "{$src}/Service/{$app}App.php"),
            $php('os-app-payload.php.tpl', "{$src}/Payload/Request/{$app}AppPayload.php"),
            $php('os-app-feed.php.tpl', "{$src}/Payload/Request/{$itemsClass}Feed.php"),
            $php('os-app-handler.php.tpl', "{$src}/Handler/PayloadHandler/{$app}AppHandler.php"),
            $php('os-app-response.php.tpl', "{$src}/Resource/Response/{$app}AppResponse.php"),
            new PlannedFile("{$src}/View/templates/pages/{$slug}-app.html.twig", $this->render('os-app-page.html.twig.tpl', $vars), FileType::TwigTemplate),
            new PlannedFile("{$src}/View/templates/partials/{$formPartial}.html.twig", $this->render('os-app-form-partial.html.twig.tpl', $vars), FileType::TwigTemplate),
        ];
        if (!($params['noTest'] ?? false)) {
            $files[] = $php('os-app-isolation-test.php.tpl', "src/modules/{$module}/tests/Unit/{$app}IsolationTest.php");
            $files[] = new PlannedFile("src/modules/{$module}/tests/E2E/{$slug}-app.spec.ts", $this->render('os-app-e2e.spec.ts.tpl', $vars), FileType::TsFile);
        }

        return new GenerationPlan(command: 'make:os-app', files: $files, dryRun: $params['dryRun']);
    }

    /**
     * Free text placed in a PHP, Twig or JS comment: no line break and no
     * sequence that would end or open a comment early.
     */
    private static function commentSafe(string $text): string
    {
        $text = (string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $text);

        return trim((string) preg_replace('/\s+/u', ' ', str_replace(['*/', '/*', '#}', '{#'], ' ', $text)));
    }

    private static function article(string $noun): string
    {
        return preg_match('/\A[aeiou]/i', $noun) === 1 ? 'an' : 'a';
    }

    /** @param array<string, string> $vars */
    private function render(string $template, array $vars, bool $php = false): string
    {
        return $this->renderer->render($this->templateResolver->resolve($template), $vars, $php ? 'make:os-app' : null);
    }
}
