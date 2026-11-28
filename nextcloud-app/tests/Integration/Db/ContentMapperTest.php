<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\Tests\Integration\Db;

use OCA\AIquila\Db\Project;
use OCA\AIquila\Db\ProjectMapper;
use OCA\AIquila\Db\ProjectPath;
use OCA\AIquila\Db\ProjectPathMapper;
use OCA\AIquila\Db\ProjectTemplate;
use OCA\AIquila\Db\ProjectTemplateMapper;
use OCA\AIquila\Db\Prompt;
use OCA\AIquila\Db\PromptMapper;
use OCA\AIquila\Db\Sequence;
use OCA\AIquila\Db\SequenceMapper;
use OCA\AIquila\Tests\Integration\IntegrationTestCase;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use PHPUnit\Framework\Attributes\DataProvider;

/** Projects, and the three user-or-instance scoped libraries. */
final class ContentMapperTest extends IntegrationTestCase {
    /** @return array<string, array{class-string<QBMapper>, class-string, string, array<string, mixed>}> */
    public static function scopedLibraries(): array {
        return [
            'prompts' => [PromptMapper::class, Prompt::class, 'title', ['content' => 'c']],
            'project templates' => [ProjectTemplateMapper::class, ProjectTemplate::class, 'title', ['paths' => '[]', 'systemPrompt' => 's']],
            'sequences' => [SequenceMapper::class, Sequence::class, 'slug', ['title' => 't', 'authorId' => 'x']],
        ];
    }

    /**
     * @param class-string<QBMapper> $mapperClass
     * @param array<string, mixed> $extra
     */
    #[DataProvider('scopedLibraries')]
    public function testScopedLibrary(string $mapperClass, string $entityClass, string $sortField, array $extra): void {
        /** @var PromptMapper|ProjectTemplateMapper|SequenceMapper $mapper */
        $mapper = $this->service($mapperClass);
        $make = fn (string $scope, string $key, ?string $user = null) => $this->insert($mapper, $entityClass, [
            'scope' => $scope,
            'userId' => $user ?? $this->user,
            $sortField => $key,
            'createdAt' => 1,
            'updatedAt' => 1,
        ] + $extra + ($sortField === 'title' ? [] : ['title' => $key]));

        $userB = $make('user', 'b');
        $userA = $make('user', 'a');
        $inst = $make('instance', 'zz-' . $this->user, '');

        $this->assertSame([$userA->getId(), $userB->getId()], self::ids($mapper->findAllByUser($this->user)));
        $this->assertSame($userA->getId(), $mapper->findByIdAndUser($userA->getId(), $this->user)->getId());
        $this->assertSame($inst->getId(), $mapper->findInstanceById($inst->getId())->getId());
        $this->assertContains($inst->getId(), self::ids($mapper->findAllInstance()));
        $this->assertNotContains($userA->getId(), self::ids($mapper->findAllInstance()));

        $this->expectException(DoesNotExistException::class);
        $mapper->findInstanceById($userA->getId());
    }

    public function testProjectsAndPaths(): void {
        $projects = $this->service(ProjectMapper::class);
        $paths = $this->service(ProjectPathMapper::class);
        $team = 'team-' . $this->user;
        $make = fn (array $f) => $this->insert($projects, Project::class, $f + [
            'userId' => $this->user, 'title' => 'p', 'description' => 'd', 'systemPrompt' => 's', 'createdAt' => 1, 'updatedAt' => 1,
        ]);
        $old = $make(['updatedAt' => 1]);
        $new = $make(['updatedAt' => 2, 'teamId' => $team]);
        $shared = $make(['userId' => $this->user . '-other', 'teamId' => $team, 'updatedAt' => 3]);

        $this->assertSame($old->getId(), $projects->findByIdAndUser($old->getId(), $this->user)->getId());
        $this->assertSame([$new->getId(), $old->getId()], self::ids($projects->findAllByUser($this->user)));
        $this->assertSame([$new->getId(), $old->getId()], self::ids($projects->findAllAccessible($this->user, [])));
        $this->assertSame([$shared->getId(), $new->getId(), $old->getId()], self::ids($projects->findAllAccessible($this->user, [$team])));
        $this->assertSame($shared->getId(), $projects->findAccessible($shared->getId(), $this->user, [$team])->getId());
        $this->assertEqualsCanonicalizing([$new->getId(), $shared->getId()], self::ids($projects->findAllByTeam($team)));

        $p2 = $this->insert($paths, ProjectPath::class, ['projectId' => $old->getId(), 'path' => '/b', 'pathType' => 'folder', 'createdAt' => 2]);
        $p1 = $this->insert($paths, ProjectPath::class, ['projectId' => $old->getId(), 'path' => '/a', 'createdAt' => 1]);
        $found = $paths->findByProject($old->getId());
        $this->assertSame([$p1->getId(), $p2->getId()], self::ids($found));
        $this->assertSame('file', $found[0]->getPathType());
        $this->assertSame('folder', $found[1]->getPathType());

        $paths->deleteByProject($old->getId());
        $this->assertSame([], $paths->findByProject($old->getId()));

        $this->expectException(DoesNotExistException::class);
        $projects->findAccessible($shared->getId(), $this->user, []);
    }
}
