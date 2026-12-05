<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\Tests\Unit\Controller;

use OCA\AIquila\Controller\ConversationStatsController;
use OCA\AIquila\Db\Conversation;
use OCA\AIquila\Db\ConversationMapper;
use OCA\AIquila\Db\MessageMapper;
use OCA\AIquila\Db\UsageStatMapper;
use OCA\AIquila\Service\ConversationStats;
use OCA\AIquila\Service\Pricing\UsageCost;
use OCA\AIquila\Tests\Unit\Service\Pricing\InMemorySettings;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\IRequest;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * `/stats` reports only the caller's own conversations.
 */
class ConversationStatsControllerTest extends TestCase {
    use InMemorySettings;

    /** @var list<array{int, string}> */
    private array $lookedUp = [];

    private function controller(): ConversationStatsController {
        $conversations = $this->createStub(ConversationMapper::class);
        $conversations->method('findByIdAndUser')->willReturnCallback(function (int $id, string $user): Conversation {
            $this->lookedUp[] = [$id, $user];
            if ($id !== 7 || $user !== 'alice') {
                throw new DoesNotExistException('no');
            }
            $c = new Conversation();
            $c->setId(7);
            $c->setUserId('alice');
            $c->setModel('claude-opus-5-5');
            return $c;
        });
        $messages = $this->createStub(MessageMapper::class);
        $messages->method('findByConversation')->willReturn([]);
        $usage = $this->createStub(UsageStatMapper::class);
        $usage->method('findForConversation')->willReturn([]);
        $usage->method('sumForConversation')->willReturn([]);

        return new ConversationStatsController(
            'aiquila',
            $this->createStub(IRequest::class),
            $conversations,
            new ConversationStats($messages, $usage, new UsageCost($this->pricing())),
            'alice',
            $this->createStub(LoggerInterface::class),
        );
    }

    public function testOwnConversation(): void {
        $response = $this->controller()->show(7);

        $this->assertSame(200, $response->getStatus());
        $this->assertSame([[7, 'alice']], $this->lookedUp);
        $this->assertSame(7, $response->getData()['conversation_id']);
        $this->assertSame(0, $response->getData()['turns']);
    }

    public function testSomeoneElsesConversationIsNotFound(): void {
        $response = $this->controller()->show(8);

        $this->assertSame(404, $response->getStatus());
        $this->assertSame([[8, 'alice']], $this->lookedUp);
        $this->assertArrayNotHasKey('turns', $response->getData());
    }

    public function testIsAUserRouteInTheDefaultSpec(): void {
        $method = (new \ReflectionClass(ConversationStatsController::class))->getMethod('show');
        $this->assertNotEmpty($method->getAttributes(NoAdminRequired::class));
        $openApi = $method->getAttributes(OpenAPI::class);
        $this->assertCount(1, $openApi);
        $this->assertSame([], $openApi[0]->getArguments());
    }
}
