<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\Service\Provider\Cloud;

use Anthropic\Bedrock\MantleClient;
use Anthropic\Core\BaseClient;

/**
 * Claude in Amazon Bedrock: the Messages API at
 * `https://bedrock-mantle.{region}.api.aws/anthropic`, with `anthropic.`-prefixed
 * model IDs. It serves Opus 4.7 and later, though not every model: AWS lists
 * per model which of `bedrock-mantle` and `bedrock-runtime` serve it
 * (https://docs.aws.amazon.com/bedrock/latest/userguide/models-endpoint-availability.html).
 *
 * Bedrock serves the Messages endpoint only — no Files, Batches or Models API,
 * no MCP connector, no fast mode — so attachments are always inlined and
 * summaries take the synchronous path.
 */
class BedrockProvider extends AbstractBedrockClaudeProvider {
    public function getId(): string {
        return 'bedrock';
    }

    public function getLabel(): string {
        return 'Claude in Amazon Bedrock';
    }

    protected function defaultModel(): string {
        return 'anthropic.claude-sonnet-5';
    }

    protected function modelDescription(): string {
        return 'A Bedrock model ID such as anthropic.claude-opus-5-5, or an inference profile such as global.anthropic.claude-sonnet-5 or eu.anthropic.claude-sonnet-5.';
    }

    protected function apiKeyDescription(): string {
        return 'A Bedrock API key. Short-term keys expire within 12 hours, so use a long-term key scoped to bedrock:CallWithBearerToken, or the credential chain with a role. Stored encrypted in Nextcloud\'s credential manager.';
    }

    protected function otherRouteHint(): string {
        return 'Some models are served only on bedrock-runtime: use the "Claude on Amazon Bedrock (InvokeModel)" provider for them.';
    }

    protected function unservedModelMessage(): string {
        return 'isn\'t listed by the Bedrock Mantle endpoint in this Region, so this provider can\'t call it. If Bedrock serves it on bedrock-runtime, use the "Claude on Amazon Bedrock (InvokeModel)" provider.';
    }

    /**
     * Mantle's model discovery, `GET /v1/models` on the host root, holds for
     * every API it serves, the Anthropic Messages one included. AWS documents
     * the call but not its response beyond "see the OpenAI Models
     * documentation", so this reads the OpenAI list shape (`data[].id`) and
     * nothing else; BedrockModelCatalog ignores IDs it cannot match.
     * https://docs.aws.amazon.com/bedrock/latest/userguide/bedrock-mantle.html
     */
    protected function servedModelIds(): ?array {
        $data = $this->callMantleModels();
        if (!is_array($data['data'] ?? null)) {
            throw new \RuntimeException('Bedrock Mantle returned a model list without a data array.');
        }
        $ids = [];
        foreach ($data['data'] as $entry) {
            if (is_array($entry) && is_string($entry['id'] ?? null) && $entry['id'] !== '') {
                $ids[] = $entry['id'];
            }
        }
        return $ids;
    }

    /**
     * GET Mantle's `/v1/models` and decode it. Overridable for tests.
     *
     * @return array<array-key, mixed>
     */
    protected function callMantleModels(): array {
        $mode = $this->authMode();
        $sdk = $this->requiredSdk($mode);
        if ($sdk !== null) {
            $this->sdk->require($sdk, $this->getLabel() . ' with "' . $mode . '" authentication');
        }
        $region = $this->region();
        $baseUrl = CloudEndpoints::bedrockMantleRootUrl($region);
        $client = match ($mode) {
            self::AUTH_API_KEY => new MantleClient(apiKey: $this->requiredApiKey(), awsRegion: $region, baseUrl: $baseUrl, requestOptions: $this->clientRequestOptions()),
            self::AUTH_ACCESS_KEYS => new MantleClient(
                awsAccessKey: $this->awsAccessKeyId(),
                awsSecretAccessKey: $this->requiredSecret('aws_secret_access_key'),
                awsSessionToken: $this->optionalSecret('aws_session_token'),
                awsRegion: $region,
                baseUrl: $baseUrl,
                requestOptions: $this->clientRequestOptions(),
            ),
            default => new MantleClient(awsRegion: $region, baseUrl: $baseUrl, requestOptions: $this->clientRequestOptions()),
        };
        $response = $client->request(method: 'get', path: 'v1/models');
        $data = json_decode((string)$response->getBody(), true);
        if (!is_array($data)) {
            throw new \RuntimeException('Bedrock Mantle returned a model list that is not JSON.');
        }
        return $data;
    }

    protected function buildClient(string $authMode): BaseClient {
        $region = $this->region();
        $baseUrl = CloudEndpoints::bedrockMantleUrl($region);

        return match ($authMode) {
            self::AUTH_API_KEY => new MantleClient(apiKey: $this->requiredApiKey(), awsRegion: $region, baseUrl: $baseUrl, requestOptions: $this->clientRequestOptions()),
            self::AUTH_ACCESS_KEYS => new MantleClient(
                awsAccessKey: $this->awsAccessKeyId(),
                awsSecretAccessKey: $this->requiredSecret('aws_secret_access_key'),
                awsSessionToken: $this->optionalSecret('aws_session_token'),
                awsRegion: $region,
                baseUrl: $baseUrl,
                requestOptions: $this->clientRequestOptions(),
            ),
            default => new MantleClient(awsRegion: $region, baseUrl: $baseUrl, requestOptions: $this->clientRequestOptions()),
        };
    }
}
