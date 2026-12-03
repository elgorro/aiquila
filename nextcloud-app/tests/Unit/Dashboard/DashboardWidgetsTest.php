<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\AIquila\Tests\Unit\Dashboard;

use OCA\AIquila\Dashboard\ConversationsWidget;
use OCA\AIquila\Dashboard\CoworkerOutputWidget;
use OCA\AIquila\Dashboard\CoworkersWidget;
use OCA\AIquila\Dashboard\UsageWidget;
use OCA\AIquila\Db\Conversation;
use OCA\AIquila\Db\ConversationMapper;
use OCA\AIquila\Db\Coworker;
use OCA\AIquila\Db\UsageStatMapper;
use OCA\AIquila\Service\CoworkerService;
use OCA\AIquila\Service\Pricing\ModelRate;
use OCA\AIquila\Service\Pricing\MoneyFormatter;
use OCA\AIquila\Service\Pricing\UsageCost;
use OCA\AIquila\Tests\Unit\Service\Pricing\InMemorySettings;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Dashboard\Model\WidgetButton;
use OCP\IDateTimeFormatter;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;

class DashboardWidgetsTest extends TestCase {
    use InMemorySettings;

    private IL10N $l10n;
    private IURLGenerator $urlGenerator;
    private IUserSession $userSession;
    private IDateTimeFormatter $dateTimeFormatter;

    protected function setUp(): void {
        $this->l10n = $this->createStub(IL10N::class);
        $this->l10n->method('t')->willReturnCallback(
            fn (string $text, array $p = []) => $p === [] ? $text : vsprintf(str_replace('%s', '%s', $text), $p)
        );
        $this->l10n->method('n')->willReturnCallback(
            fn (string $s, string $pl, int $count) => str_replace('%n', (string)$count, $count === 1 ? $s : $pl)
        );

        $this->urlGenerator = $this->createStub(IURLGenerator::class);
        $this->urlGenerator->method('linkToRouteAbsolute')->willReturn('https://nc.test/apps/aiquila/');
        $this->urlGenerator->method('imagePath')->willReturn('/apps/aiquila/img/app-dark.svg');
        $this->urlGenerator->method('getAbsoluteURL')->willReturnArgument(0);

        $user = $this->createStub(IUser::class);
        $user->method('getUID')->willReturn('alice');
        $this->userSession = $this->createStub(IUserSession::class);
        $this->userSession->method('getUser')->willReturn($user);

        $this->dateTimeFormatter = $this->createStub(IDateTimeFormatter::class);
        $this->dateTimeFormatter->method('formatTimeSpan')->willReturn('5 minutes ago');
    }

    public function testConversationsWidgetItems(): void {
        $mapper = $this->createStub(ConversationMapper::class);
        $mapper->method('findAllByUser')->willReturn([
            $this->conversation(1, 'First chat', 1000),
            $this->conversation(2, 'Second chat', 900),
        ]);

        $widget = new ConversationsWidget(
            $this->l10n, $this->urlGenerator, $this->userSession, $mapper, $this->dateTimeFormatter
        );

        $this->assertSame('aiquila_conversations', $widget->getId());
        $this->assertSame(10, $widget->getOrder());

        $items = $widget->getItemsV2('alice')->getItems();
        $this->assertCount(2, $items);
        $this->assertSame('First chat', $items[0]->getTitle());
        $this->assertStringContainsString('#/chat/1', $items[0]->getLink());
    }

    public function testConversationsWidgetCapsAtFive(): void {
        $mapper = $this->createStub(ConversationMapper::class);
        $mapper->method('findAllByUser')->willReturn(
            array_map(fn (int $i) => $this->conversation($i, "Chat $i", 1000 - $i), range(1, 10))
        );

        $widget = new ConversationsWidget(
            $this->l10n, $this->urlGenerator, $this->userSession, $mapper, $this->dateTimeFormatter
        );

        $this->assertCount(5, $widget->getItemsV2('alice')->getItems());
    }

    public function testConversationsWidgetEmpty(): void {
        $mapper = $this->createStub(ConversationMapper::class);
        $mapper->method('findAllByUser')->willReturn([]);

        $widget = new ConversationsWidget(
            $this->l10n, $this->urlGenerator, $this->userSession, $mapper, $this->dateTimeFormatter
        );

        $result = $widget->getItemsV2('alice');
        $this->assertSame([], $result->getItems());
        $this->assertSame('No conversations yet', $result->getEmptyContentMessage());
    }

    public function testCoworkersWidgetStatusSubtitles(): void {
        $service = $this->createStub(CoworkerService::class);
        $service->method('listForUser')->willReturn([
            $this->coworker('Paused one', paused: 1),
            $this->coworker('Failed one', lastStatus: 'error', lastError: 'boom'),
            $this->coworker('Scheduled one', nextRunAt: 5000),
        ]);

        $widget = new CoworkersWidget(
            $this->l10n, $this->urlGenerator, $this->userSession, $service, $this->dateTimeFormatter
        );

        $this->assertSame('aiquila_coworkers', $widget->getId());
        $items = $widget->getItemsV2('alice')->getItems();
        $this->assertSame('Paused', $items[0]->getSubtitle());
        $this->assertStringContainsString('boom', $items[1]->getSubtitle());
        $this->assertStringContainsString('5 minutes ago', $items[2]->getSubtitle());

        $buttons = $widget->getWidgetButtons('alice');
        $this->assertSame(WidgetButton::TYPE_MORE, $buttons[0]->getType());
        $this->assertStringContainsString('#/cowork', $buttons[0]->getLink());
    }

    /** @param list<array<string, mixed>> ...$periods rows for today, this week, all time */
    private function usageWidget(array ...$periods): UsageWidget {
        $mapper = $this->createStub(UsageStatMapper::class);
        $mapper->method('sumForCost')->willReturnOnConsecutiveCalls(...$periods);
        $timeFactory = $this->createStub(ITimeFactory::class);
        $timeFactory->method('getTime')->willReturn(1_000_000);

        return new UsageWidget(
            $this->l10n, $this->urlGenerator, $this->userSession, $mapper, $timeFactory, new UsageCost($this->pricing()),
            // Without intl, so the amounts do not depend on the test machine.
            new MoneyFormatter(useIntl: false),
        );
    }

    /** @return array{model: string, service_tier: ?string, speed: ?string, input_tokens: int, output_tokens: int, cache_creation_tokens: int, cache_read_tokens: int} */
    private static function usage(string $model, int $in, int $out, int $read = 0): array {
        return ['model' => $model, 'service_tier' => null, 'speed' => null, 'input_tokens' => $in,
            'output_tokens' => $out, 'cache_creation_tokens' => 0, 'cache_read_tokens' => $read];
    }

    public function testUsageWidgetItems(): void {
        $widget = $this->usageWidget(
            [self::usage('claude-haiku-4-5', 10, 5)],
            [],
            [self::usage('claude-opus-5-5', 100_000, 10_000, read: 1_000_000)],
        );

        $this->assertSame('aiquila_usage', $widget->getId());
        $items = $widget->getItemsV2('alice')->getItems();
        $this->assertCount(3, $items);
        $this->assertSame('Today', $items[0]->getTitle());
        // A cost under a cent is not rounded to $0.00.
        $this->assertSame('15 tokens · ≈ < 0.01 USD', $items[0]->getSubtitle());
        $this->assertSame('0 tokens', $items[1]->getSubtitle());
        // Opus 5.5: $0.40 input + $0.20 output + $0.20 for a million cache reads.
        $this->assertSame('110000 tokens · ≈ 0.80 USD', $items[2]->getSubtitle());

        // The button points at the export on the personal settings' Usage tab.
        $buttons = $widget->getWidgetButtons('alice');
        $this->assertCount(1, $buttons);
        $this->assertSame(WidgetButton::TYPE_MORE, $buttons[0]->getType());
        $this->assertStringEndsWith('#usage', $buttons[0]->getLink());
    }

    /** An unpriced model shows its tokens, with no cost, and the widget still renders. */
    public function testUsageWidgetWithUnpricedModels(): void {
        $items = $this->usageWidget(
            [self::usage('mistral-large-latest', 300, 200)],
            [self::usage('mistral-large-latest', 300, 200), self::usage('claude-sonnet-4-6', 1_000_000, 0)],
            [],
        )->getItemsV2('alice')->getItems();

        $this->assertSame('500 tokens', $items[0]->getSubtitle());
        $this->assertSame('1000500 tokens · ≈ 3.00 USD (some models unpriced)', $items[1]->getSubtitle());
        $this->assertSame('0 tokens', $items[2]->getSubtitle());
    }

    /** Prices are never converted: each currency gets its own amount. */
    public function testUsageWidgetShowsEachCurrency(): void {
        $this->pricing()->setOverride('mistral-large-latest', ModelRate::fromArray(['input' => 2, 'output' => 6, 'currency' => 'EUR']));
        $items = $this->usageWidget(
            [self::usage('mistral-large-latest', 1_000_000, 0), self::usage('claude-haiku-4-5', 1_000_000, 0)],
            [],
            [],
        )->getItemsV2('alice')->getItems();

        $this->assertSame('2000000 tokens · ≈ 2.00 EUR + 1.00 USD', $items[0]->getSubtitle());
    }

    public function testCoworkerOutputWidgetMetadata(): void {
        $widget = new CoworkerOutputWidget($this->l10n, $this->urlGenerator, $this->userSession);

        $this->assertSame('aiquila_coworker_output', $widget->getId());
        $this->assertSame(40, $widget->getOrder());
        $this->assertSame('icon-aiquila', $widget->getIconClass());
        $this->assertStringContainsString('#/cowork', $widget->getUrl());
    }

    private function conversation(int $id, string $title, int $updatedAt): Conversation {
        $c = new Conversation();
        $c->setId($id);
        $c->setTitle($title);
        $c->setUpdatedAt($updatedAt);
        return $c;
    }

    private function coworker(
        string $title,
        int $paused = 0,
        ?string $lastStatus = null,
        ?string $lastError = null,
        ?int $nextRunAt = null,
    ): Coworker {
        $c = new Coworker();
        $c->setTitle($title);
        $c->setPaused($paused);
        $c->setLastStatus($lastStatus);
        $c->setLastError($lastError);
        $c->setNextRunAt($nextRunAt);
        $c->setUpdatedAt(0);
        return $c;
    }
}
