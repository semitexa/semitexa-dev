<?php

declare(strict_types=1);

namespace {{moduleNs}}\Application\Payload\Request;

use {{moduleNs}}\Application\Db\MySQL\Model\{{resourceClass}};
use Semitexa\Crud\Application\Payload\Request\CollectionFeed;
use Semitexa\Crud\Attribute\AsCollectionFeed;
use Semitexa\Os\Domain\Contract\OsContentSurfaceInterface;
use Semitexa\Os\Domain\Contract\OsMemberSurfaceInterface;
use Semitexa\PlatformUi\Domain\Model\Field\Field;

/**
 * The rows of the {{appTitle}} grid: the signed-in person's {{itemsLabel}}
 * and no one else's, since {{resourceClass}} is #[OwnerScoped]. The grid
 * refreshes live when one is added.
 */
#[AsCollectionFeed(
    path: '{{feedPath}}',
    name: '{{feedName}}',
    model: {{resourceClass}}::class,
    defaultPerPage: 25,
    perPageOptions: [25, 50],
    defaultSort: '-createdAt',
)]
final class {{itemsClass}}Feed extends CollectionFeed implements OsContentSurfaceInterface, OsMemberSurfaceInterface
{
    public function fields(): array
    {
        return [
            Field::id()->hideOnList(),
            Field::text('title')->searchable()->sortable(),
            Field::datetime('createdAt')->label('Added')->sortable(),
        ];
    }
}
