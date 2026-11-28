<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\Tests\Integration\Schema;

use OCA\AIquila\Tests\Integration\IntegrationTestCase;
use OCP\App\IAppManager;
use OCP\AppFramework\Db\Entity;
use OCP\AppFramework\Db\QBMapper;
use OCP\IConfig;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Every entity field must map to a column of its mapper's table, with a type
 * that round-trips, and every column must have a field. A mapper mock never
 * notices a renamed or missing column; this does.
 */
final class EntitySchemaTest extends IntegrationTestCase {
    /** Doctrine column types each entity field type may be stored in. */
    private const COMPATIBLE = [
        'integer' => ['integer', 'bigint', 'smallint'],
        'int' => ['integer', 'bigint', 'smallint'],
        'string' => ['string', 'text', 'ascii_string'],
        'boolean' => ['boolean', 'smallint'],
        'bool' => ['boolean', 'smallint'],
        'float' => ['float', 'decimal'],
        'json' => ['json', 'text'],
        'blob' => ['blob', 'binary'],
    ];

    /** @return array<string, array{class-string<QBMapper>, class-string<Entity>}> */
    public static function mappers(): array {
        $dir = Server::get(IAppManager::class)->getAppPath('aiquila') . '/lib/Db';
        $out = [];
        foreach (glob($dir . '/*Mapper.php') ?: [] as $file) {
            $name = basename($file, 'Mapper.php');
            $mapper = 'OCA\\AIquila\\Db\\' . $name . 'Mapper';
            $entity = 'OCA\\AIquila\\Db\\' . $name;
            if (!class_exists($entity) || (new \ReflectionClass($mapper))->isAbstract()) {
                continue;
            }
            $out[$name] = [$mapper, $entity];
        }
        return $out;
    }

    public function testEveryMapperIsCovered(): void {
        $this->assertGreaterThanOrEqual(15, count(self::mappers()));
    }

    /**
     * @param class-string<QBMapper> $mapperClass
     * @param class-string<Entity> $entityClass
     */
    #[DataProvider('mappers')]
    public function testFieldsMatchColumns(string $mapperClass, string $entityClass): void {
        $mapper = Server::get($mapperClass);
        $prefix = Server::get(IConfig::class)->getSystemValueString('dbtableprefix', 'oc_');
        $table = $this->db->createSchema()->getTable($prefix . $mapper->getTableName());

        $columns = [];
        foreach ($table->getColumns() as $column) {
            $columns[strtolower($column->getName())] = $column;
        }

        $entity = new $entityClass();
        $mapped = [];
        foreach ($entity->getFieldTypes() as $field => $type) {
            $name = strtolower($entity->propertyToColumn($field));
            $mapped[$name] = true;
            $this->assertArrayHasKey($name, $columns, "$entityClass::\$$field has no column $name in {$table->getName()}");

            $columnType = \Doctrine\DBAL\Types\Type::lookupName($columns[$name]->getType());
            $allowed = self::COMPATIBLE[$type] ?? null;
            $this->assertNotNull($allowed, "$entityClass::\$$field has an unknown field type $type");
            $this->assertContains($columnType, $allowed, "$entityClass::\$$field ($type) is stored in a $columnType column");
        }

        $this->assertSame([], array_values(array_diff(array_keys($columns), array_keys($mapped))), "columns of {$table->getName()} without an entity field");
    }
}
