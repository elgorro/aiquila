<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\Tests\Integration\Db;

use OCA\AIquila\Db\Coworker;
use OCA\AIquila\Db\CoworkerMapper;
use OCA\AIquila\Db\CoworkerRun;
use OCA\AIquila\Db\CoworkerRunMapper;
use OCA\AIquila\Tests\Integration\IntegrationTestCase;
use OCP\AppFramework\Db\DoesNotExistException;

final class CoworkerMapperTest extends IntegrationTestCase {
    private CoworkerMapper $coworkers;
    private CoworkerRunMapper $runs;
    private string $team;

    protected function setUp(): void {
        parent::setUp();
        $this->coworkers = $this->service(CoworkerMapper::class);
        $this->runs = $this->service(CoworkerRunMapper::class);
        $this->team = 'team-' . $this->user;
    }

    private function coworker(array $fields = []): Coworker {
        return $this->insert($this->coworkers, Coworker::class, $fields + [
            'userId' => $this->user,
            'title' => 'cw',
            'cronSchedule' => '0 * * * *',
            'inputType' => 'folder',
            'outputType' => 'tags',
            'createdAt' => 1,
            'updatedAt' => 1,
        ]);
    }

    private function coworkerRun(array $fields = []): CoworkerRun {
        return $this->insert($this->runs, CoworkerRun::class, $fields + [
            'coworkerId' => 0,
            'userId' => $this->user,
            'status' => CoworkerRun::STATUS_RUNNING,
            'startedAt' => 1000,
        ]);
    }

    public function testOwnershipLookups(): void {
        $b = $this->coworker(['title' => 'b']);
        $a = $this->coworker(['title' => 'a', 'teamId' => $this->team]);
        $app = $this->coworker(['title' => 'c', 'ownerApp' => 'flow']);
        $teamOnly = $this->coworker(['title' => 'd', 'userId' => $this->user . '-other', 'teamId' => $this->team]);

        $this->assertSame($b->getId(), $this->coworkers->findByIdAndUser($b->getId(), $this->user)->getId());
        $this->assertSame($b->getId(), $this->coworkers->findById($b->getId())->getId());
        $this->assertSame([$a->getId(), $b->getId()], self::ids($this->coworkers->findAllByUser($this->user)));
        $this->assertEqualsCanonicalizing([$b->getId(), $app->getId()], self::ids($this->coworkers->findPersonalByUser($this->user)));
        $this->assertSame($app->getId(), $this->coworkers->findByIdAndApp($app->getId(), 'flow')->getId());
        $this->assertSame([$app->getId()], self::ids($this->coworkers->findAllByApp('flow', $this->user)));
        $this->assertContains($app->getId(), self::ids($this->coworkers->findAllByApp('flow')));
        $this->assertEqualsCanonicalizing([$a->getId(), $teamOnly->getId()], self::ids($this->coworkers->findAllByTeam($this->team)));

        $this->assertSame([$a->getId(), $b->getId()], self::ids($this->coworkers->findAllAccessible($this->user, [])));
        $this->assertSame(
            [$a->getId(), $b->getId(), $teamOnly->getId()],
            self::ids($this->coworkers->findAllAccessible($this->user, [$this->team])),
        );
        $this->assertSame($teamOnly->getId(), $this->coworkers->findAccessible($teamOnly->getId(), $this->user, [$this->team])->getId());

        $this->expectException(DoesNotExistException::class);
        $this->coworkers->findAccessible($teamOnly->getId(), $this->user, []);
    }

    public function testSchedulingQueries(): void {
        $due = $this->coworker(['nextRunAt' => 100]);
        $this->coworker(['nextRunAt' => 100, 'paused' => 1]);
        $this->coworker(['nextRunAt' => 100, 'isActive' => 0]);
        $this->coworker(['nextRunAt' => 200]);
        $files = $this->coworker(['triggerFiles' => 1]);
        $this->coworker(['triggerFiles' => 1, 'paused' => 1]);

        $dueIds = self::ids($this->coworkers->findDueForRun(150));
        $this->assertContains($due->getId(), $dueIds);
        $mine = array_intersect($dueIds, self::ids($this->coworkers->findAllByUser($this->user)));
        $this->assertSame([$due->getId()], array_values($mine));

        $fileIds = self::ids($this->coworkers->findFileTriggered());
        $mine = array_intersect($fileIds, self::ids($this->coworkers->findAllByUser($this->user)));
        $this->assertSame([$files->getId()], array_values($mine));
    }

    public function testCoworkerColumnsRoundTrip(): void {
        $c = $this->coworker([
            'description' => 'd', 'promptId' => 3, 'customPrompt' => 'p', 'model' => 'm', 'provider' => 'x',
            'taskType' => 'core:text2text', 'options' => '{}', 'inputPath' => '/in', 'outputPath' => '/out',
            'lastRunAt' => 5, 'lastStatus' => 'ok', 'lastError' => 'e', 'scheduled' => 0,
            'triggerTokenHash' => 'h', 'triggerDueAt' => 9, 'triggerSource' => 's',
        ]);
        $row = $this->coworkers->findById($c->getId());
        $this->assertSame('core:text2text', $row->getTaskType());
        $this->assertSame('/out', $row->getOutputPath());
        $this->assertSame(0, $row->getScheduled());
        $this->assertSame('h', $row->getTriggerTokenHash());
        $this->assertSame(9, $row->getTriggerDueAt());
    }

    public function testRunLookups(): void {
        $cw = $this->coworker();
        $old = $this->coworkerRun(['coworkerId' => $cw->getId(), 'startedAt' => 100, 'status' => CoworkerRun::STATUS_PENDING, 'startedBy' => CoworkerRun::STARTED_BY_SCHEDULE]);
        $new = $this->coworkerRun(['coworkerId' => $cw->getId(), 'startedAt' => 200, 'status' => CoworkerRun::STATUS_SUCCESS, 'startedBy' => CoworkerRun::STARTED_BY_MANUAL, 'log' => 'big']);

        $this->assertSame($new->getId(), $this->runs->findByIdAndUser($new->getId(), $this->user)->getId());
        $this->assertSame($new->getId(), $this->runs->findById($new->getId())->getId());
        $list = $this->runs->findByCoworker($cw->getId(), $this->user);
        $this->assertSame([$new->getId(), $old->getId()], self::ids($list));
        // The list query leaves out the log column.
        $this->assertNull($list[0]->getLog());
        $this->assertSame([$new->getId()], self::ids($this->runs->findByCoworker($cw->getId(), null, 1)));

        $this->assertContains($old->getId(), self::ids($this->runs->findPending(1000)));
        $this->assertSame($old->getId(), $this->runs->findPendingForCoworker($cw->getId())?->getId());
        $this->assertSame($old->getId(), $this->runs->findActiveForCoworker($cw->getId())?->getId());
        $this->assertSame(CoworkerRun::STATUS_SUCCESS, $this->runs->findStatus($new->getId()));
        $this->assertNull($this->runs->findStatus(-1));

        $this->assertSame(1, $this->runs->countStartedBySince($cw->getId(), [CoworkerRun::STARTED_BY_MANUAL, CoworkerRun::STARTED_BY_URL], 150));
        $this->assertSame(2, $this->runs->countStartedBySince($cw->getId(), [CoworkerRun::STARTED_BY_MANUAL, CoworkerRun::STARTED_BY_SCHEDULE], 0));

        $counts = $this->runs->countByStatus();
        $this->assertGreaterThanOrEqual(1, $counts[CoworkerRun::STATUS_PENDING] ?? 0);
        $this->assertGreaterThanOrEqual(1, $counts[CoworkerRun::STATUS_SUCCESS] ?? 0);

        $this->runs->deleteByCoworker($cw->getId());
        $this->assertSame([], $this->runs->findByCoworker($cw->getId(), null));
        $this->assertNull($this->runs->findPendingForCoworker($cw->getId()));
        $this->assertNull($this->runs->findActiveForCoworker($cw->getId()));
    }

    public function testManualRuns(): void {
        $sel = ['startedBy' => CoworkerRun::STARTED_BY_SELECTION];
        $queued = $this->coworkerRun($sel + ['status' => CoworkerRun::STATUS_QUEUED, 'startedAt' => 100]);
        $done = $this->coworkerRun($sel + ['status' => CoworkerRun::STATUS_SUCCESS, 'startedAt' => 200]);
        $cw = $this->coworker();
        $this->coworkerRun($sel + ['coworkerId' => $cw->getId(), 'status' => CoworkerRun::STATUS_QUEUED, 'startedAt' => 100]);

        $this->assertSame([$done->getId(), $queued->getId()], self::ids($this->runs->findManualByUser($this->user)));
        $this->assertSame($done->getId(), $this->runs->findManual($done->getId(), $this->user)->getId());
        $this->assertSame(1, $this->runs->countManualSince($this->user, 150));
        $this->assertSame(2, $this->runs->countManualSince($this->user, 0), 'a selection run tied to a coworker is not a manual run');
        $this->assertSame([$queued->getId()], self::ids($this->runs->findOpenManualByUser($this->user)));

        $this->assertTrue($this->runs->claimQueued($queued->getId()));
        $this->assertFalse($this->runs->claimQueued($queued->getId()), 'a claimed run cannot be claimed twice');
        $this->assertSame(CoworkerRun::STATUS_RUNNING, $this->runs->findStatus($queued->getId()));

        $this->runs->deleteManualByUser($this->user);
        $this->assertSame([], $this->runs->findManualByUser($this->user));
        // Runs tied to a coworker are not manual runs: they stay, and none of these queries sees them.
        $this->assertSame([], $this->runs->findOpenManualByUser($this->user));
        $this->assertSame(0, $this->runs->countManualSince($this->user, 0));
        $this->assertCount(1, $this->runs->findByCoworker($cw->getId(), null));

        $this->expectException(DoesNotExistException::class);
        $this->runs->findManual($done->getId(), $this->user);
    }
}
