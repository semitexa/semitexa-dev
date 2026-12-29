<?php

declare(strict_types=1);

namespace {{moduleNs}}\Application\Service;

use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Tool\AsTool;
use Semitexa\Core\Tool\PartOfApp;
use Semitexa\Core\Tool\ToolAudience;
use Semitexa\Core\Tool\ToolCall;
use Semitexa\Core\Tool\ToolConfirmation;
use Semitexa\Core\Tool\ToolInterface;
use Semitexa\Core\Tool\ToolResult;

/**
 * Adds one {{itemLabel}} for whoever calls it: the assistant in the console. It
 * runs {{itemsClass}}::add(), the call behind the form's button, so both
 * create the same row, owned by the caller.
 *
 * Web only, not 'mcp': /mcp admits machine credentials, which bind no account,
 * so the owner scope refuses every call. Never make it work by taking the
 * owner from $call->actorId: everyone on that credential would share one
 * list. An outside agent acting as one member is tk-osbase-mcp-acts-as-member.
 */
#[AsTool(
    name: '{{toolName}}',
    title: {{toolTitle}},
    summary: {{toolSummary}},
    useWhen: {{toolUseWhen}},
    avoidWhen: {{toolAvoidWhen}},
    destructive: false,
    openWorld: false,
    confirmation: ToolConfirmation::Never,
    exposeArguments: ['title'],
    requiredArguments: ['title'],
    argumentHints: ['title' => 'The {{itemLabel}}, as the person said it.'],
    surfaces: ['web'],
    audience: ToolAudience::Members,
)]
#[PartOfApp({{appClass}}App::class)]
final class {{toolClass}} implements ToolInterface
{
    #[InjectAsReadonly]
    protected {{itemsClass}} $items;

    public function call(array $arguments, ToolCall $call): ToolResult
    {
        $title = $arguments['title'] ?? '';
        if (!is_string($title)) {
            return ToolResult::error('The title is text.');
        }
        try {
            $item = $this->items->add($title);
        } catch (\InvalidArgumentException|\DomainException $e) {
            // A bad title, or the product's limits refused it: the message says which, for the person.
            return ToolResult::error($e->getMessage());
        }

        return ToolResult::text(sprintf('Added "%s".', $item->title));
    }
}
