<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\Tests\Integration;

use OCP\AppFramework\Db\Entity;
use OCP\AppFramework\Db\QBMapper;
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\TestCase;

/**
 * Base for tests that run against the dev stack's real database.
 *
 * Each test runs inside a transaction that is rolled back afterwards, so the
 * rows it writes never reach the stack's data. Row owners use a random user
 * id, so global aggregates can be checked as a delta.
 */
abstract class IntegrationTestCase extends TestCase {
    protected IDBConnection $db;
    protected string $user;

    protected function setUp(): void {
        parent::setUp();
        $this->db = Server::get(IDBConnection::class);
        $this->db->beginTransaction();
        $this->user = 'aiq-it-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void {
        if ($this->db->inTransaction()) {
            $this->db->rollBack();
        }
        parent::tearDown();
    }

    /**
     * @template T of object
     * @param class-string<T> $class
     * @return T
     */
    protected function service(string $class): object {
        return Server::get($class);
    }

    /**
     * Builds an entity from field => value pairs and inserts it with the mapper.
     *
     * @template E of Entity
     * @param QBMapper<E> $mapper
     * @param class-string<E> $class
     * @param array<string, mixed> $fields
     * @return E
     */
    protected function insert(QBMapper $mapper, string $class, array $fields): Entity {
        $entity = new $class();
        foreach ($fields as $field => $value) {
            $entity->{'set' . ucfirst($field)}($value);
        }
        return $mapper->insert($entity);
    }

    /**
     * @param list<Entity> $entities
     * @return list<int>
     */
    protected static function ids(array $entities): array {
        return array_map(static fn (Entity $e): int => $e->getId(), $entities);
    }
}
