<?php

declare(strict_types=1);

namespace OCA\AIquila\Tests\Unit\OpenMetrics;

use OCA\AIquila\Db\Conversation;
use OCA\AIquila\Db\ConversationMapper;
use OCA\AIquila\Db\CoworkerRunMapper;
use OCA\AIquila\Db\McpServer;
use OCA\AIquila\Db\McpServerMapper;
use OCA\AIquila\Db\UsageStatMapper;
use OCA\AIquila\OpenMetrics\CheckStatusExporter;
use OCA\AIquila\OpenMetrics\ConversationsExporter;
use OCA\AIquila\OpenMetrics\McpServerStatusExporter;
use OCA\AIquila\OpenMetrics\PromptCacheTokensExporter;
use OCA\AIquila\OpenMetrics\TaskDurationBucketExporter;
use OCA\AIquila\OpenMetrics\TaskDurationCountExporter;
use OCA\AIquila\OpenMetrics\TaskDurationSumExporter;
use OCA\AIquila\OpenMetrics\TasksExporter;
use OCA\AIquila\OpenMetrics\TokensUsedExporter;
use OCA\AIquila\Service\HealthCheckService;
use OCA\AIquila\Service\TaskDurationService;
use OCP\OpenMetrics\Metric;
use OCP\OpenMetrics\MetricType;
use PHPUnit\Framework\TestCase;

class ExportersTest extends TestCase {

    /**
     * @param iterable<Metric> $metrics
     * @return Metric[]
     */
    private function collect(iterable $metrics): array {
        return iterator_to_array($metrics, false);
    }

    public function testTokensUsedExporter(): void {
        $mapper = $this->createStub(UsageStatMapper::class);
        $mapper->method('sumTokensByModelAndType')->willReturn([
            ['model' => 'claude-opus-4-8', 'request_type' => 'chat', 'input_tokens' => 1000, 'output_tokens' => 500, 'cache_creation_tokens' => 0, 'cache_read_tokens' => 0],
        ]);

        $exporter = new TokensUsedExporter($mapper);
        $this->assertSame('aiquila_tokens_used_total', $exporter->name());
        $this->assertSame(MetricType::counter, $exporter->type());

        $metrics = $this->collect($exporter->metrics());
        $this->assertCount(2, $metrics);
        $this->assertSame(1000, $metrics[0]->value);
        $this->assertSame('input', $metrics[0]->label('direction'));
        $this->assertSame('claude-opus-4-8', $metrics[0]->label('model'));
        $this->assertSame(500, $metrics[1]->value);
        $this->assertSame('output', $metrics[1]->label('direction'));
    }

    public function testPromptCacheTokensExporter(): void {
        $mapper = $this->createStub(UsageStatMapper::class);
        $mapper->method('sumTokensByModelAndType')->willReturn([
            ['model' => 'claude-opus-5', 'request_type' => 'chat', 'input_tokens' => 40, 'output_tokens' => 300, 'cache_creation_tokens' => 900, 'cache_read_tokens' => 2700],
            // A provider that reports no cache tokens: no series at all.
            ['model' => 'qwen3', 'request_type' => 'chat', 'input_tokens' => 800, 'output_tokens' => 200, 'cache_creation_tokens' => 0, 'cache_read_tokens' => 0],
        ]);

        $exporter = new PromptCacheTokensExporter($mapper);
        $this->assertSame('aiquila_prompt_cache_tokens_total', $exporter->name());
        $this->assertSame(MetricType::counter, $exporter->type());

        $metrics = $this->collect($exporter->metrics());
        $this->assertCount(2, $metrics);
        $this->assertSame(900, $metrics[0]->value);
        $this->assertSame('creation', $metrics[0]->label('kind'));
        $this->assertSame('claude-opus-5', $metrics[0]->label('model'));
        $this->assertSame('chat', $metrics[0]->label('request_type'));
        $this->assertSame(2700, $metrics[1]->value);
        $this->assertSame('read', $metrics[1]->label('kind'));
    }

    public function testTasksExporter(): void {
        $mapper = $this->createStub(CoworkerRunMapper::class);
        $mapper->method('countByStatus')->willReturn(['success' => 7, 'error' => 2]);

        $exporter = new TasksExporter($mapper);
        $this->assertSame('aiquila_tasks_total', $exporter->name());
        $this->assertSame(MetricType::counter, $exporter->type());

        $metrics = $this->collect($exporter->metrics());
        $this->assertCount(2, $metrics);
        $this->assertSame(7, $metrics[0]->value);
        $this->assertSame('success', $metrics[0]->label('status'));
    }

    public function testTaskDurationExporters(): void {
        $durations = $this->createStub(TaskDurationService::class);
        $durations->method('series')->willReturn([
            ['task_type' => 'core:text2text', 'status' => 'success', 'buckets' => [1 => 2, 5 => 6], 'count' => 7, 'sum' => 95],
        ]);

        $bucket = new TaskDurationBucketExporter($durations);
        $this->assertSame('aiquila_task_duration_seconds_bucket', $bucket->name());
        // `histogram` would make core announce a family whose samples it cannot name.
        $this->assertSame(MetricType::unknown, $bucket->type());
        $this->assertSame('', $bucket->unit());

        $metrics = $this->collect($bucket->metrics());
        $this->assertSame([2, 6, 7], array_map(static fn (Metric $m) => $m->value, $metrics));
        $this->assertSame(['1.0', '5.0', '+Inf'], array_map(static fn (Metric $m) => $m->label('le'), $metrics));
        $this->assertSame('core:text2text', $metrics[0]->label('task_type'));
        $this->assertSame('success', $metrics[0]->label('status'));

        foreach (['sum' => [new TaskDurationSumExporter($durations), 95], 'count' => [new TaskDurationCountExporter($durations), 7]] as $suffix => [$exporter, $value]) {
            $this->assertSame('aiquila_task_duration_seconds_' . $suffix, $exporter->name());
            $metrics = $this->collect($exporter->metrics());
            $this->assertCount(1, $metrics);
            $this->assertSame($value, $metrics[0]->value);
            $this->assertSame(['task_type' => 'core:text2text', 'status' => 'success'], $metrics[0]->labels);
        }
    }

    public function testConversationsExporter(): void {
        $mapper = $this->createStub(ConversationMapper::class);
        $mapper->method('countAll')->willReturn(42);

        $exporter = new ConversationsExporter($mapper);
        $this->assertSame('aiquila_conversations_total', $exporter->name());

        $metrics = $this->collect($exporter->metrics());
        $this->assertCount(1, $metrics);
        $this->assertSame(42, $metrics[0]->value);
    }

    public function testMcpServerStatusExporter(): void {
        $up = $this->makeServer(1, 'Calendars', true, 'ok');
        $down = $this->makeServer(2, 'Mail', true, 'error');
        $disabled = $this->makeServer(3, 'Notes', false, 'ok');

        $mapper = $this->createStub(McpServerMapper::class);
        $mapper->method('findAll')->willReturn([$up, $down, $disabled]);

        $exporter = new McpServerStatusExporter($mapper);
        $this->assertSame('aiquila_mcp_server_status', $exporter->name());
        $this->assertSame(MetricType::gauge, $exporter->type());

        $metrics = $this->collect($exporter->metrics());
        $this->assertCount(3, $metrics);
        $this->assertSame(1, $metrics[0]->value);
        $this->assertSame('Calendars', $metrics[0]->label('server'));
        $this->assertSame(0, $metrics[1]->value); // enabled but failing
        $this->assertSame(0, $metrics[2]->value); // disabled
    }

    public function testCheckStatusExporter(): void {
        $health = $this->createStub(HealthCheckService::class);
        $health->method('forScrape')->willReturn(['provider_reachable' => false, 'php_extensions' => true]);

        $exporter = new CheckStatusExporter($health);
        $this->assertSame('aiquila_check_status', $exporter->name());
        $this->assertSame(MetricType::gauge, $exporter->type());

        $metrics = $this->collect($exporter->metrics());
        $this->assertCount(2, $metrics);
        $this->assertSame(0, $metrics[0]->value);
        $this->assertSame(['check' => 'provider_reachable'], $metrics[0]->labels);
        $this->assertSame(1, $metrics[1]->value);
        $this->assertSame(['check' => 'php_extensions'], $metrics[1]->labels);
    }

    private function makeServer(int $id, string $name, bool $enabled, string $status): McpServer {
        $server = new McpServer();
        $server->setId($id);
        $server->setDisplayName($name);
        $server->setIsEnabled($enabled);
        $server->setLastStatus($status);
        return $server;
    }
}
