<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\Tests\Integration\Schema;

use OC\DB\Connection;
use OC\DB\SchemaWrapper;
use OC\Migration\NullOutput;
use OCA\AIquila\Tests\Integration\IntegrationTestCase;
use OCP\App\IAppManager;
use OCP\Migration\IMigrationStep;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The migrations that built this database are the installed app's. In CI the
 * stack is installed fresh, so they ran from an empty database; locally they
 * ran however the stack was upgraded.
 */
final class MigrationsTest extends IntegrationTestCase {
    /** @return array<string, string> version => class */
    private static function migrations(): array {
        $dir = Server::get(IAppManager::class)->getAppPath('aiquila') . '/lib/Migration';
        $out = [];
        foreach (glob($dir . '/Version*.php') ?: [] as $file) {
            $class = basename($file, '.php');
            $out[substr($class, strlen('Version'))] = 'OCA\\AIquila\\Migration\\' . $class;
        }
        ksort($out);
        return $out;
    }

    /** @return array<string, array{string}> */
    public static function migrationClasses(): array {
        $out = [];
        foreach (self::migrations() as $version => $class) {
            $out[$version] = [$class];
        }
        return $out;
    }

    public function testEveryMigrationHasRun(): void {
        $qb = $this->db->getQueryBuilder();
        $result = $qb->select('version')
            ->from('migrations')
            ->where($qb->expr()->eq('app', $qb->createNamedParameter('aiquila')))
            ->executeQuery();
        $ran = $result->fetchAll(\PDO::FETCH_COLUMN);
        $result->closeCursor();

        $available = array_keys(self::migrations());
        $this->assertNotEmpty($available);
        $this->assertSame([], array_values(array_diff($available, $ran)), 'migrations that never ran');
    }

    /**
     * Running a migration's schema step again against the migrated database
     * must change nothing: each one guards on what already exists. Without
     * that, `occ migrations:execute` or an upgrade retried after a partial
     * failure breaks the install.
     *
     * @param class-string<IMigrationStep> $class
     */
    #[DataProvider('migrationClasses')]
    public function testSchemaStepIsIdempotent(string $class): void {
        $connection = Server::get(Connection::class);
        $schema = new SchemaWrapper($connection);
        $step = Server::get($class);

        $result = $step->changeSchema(new NullOutput(), static fn () => $schema, []);
        if ($result === null) {
            $this->addToAssertionCount(1);
            return;
        }

        $sql = (string)$connection->migrateToSchema($result->getWrappedSchema(), true);
        $this->assertSame('', trim($sql), "$class would change the migrated schema:\n$sql");
    }
}
