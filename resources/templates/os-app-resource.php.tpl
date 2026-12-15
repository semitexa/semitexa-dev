<?php

declare(strict_types=1);

namespace {{moduleNs}}\Application\Db\MySQL\Model;

use Semitexa\Orm\Adapter\MySqlType;
use Semitexa\Orm\Attribute\Column;
use Semitexa\Orm\Attribute\FromTable;
use Semitexa\Orm\Attribute\Index;
use Semitexa\Orm\Attribute\OwnerScoped;
use Semitexa\Orm\Attribute\PrimaryKey;
use Semitexa\Orm\Attribute\TenantScoped;
use Semitexa\Orm\Metadata\HasColumnReferences;

/**
 * One {{itemLabel}} of the {{appTitle}} app. It belongs to the site
 * (#[TenantScoped]) and, inside it, to one account (#[OwnerScoped]): every
 * read is filtered on the signed-in account and every write is stamped with
 * it, so one person never sees another's. Remove #[OwnerScoped] and
 * {{appClass}}IsolationTest fails.
 */
#[FromTable(name: '{{table}}')]
#[TenantScoped(strategy: 'same_storage', column: 'tenant_id')]
#[OwnerScoped(column: 'owner_id')]
#[Index(columns: ['tenant_id', 'owner_id', 'created_at'], name: '{{indexName}}')]
final readonly class {{resourceClass}}
{
    use HasColumnReferences;

    public function __construct(
        #[PrimaryKey(strategy: 'manual')]
        #[Column(type: MySqlType::Varchar, length: 36)]
        public string $id,

        #[Column(name: 'tenant_id', type: MySqlType::Varchar, length: 64, nullable: true)]
        public ?string $tenantId,

        /** Stamped with the signed-in account by the owner scope, whatever is given. */
        #[Column(name: 'owner_id', type: MySqlType::Varchar, length: 64)]
        public string $ownerId,

        #[Column(type: MySqlType::Varchar, length: 200)]
        public string $title,

        #[Column(name: 'created_at', type: MySqlType::Datetime)]
        public \DateTimeImmutable $createdAt,
    ) {}
}
