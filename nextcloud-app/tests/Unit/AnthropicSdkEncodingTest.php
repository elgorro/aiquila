<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\Tests\Unit;

use Anthropic\Client;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * What the Anthropic SDK writes on the wire for the values the app decodes
 * with `json_decode(..., true)`.
 *
 * ClaudeSDKService replays a `tool_use` block with the `input` it decoded, so
 * an argument-less call carries `input: []`. The Messages API requires an
 * object there, and the SDK's ToolUseBlockParam serializes an empty input as
 * `{}`; the service relies on that rather than repairing it itself. Tool
 * schemas get no such help (`properties: []` stays a list), which is why
 * McpClientService and ChatWithToolsProvider normalize them with JsonShape
 * before they reach any provider.
 */
class AnthropicSdkEncodingTest extends TestCase {
    public function testAnEmptyToolUseInputIsSentAsAnObject(): void {
        $transport = new class implements ClientInterface {
            public string $body = '';
            public function sendRequest(RequestInterface $request): ResponseInterface {
                $this->body = (string)$request->getBody();
                return new Response(200, ['Content-Type' => 'application/json'], (string)json_encode([
                    'id' => 'msg', 'type' => 'message', 'role' => 'assistant', 'model' => 'm',
                    'content' => [['type' => 'text', 'text' => 'ok']],
                    'stop_reason' => 'end_turn', 'stop_sequence' => null,
                    'usage' => ['input_tokens' => 1, 'output_tokens' => 1],
                ]));
            }
        };

        (new Client(apiKey: 'test'))->messages->create(
            maxTokens: 16,
            model: 'm',
            messages: [
                ['role' => 'user', 'content' => 'What time is it?'],
                ['role' => 'assistant', 'content' => [['type' => 'tool_use', 'id' => 't1', 'name' => 'get_local_time', 'input' => []]]],
                ['role' => 'user', 'content' => [['type' => 'tool_result', 'tool_use_id' => 't1', 'content' => '12:00']]],
            ],
            requestOptions: ['transporter' => $transport, 'maxRetries' => 0],
        );

        $this->assertStringContainsString('"name":"get_local_time","input":{}', $transport->body);
    }

    /**
     * ClaudeSDKService::callBatchCreate() hands the SDK batch requests keyed by
     * the API's wire names rather than the SDK's PHP property names. The SDK
     * must still serialize them under the wire names, not pass them through
     * twice or drop them.
     */
    public function testBatchRequestsKeyedByWireNamesAreSentAsIs(): void {
        $transport = new class implements ClientInterface {
            public string $body = '';
            public function sendRequest(RequestInterface $request): ResponseInterface {
                $this->body = (string)$request->getBody();
                return new Response(200, ['Content-Type' => 'application/json'], (string)json_encode([
                    'id' => 'msgbatch_1', 'type' => 'message_batch', 'processing_status' => 'in_progress',
                    'request_counts' => ['processing' => 1, 'succeeded' => 0, 'errored' => 0, 'canceled' => 0, 'expired' => 0],
                    'created_at' => '2026-01-01T00:00:00Z', 'expires_at' => '2026-01-02T00:00:00Z',
                    'ended_at' => null, 'archived_at' => null, 'cancel_initiated_at' => null, 'results_url' => null,
                ]));
            }
        };

        /** @psalm-suppress InvalidArgument the point is the wire-name input */
        (new Client(apiKey: 'test'))->messages->batches->create(
            [[
                'custom_id' => 'req-1',
                'params' => [
                    'model' => 'm',
                    'max_tokens' => 16,
                    'messages' => [['role' => 'user', 'content' => 'Hi']],
                ],
            ]],
            requestOptions: ['transporter' => $transport, 'maxRetries' => 0],
        );

        $sent = json_decode($transport->body, true);
        $this->assertSame('req-1', $sent['requests'][0]['custom_id'] ?? null);
        $this->assertSame(16, $sent['requests'][0]['params']['max_tokens'] ?? null);
        $this->assertArrayNotHasKey('customID', $sent['requests'][0]);
        $this->assertArrayNotHasKey('maxTokens', $sent['requests'][0]['params']);
    }
}
