<?php

declare(strict_types=1);

namespace {{moduleNs}}\Application\Service;

use {{moduleNs}}\Application\Db\MySQL\Model\{{resourceClass}};
use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Tenant\TenantContextAccess;
use Semitexa\Core\Tenant\TenantContextStoreInterface;
use Semitexa\Orm\Domain\Enum\ResourceChangeOperation;
use Semitexa\Orm\OrmManager;
use Semitexa\Orm\Query\Direction;

/**
 * The signed-in account's {{itemsLabel}}. add() is the one place one is
 * added: the form's button ({{formClass}}) and the tool ({{toolClass}}) both
 * call it, so a click and an agent create the same row, owned by whoever is
 * signed in. Nobody signed in: the owner scope refuses before any SQL runs.
 */
#[AsService]
final class {{itemsClass}}
{
    public const MAX_TITLE = 200;

    #[InjectAsReadonly]
    protected OrmManager $orm;

    #[InjectAsReadonly]
    protected TenantContextStoreInterface $tenantContextStore;

    /** @throws \InvalidArgumentException on a blank title or one over MAX_TITLE characters */
    public function add(string $title): {{resourceClass}}
    {
        $title = trim($title);
        if ($title === '' || mb_strlen($title) > self::MAX_TITLE) {
            throw new \InvalidArgumentException(sprintf('A title is 1 to %d characters.', self::MAX_TITLE));
        }

        $written = $this->orm->getAggregateWriteEngine()->write(
            ResourceChangeOperation::Insert,
            new {{resourceClass}}(
                id: self::uuid(),
                tenantId: null,
                ownerId: '',
                title: $title,
                createdAt: new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
            ),
            $this->tenant(),
        );
        $written instanceof {{resourceClass}} || throw new \LogicException('The write engine returned another model.');

        return $written;
    }

    /** @return list<string> the titles, newest first */
    public function titles(): array
    {
        $titles = [];
        $rows = $this->orm->query({{resourceClass}}::class)
            ->forTenant($this->tenant())
            ->orderBy({{resourceClass}}::column('createdAt'), Direction::Desc)
            ->fetchAll();
        foreach ($rows as $row) {
            if ($row instanceof {{resourceClass}}) {
                $titles[] = $row->title;
            }
        }

        return $titles;
    }

    private function tenant(): string
    {
        return TenantContextAccess::tenantIdOrDefault($this->tenantContextStore->tryGet());
    }

    private static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
