<?php

declare(strict_types=1);

namespace {{moduleNs}}\Application\Service;

use Semitexa\Core\Tool\AsApp;
use Semitexa\Core\Tool\ToolAudience;

/**
 * The {{appTitle}} app: a window the shell opens on {{entry}}, offered from
 * the launcher and to the assistant. It is for the site's members as well as
 * its staff, and each person sees only their own {{itemsLabel}}.
 */
#[AsApp(
    name: '{{appClass}}',
    title: {{appTitlePhp}},
    entry: '{{entry}}',
    icon: {{iconPhp}},
    summary: {{appSummary}},
    useWhen: {{appUseWhen}},
    audience: ToolAudience::Members,
)]
final class {{appClass}}App
{
}
