<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Service\Toolbar;

use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Attribute\SatisfiesServiceContract;
use Semitexa\Core\Discovery\AttributeDiscovery;
use Semitexa\Core\Environment;
use Semitexa\Core\Http\CrossSiteRead;
use Semitexa\Core\Lifecycle\CurrentRequestStore;
use Semitexa\Core\Server\ShadowHosts;
use Semitexa\Dev\Application\Service\Explorer\RouteCatalog;
use Semitexa\Dev\Application\Service\Trace\ObservatoryMode;
use Semitexa\Dev\Application\Service\Trace\ObservatoryPanelGate;
use Semitexa\Dev\Application\Service\Trace\TraceContext;
use Semitexa\Ssr\Domain\Contract\PageDocumentContributorInterface;

/**
 * The dev toolbar at the bottom of every page, Symfony-style.
 *
 * Only a placeholder and a script tag go into the page. The placeholder
 * carries what is known while the page is still rendering and is the same on
 * every load — which route answered — as data attributes. The Observatory
 * process id changes per request, so it travels in a `Server-Timing` header
 * ({@see ExposeProcessIdListener}) and the page body stays deterministic; the
 * script asks `/__toolbar/process/{id}` for the rest (status, time, queries)
 * once the response has gone and the journal holds its end line. So the page pays a
 * few hundred bytes, and nothing inline for a CSP to refuse.
 *
 * Dev only: APP_ENV=dev, not the production monitor mode, and only to a
 * request the Observatory gate lets in (this machine). Off with
 * SEMITEXA_DEV_TOOLBAR=0, and never on a shadow host: its placeholder names
 * the payload, the handler and the module behind the page.
 */
#[AsService]
#[SatisfiesServiceContract(of: PageDocumentContributorInterface::class)]
final class DevToolbarContributor implements PageDocumentContributorInterface
{
    #[InjectAsReadonly]
    protected AttributeDiscovery $discovery;

    #[InjectAsReadonly]
    protected ObservatoryPanelGate $gate;

    public function bodyEnd(): string
    {
        if (!self::enabled() || ShadowHosts::current() !== null) {
            return '';
        }
        $request = CurrentRequestStore::get();
        // The placeholder names the payload and handler classes behind the
        // page; another machine on the network got them on every page, and a
        // page on another site can read it when CORS_ALLOW_ORIGIN lets it.
        if ($request === null || !$this->gate->allows() || CrossSiteRead::isCrossSiteRead($request)) {
            return '';
        }

        $path = $request->getPath();
        if (str_starts_with($path, '/__')) {
            return '';
        }
        $method = strtoupper($request->getMethod());

        $attributes = [
            'data-method' => $method,
            'data-path' => $path,
            'data-traced' => TraceContext::current() !== null ? '1' : '0',
        ];

        $raw = $this->discovery->findRoute($path, $method);
        $entry = is_array($raw) ? (RouteCatalog::fromRoutes([$raw])[0] ?? null) : null;
        if ($entry !== null) {
            $attributes += [
                'data-route-id' => $entry->id,
                'data-route' => $entry->path,
                'data-name' => $entry->name ?? '',
                'data-module' => $entry->module,
                'data-payload' => $entry->payload,
                'data-handler' => $entry->handler ?? '',
                'data-kind' => $entry->kind->value,
                'data-access' => $entry->access,
            ];
        }

        $html = '<div id="semitexa-devbar" hidden';
        foreach ($attributes as $name => $value) {
            $html .= ' ' . $name . '="' . htmlspecialchars($value, ENT_QUOTES) . '"';
        }

        return $html . '></div><script src="/__toolbar/asset/toolbar.js" defer></script>';
    }

    public static function enabled(): bool
    {
        return ObservatoryMode::resolve() === ObservatoryMode::DEV
            && Environment::getEnvValue('SEMITEXA_DEV_TOOLBAR') !== '0';
    }
}
