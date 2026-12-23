<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\Service\Provider\Cloud;

use Anthropic\Core\BaseClient;
use Anthropic\Core\Exceptions\APIStatusException;
use Anthropic\Core\Exceptions\PermissionDeniedException;
use Anthropic\GoogleCloud\Client as GoogleCloudClient;
use OCA\AIquila\Service\ClaudeModels;
use OCA\AIquila\Service\Provider\ModelCompatibility;
use OCA\AIquila\Service\Provider\ProviderSettingsSchema;

/**
 * Claude Models on Google Cloud (Anthropic managed): the Claude API operated by
 * Anthropic and reached through `claude.googleapis.com` with Google
 * credentials. There are no API keys on this platform.
 *
 * First-party model IDs and close feature parity: Batches, the Models API, the
 * MCP connector and fast mode. Files stay off for the same reason as on
 * Claude Platform on AWS — uploads go through the Claude API provider's key.
 */
class ClaudePlatformGoogleCloudProvider extends AbstractGoogleClaudeProvider {
    public function getId(): string {
        return 'claude_gcp';
    }

    public function getLabel(): string {
        return 'Claude on Google Cloud (Anthropic managed)';
    }

    protected function defaultModel(): string {
        return ClaudeModels::DEFAULT_MODEL;
    }

    protected function modelDescription(): string {
        return 'The same model IDs as the Claude API, e.g. claude-sonnet-5.';
    }

    protected function locationDescription(): string {
        return 'Leave at global. Where inference runs is a separate setting of the Anthropic organisation, not of this location.';
    }

    /**
     * Unlike the Claude API, this platform has fast mode on Opus 5.6 and not
     * on Opus 5.
     * https://platform.claude.com/docs/en/build-with-claude/fast-mode#feature-availability
     */
    public function supportsFastMode(string $model): bool {
        return in_array(ClaudeModels::canonicalId($model), [
            ClaudeModels::FABLE_5_2,
            ClaudeModels::MYTHOS_5_2,
            ClaudeModels::OPUS_5_6,
            ClaudeModels::OPUS_5_5,
        ], true);
    }

    protected function platformFeatures(): array {
        return [
            self::FEATURE_BATCHES => true,
            self::FEATURE_MODELS_API => true,
            self::FEATURE_NATIVE_MCP => true,
            self::FEATURE_MCP_CLIENT_2026_09_15 => true,
            self::FEATURE_FAST_MODE => true,
            self::FEATURE_METADATA => true,
            // Server-side refusal fallback is in beta here as on the Claude API.
            self::FEATURE_SERVER_FALLBACK => true,
            // Mid-conversation system messages and both tool-change headers.
            // https://platform.claude.com/docs/en/build-with-claude/mid-conversation-system-messages
            self::FEATURE_MID_CONVERSATION_SYSTEM => true,
            self::FEATURE_MID_CONVERSATION_TOOL_CHANGES => true,
            self::FEATURE_INLINE_TOOLS => true,
        ] + parent::platformFeatures();
    }

    protected function endpointFields(): array {
        $fields = parent::endpointFields();
        $fields[] = $this->endpointField(
            'workspace_id',
            'Workspace ID',
            'The wrkspc_… ID from Settings → Workspaces in the Claude Console of the organisation this project created.',
            ProviderSettingsSchema::FORMAT_WORKSPACE_ID,
            'wrkspc_…',
        );
        return $fields;
    }

    protected function endpointConfigured(): bool {
        return parent::endpointConfigured()
            && $this->hasValidEndpointValue('workspace_id', CloudEndpoints::requireWorkspaceId(...));
    }

    protected function buildClient(string $authMode): BaseClient {
        $project = $this->project();
        $location = $this->location();
        $workspaceId = $this->endpointValue('workspace_id', CloudEndpoints::requireWorkspaceId(...));
        $baseUrl = CloudEndpoints::claudePlatformGoogleCloudUrl($project, $location, $workspaceId);

        return match ($authMode) {
            // A static token needs no google/auth: the client takes a closure.
            self::AUTH_ACCESS_TOKEN => new GoogleCloudClient(
                project: $project,
                location: $location,
                workspaceId: $workspaceId,
                baseUrl: $baseUrl,
                requestOptions: $this->clientRequestOptions(),
                tokenProvider: fn (): string => $this->requiredSecret('access_token'),
            ),
            self::AUTH_SERVICE_ACCOUNT => new GoogleCloudClient(
                project: $project,
                location: $location,
                workspaceId: $workspaceId,
                baseUrl: $baseUrl,
                requestOptions: $this->clientRequestOptions(),
                googleCredentials: $this->googleServiceAccountCredentials(),
            ),
            default => new GoogleCloudClient(project: $project, location: $location, workspaceId: $workspaceId, baseUrl: $baseUrl, requestOptions: $this->clientRequestOptions()),
        };
    }

    /**
     * "Model {model} is not available for this organization's inference
     * configuration." The status that comes with it is not documented, so it
     * is matched on the text: as a 400 it would otherwise reach the user as
     * the raw API message, and as a 403 or 404 as a sentence about
     * permissions or a missing model.
     */
    protected function platformErrorMessage(APIStatusException $e): ?string {
        $message = $e->getAPIMessage() ?? '';
        if (preg_match('/Model\s+(\S*)\s+is not available for this organi[sz]ation[\'’]s inference configuration/i', $message, $m) !== 1) {
            return null;
        }
        $model = trim($m[1], '"\'`') ?: $this->getModel();
        return ModelCompatibility::unavailable(
            $model,
            '',
            'is not available to this organization on Claude on Google Cloud: its inference configuration does not include the model.',
            [],
            'Pick another model on the provider card, or ask an administrator of the Anthropic organization which models it allows.',
        )->message;
    }

    /**
     * Access on this platform is the IAM role roles/claude.user (or
     * claude.admin) on the project, so a 403 names the role to grant.
     */
    protected function listingErrorMessage(\Throwable $e): string {
        if ($e instanceof PermissionDeniedException) {
            return 'the Google credentials lack the Claude User role (roles/claude.user) on the project.';
        }
        return parent::listingErrorMessage($e);
    }
}
