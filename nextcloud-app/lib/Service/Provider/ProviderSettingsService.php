<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\Service\Provider;

use OCA\AIquila\Service\CredentialService;
use OCA\AIquila\Service\Provider\Cloud\CloudEndpoints;
use OCP\ICacheFactory;
use OCA\AIquila\Service\AppSettings;
use OCP\IGroupManager;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;

/**
 * Reads and writes provider configuration through the descriptors returned by
 * LLMProviderInterface::getSettingsSchema().
 *
 * Everything is driven by the descriptor — the config key, the scope, how a
 * boolean is stored — so the controllers stay generic and key naming stays with
 * the provider that owns it. Adding a provider means adding a schema, nothing
 * else.
 *
 * ## Scope enforcement
 *
 * writeUser() only accepts SCOPE_USER / SCOPE_BOTH fields and silently ignores
 * anything else; an unknown field id is rejected outright. This is the guard
 * that keeps `local_base_url` and `hetzner_base_url` — which decide where the
 * server sends outbound requests — out of reach of the personal settings
 * endpoint. The default scope is admin, so a provider that forgets to declare
 * one fails closed.
 */
class ProviderSettingsService {
    private const APP_NAME = 'aiquila';

    /**
     * Live model lists come from an outbound HTTP call per provider. Rendering a
     * settings page used to make one such call for every registered provider on
     * every load; cache them and let the UI ask for a refresh explicitly.
     */
    private const MODEL_CACHE_TTL = 3600;

    /**
     * How long a failed live listing is remembered. Without this every page load
     * retries an endpoint that just refused us, which against a per-token
     * request budget (Hetzner: 100 per minute) keeps the key pinned at its ceiling and turns one
     * transient 429 into a permanent fallback. Short enough that a fixed key or
     * a recovered endpoint is picked up on its own; the Refresh models button
     * bypasses it outright.
     */
    private const MODEL_FAILURE_TTL = 60;

    /**
     * How long a provider status probe is reused. status() is deliberately
     * live-per-call (see its docblock), but the light is fetched once per card,
     * so an admin page holding five providers costs five /models calls on top of
     * the model lists. A throttle this short keeps a reload loop from exhausting
     * the request budget without letting a revoked key show green for long.
     */
    private const STATUS_THROTTLE_TTL = 30;

    /** Marker stored in place of a model list when the live call failed. */
    private const FAILURE_MARKER = ['__aiquila_failed' => true];

    public function __construct(
        private readonly AppSettings $config,
        private readonly CredentialService $credentials,
        private readonly ProviderAccessService $access,
        private readonly IUserManager $userManager,
        private readonly IGroupManager $groupManager,
        private readonly ICacheFactory $cacheFactory,
        private readonly LLMProviderFactory $providerFactory,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Describe a provider for the settings UI.
     *
     * @param bool $admin true for the admin page (all fields, admin values),
     *                    false for the personal page (user-writable fields only)
     * @return array<string, mixed>
     */
    public function describe(LLMProviderInterface $provider, ?string $userId, bool $admin, bool $refreshModels = false): array {
        $id = $provider->getId();
        $scopeUser = $admin ? null : $userId;
        $currentModel = $provider->getModel($scopeUser);
        $catalog = $this->modelCatalog($provider, $scopeUser, $refreshModels);
        $modelStatus = $catalog !== null
            ? $catalog->assess($currentModel)
            : ($provider instanceof ModelCatalogInterface ? $provider->assessUnlistedModel($currentModel) : null);

        $fields = [];
        foreach ($this->schemaFor($provider) as $field) {
            if (!$admin && !ProviderSettingsSchema::isUserWritable($field)) {
                continue;
            }
            $described = $this->describeField($field, $id, $userId, $admin, $provider, $refreshModels, $catalog);
            if (($field['options'] ?? null) === ProviderSettingsSchema::OPTIONS_MODELS
                || ($catalog === null && ($field['id'] ?? null) === 'model')) {
                $described = $this->withModelStatus($described, $provider, $catalog, $modelStatus);
            }
            $fields[] = $described;
        }

        $modelProfile = null;
        if ($provider instanceof ThinkingProfileInterface) {
            $modelProfile = $provider->getThinkingProfile($currentModel);
            $fields = array_map(fn(array $f) => $this->withModelWarning($f, $modelProfile), $fields);
        }

        return [
            'id' => $id,
            'label' => $provider->getLabel(),
            'configured' => $provider->isConfigured($admin ? null : $userId),
            'capabilities' => $provider->getCapabilities(),
            // Distinguishes a personal key from one inherited from the instance.
            'hasKey' => $this->credentials->hasApiKey(null, $id),
            'hasUserKey' => $userId !== null && $this->credentials->hasApiKey($userId, $id),
            'currentModel' => $currentModel,
            // Compatibility of currentModel from the live listing; null for
            // providers without capability metadata or when it failed.
            'modelStatus' => $modelStatus?->toArray(),
            // How thinking and effort behave on currentModel; null for
            // providers without per-model differences.
            'modelProfile' => $modelProfile,
            'fields' => $fields,
        ];
    }

    /**
     * Decorate the model field from the provider's catalog: per-option
     * compatibility for the picker, a warning when the model in use is a
     * problem, a quieter notice when it merely cannot be verified, and the
     * reason when the live list could not be fetched at all.
     *
     * A vision mismatch is appended too, since only the catalog knows whether
     * the model accepts images while the provider's settings decide whether
     * they are sent.
     *
     * @param array<string, mixed> $field
     * @return array<string, mixed>
     */
    private function withModelStatus(array $field, LLMProviderInterface $provider, ?ModelCatalog $catalog, ?ModelCompatibility $status): array {
        if ($catalog !== null && $catalog->isFailure()) {
            $field['listing_error'] = $catalog->failureMessage();
            // The built-in list can be short (a cloud platform knows only the
            // configured model), so typing an id must stay possible.
            $field['taggable'] = true;
            return $field;
        }

        if ($catalog !== null) {
            $details = [];
            foreach ($catalog->models as $model) {
                $details[$model->id] = $model->toArray();
            }
            // Hidden models (retired, aliases) are not options, but a
            // conversation pinned to one looks its verdict up here, so the
            // chat can say why it fails — or that it is fine.
            foreach ($catalog->hidden as $model) {
                $details[$model->id] = $model->toArray();
            }
            // The model in use gets its verdict even when the picker does not
            // list it (retired, missing), so its badge says why.
            if ($status !== null && !isset($details[$status->id])) {
                $details[$status->id] = $status->toArray();
            }
            $field['option_details'] = $details;
            // Free-typed ids stay allowed: a model often ships before the list
            // knows it. The value is only marked, never refused.
            $field['taggable'] = true;
        }

        if ($status === null) {
            return $field;
        }
        $visionSent = $provider->getCapabilities()['vision'];
        $mismatch = false;
        if ($status->vision === true && !$visionSent) {
            $status = $status->withNote(sprintf('%s accepts images, but this provider is set not to send them.', $status->id));
        } elseif ($status->vision === false && $visionSent && $status->isSelectable()) {
            $status = $status->withNote(sprintf('%s doesn\'t accept images, but this provider is set to send them, so requests with images will fail.', $status->id));
            $mismatch = true;
        }
        if ($status->message === '') {
            return $field;
        }
        // An "ok" model can still carry a remark (not loaded yet, images it
        // could take but is not sent), which is a notice; images sent to a
        // model that refuses them is something to fix, which is a warning.
        if ($status->isWarning() || $mismatch) {
            $field['warning'] = $status->message;
        } else {
            $field['notice'] = $status->message;
        }
        return $field;
    }

    /**
     * Flag a thinking or effort value the current model cannot honour, so the
     * card says so instead of the request silently doing something else.
     *
     * @param array<string, mixed> $field described field (value / inherited filled in)
     * @param array{model: string, thinking: string, can_disable: bool, off_max_effort: string|null, efforts: list<string>, default_effort: string|null} $profile
     * @return array<string, mixed>
     */
    private function withModelWarning(array $field, array $profile): array {
        $value = $field['value'] ?? null;
        if (($value === null || $value === '') && isset($field['inherited'])) {
            $value = $field['inherited'];
        }
        if (!is_string($value) || $value === '') {
            return $field;
        }
        $model = $profile['model'];

        if (in_array($field['id'] ?? null, ['thinking', 'task_thinking'], true) && $value === 'off') {
            if (!$profile['can_disable']) {
                $field['warning'] = sprintf('%s always thinks, so "off" has no effect on it. Lower the effort to make it cheaper.', $model);
            } elseif ($profile['off_max_effort'] !== null) {
                $field['warning'] = sprintf('With thinking off, %s runs at most at effort "%s"; a higher effort is lowered to it.', $model, $profile['off_max_effort']);
            }
        }

        if (in_array($field['id'] ?? null, ['effort', 'task_effort'], true) && !in_array($value, $profile['efforts'], true)) {
            $field['warning'] = $profile['efforts'] === []
                ? sprintf('%s has no effort setting; this value is ignored.', $model)
                : sprintf('%s does not accept "%s"; its default "%s" is used instead.', $model, $value, (string)$profile['default_effort']);
        }

        return $field;
    }

    /**
     * Apply a set of `{fieldId: value}` updates in user scope.
     *
     * An empty string clears the user override so the instance default applies
     * again — the same convention SettingsController::save() already uses.
     *
     * @param array<string, mixed> $values
     * @return list<string> ids of fields that were rejected (unknown or not user-writable)
     * @throws \InvalidArgumentException when a submitted value fails validation
     */
    public function writeUser(LLMProviderInterface $provider, string $userId, array $values): array {
        $schema = $this->indexSchema($provider);
        $rejected = [];
        $plan = [];

        // Validate and encode everything before writing anything, so a bad value
        // in one field cannot leave the rest half-applied.
        foreach ($values as $fieldId => $value) {
            $field = $schema[$fieldId] ?? null;
            if ($field === null || !ProviderSettingsSchema::isUserWritable($field)) {
                $rejected[] = (string)$fieldId;
                continue;
            }

            if (!empty($field['sensitive'])) {
                // Named secrets are instance-scope by construction, so they can
                // never be user-writable and never reach this branch.
                $plan[] = ['key' => null, 'value' => (string)$value];
                continue;
            }

            $key = $field['user_key'] ?? null;
            if ($key === null) {
                // Declared user-writable but with no user-scope key to write to.
                $rejected[] = (string)$fieldId;
                continue;
            }

            $plan[] = ['key' => $key, 'value' => $this->encode($field, $value)];
        }

        foreach ($plan as $write) {
            if ($write['key'] === null) {
                $this->writeApiKey($provider->getId(), $userId, $write['value']);
                continue;
            }
            // '' clears the override so the instance default applies again.
            if ($write['value'] === '') {
                $this->config->deleteUserValue($userId, self::APP_NAME, $write['key']);
            } else {
                $this->config->setUserValue($userId, self::APP_NAME, $write['key'], $write['value']);
            }
        }

        $this->logWrite($provider->getId(), 'user', $plan, $rejected, $userId);

        return $rejected;
    }

    /**
     * Apply a set of `{fieldId: value}` updates in admin scope.
     *
     * @param array<string, mixed> $values
     * @return list<string> ids of fields that were rejected
     * @throws \InvalidArgumentException when a submitted value fails validation
     */
    public function writeAdmin(LLMProviderInterface $provider, array $values): array {
        $schema = $this->indexSchema($provider);
        $rejected = [];
        $plan = [];
        /** @var array<string, list<string>> $accessLists */
        $accessLists = [];

        foreach ($values as $fieldId => $value) {
            $field = $schema[$fieldId] ?? null;
            if ($field === null || !ProviderSettingsSchema::isAdminWritable($field)) {
                $rejected[] = (string)$fieldId;
                continue;
            }

            if (!empty($field['sensitive'])) {
                $secret = $field['secret'] ?? null;
                if ($secret !== null) {
                    // Validated before anything is written, like every other
                    // field — an unparsable header block must not be stored.
                    $this->validateFormat($field, (string)$value);
                    $plan[] = ['key' => null, 'secret' => (string)$secret, 'value' => (string)$value];
                    continue;
                }
                $plan[] = ['key' => null, 'value' => (string)$value];
                continue;
            }

            if (($field['storage'] ?? null) === ProviderSettingsSchema::STORAGE_ACCESS) {
                $accessLists[(string)$fieldId] = $this->principalIds($field, $value);
                continue;
            }

            $key = $field['key'] ?? null;
            if ($key === null) {
                $rejected[] = (string)$fieldId;
                continue;
            }

            $plan[] = ['key' => $key, 'value' => $this->encode($field, $value)];
        }

        foreach ($plan as $write) {
            if ($write['key'] === null) {
                if (isset($write['secret'])) {
                    $this->writeSecret($write['secret'], $write['value']);
                    continue;
                }
                $this->writeApiKey($provider->getId(), null, $write['value']);
                continue;
            }
            $this->config->setAppValue(self::APP_NAME, $write['key'], $write['value']);
        }

        if ($accessLists !== []) {
            $this->access->setLists($provider->getId(), $accessLists);
        }

        // An endpoint or key change invalidates whatever model list we cached.
        $this->forgetModels($provider->getId());

        $this->logWrite($provider->getId(), 'admin', $plan, $rejected, null);

        return $rejected;
    }

    /**
     * Model list for a provider: the live listing when available, otherwise the
     * static registry. Cached for MODEL_CACHE_TTL unless $refresh is set.
     *
     * @return list<string>
     */
    public function listModels(LLMProviderInterface $provider, ?string $userId, bool $refresh = false): array {
        $catalog = $this->modelCatalog($provider, $userId, $refresh);
        if ($catalog !== null) {
            $ids = $catalog->ids();
            return $ids !== [] ? $ids : $this->staticModels($provider);
        }

        $cache = $this->modelCache($provider->getId());
        $cacheKey = $this->credentialScope($provider->getId(), $userId);

        if (!$refresh) {
            $cached = $cache->get($cacheKey);
            if ($cached === self::FAILURE_MARKER) {
                return $this->staticModels($provider);
            }
            if (is_array($cached)) {
                return array_values($cached);
            }
        }

        $models = $provider->listModels($userId);
        if ($models === null || $models === []) {
            $this->logger->warning('AIquila: no live model list from ' . $provider->getId() . ', using the static registry', [
                'provider' => $provider->getId(),
            ]);
            // The fallback itself is never cached — it is static anyway — but
            // the *failure* is, briefly, so a dead or rate-limiting endpoint is
            // not re-asked on every page load.
            $cache->set($cacheKey, self::FAILURE_MARKER, self::MODEL_FAILURE_TTL);
            return $this->staticModels($provider);
        }

        $cache->set($cacheKey, $models, self::MODEL_CACHE_TTL);
        return $models;
    }

    /**
     * The provider's model catalog, for providers that implement
     * ModelCatalogInterface; null for the rest.
     *
     * Cached beside the plain lists and on the same terms: MODEL_CACHE_TTL on
     * success, MODEL_FAILURE_TTL on failure — the failure is kept, with its
     * reason, so the card can say why it shows the built-in list without
     * asking a dead endpoint again on every page load.
     */
    public function modelCatalog(LLMProviderInterface $provider, ?string $userId, bool $refresh = false): ?ModelCatalog {
        if (!$provider instanceof ModelCatalogInterface) {
            return null;
        }
        $cache = $this->modelCache($provider->getId());
        $cacheKey = 'catalog-' . $this->credentialScope($provider->getId(), $userId);

        if (!$refresh) {
            $cached = ModelCatalog::fromArray($cache->get($cacheKey));
            if ($cached !== null) {
                return $cached;
            }
        }

        $catalog = $provider->fetchModelCatalog($userId);
        if ($catalog === null) {
            // Nothing to list on this platform or with this credential type;
            // nothing was requested either, so there is nothing to cache.
            return null;
        }
        if ($catalog->isFailure()) {
            $this->logger->warning('AIquila: no live model list from ' . $provider->getId() . ', using the static registry: ' . $catalog->error, [
                'provider' => $provider->getId(),
            ]);
        }
        $cache->set($cacheKey, $catalog->toArray(), $catalog->isFailure() ? self::MODEL_FAILURE_TTL : self::MODEL_CACHE_TTL);
        return $catalog;
    }

    /**
     * Which credential a model list was fetched with, and therefore who may be
     * served it from cache.
     *
     * A user with a personal key talks to the provider as themselves and can see
     * a different line-up (or a working endpoint where the instance key is
     * revoked), so their list must not be handed to anyone else. Everyone
     * falling back to the instance key shares one entry.
     */
    private function credentialScope(string $providerId, ?string $userId): string {
        if ($userId !== null && $this->credentials->hasApiKey($userId, $providerId)) {
            return 'user-' . $userId;
        }
        return 'instance';
    }

    /**
     * One cache namespace per provider, so forgetModels() can drop every scope
     * of a single provider with clear() — ISimpleCache cannot enumerate or glob
     * keys, and an admin changing a key must not leave other users' entries
     * pointing at the old endpoint.
     */
    private function modelCache(string $providerId): \OCP\ICache {
        return $this->cacheFactory->createDistributed('aiquila-models-' . $providerId);
    }

    /**
     * Live health of one provider, for the status light on its settings card.
     *
     * Near enough to uncached: the light is fetched lazily per card, and a stale
     * green after a key was revoked would be worse than no light at all. The
     * probe is a single /models call, the cheapest thing a provider answers, but
     * one per card still adds up against a per-token request budget, so
     * the result is held for STATUS_THROTTLE_TTL. That is short enough that a
     * revoked key goes red almost immediately, while a reload loop can no longer
     * spend the whole request budget on status lights.
     *
     * @param bool $admin true to probe the instance configuration, false to
     *                    probe what this user actually gets (personal key or
     *                    inherited instance key)
     * @return array{providerId: string, state: string, reason: string, message: string, model: string}
     */
    public function status(LLMProviderInterface $provider, ?string $userId, bool $admin): array {
        $id = $provider->getId();

        $cache = $this->modelCache($id);
        $throttleKey = 'status-' . ($admin ? 'admin' : $this->credentialScope($id, $userId));
        $throttled = $cache->get($throttleKey);
        if (is_array($throttled) && isset($throttled['state'])) {
            /** @var array{state: string, reason: string, message: string, model: string} $throttled */
            return ['providerId' => $id] + $throttled;
        }

        $result = $provider->probe($admin ? null : $userId);
        $cache->set($throttleKey, $result, self::STATUS_THROTTLE_TTL);

        $context = [
            'provider' => $id,
            'reason' => $result['reason'],
            'scope' => $admin ? 'admin' : 'user',
            'model' => $result['model'],
        ];
        // A red or orange light always has a log line explaining it; a green one
        // stays at debug so a settings page full of healthy providers does not
        // fill the log.
        match ($result['state']) {
            ProviderProbe::STATE_ERROR => $this->logger->warning('AIquila: provider status ' . $id . ' is unhealthy: ' . $result['message'], $context),
            ProviderProbe::STATE_DEGRADED => $this->logger->info('AIquila: provider status ' . $id . ' is degraded: ' . $result['message'], $context),
            default => $this->logger->debug('AIquila: provider status ' . $id . ' is ' . $result['state'], $context),
        };

        return ['providerId' => $id] + $result;
    }

    /** Drop the cached model list for a provider (or all of them). */
    public function forgetModels(?string $providerId = null): void {
        if ($providerId !== null) {
            $this->modelCache($providerId)->clear();
            return;
        }
        foreach ($this->knownProviderIds() as $id) {
            $this->modelCache($id)->clear();
        }
    }

    /**
     * Provider ids whose caches forgetModels(null) has to sweep. Each provider
     * owns a cache namespace, so the sweep needs the registry rather than being
     * able to clear one shared bucket.
     *
     * @return list<string>
     */
    private function knownProviderIds(): array {
        return $this->providerFactory->getProviderIds();
    }

    // ── Internals ───────────────────────────────────────────────────────────

    /**
     * Record which fields a settings save touched. Values are deliberately
     * absent: a plan entry with a null key is an API key, and even the
     * non-sensitive ones can carry endpoint URLs an admin would not expect in
     * the log. A rejection is logged at warning level because it means the UI
     * offered a field the scope rules refuse — either a schema bug or an
     * attempt to write an admin-only field from the personal page.
     *
     * @param list<array{key: ?string, secret?: string, value: string}> $plan
     * @param list<string> $rejected
     */
    private function logWrite(string $providerId, string $scope, array $plan, array $rejected, ?string $userId): void {
        $written = [];
        foreach ($plan as $write) {
            $written[] = $write['key'] ?? ($write['secret'] ?? 'api_key');
        }

        $context = ['provider' => $providerId, 'scope' => $scope, 'fields' => $written];
        if ($userId !== null) {
            $context['user'] = $userId;
        }

        if ($written !== []) {
            $this->logger->info('AIquila: ' . $scope . ' settings saved for ' . $providerId, $context);
        }

        if ($rejected !== []) {
            $this->logger->warning('AIquila: rejected out-of-scope fields for ' . $providerId, $context + ['rejected' => $rejected]);
        }
    }

    /** @return array<string, array<string, mixed>> */
    private function indexSchema(LLMProviderInterface $provider): array {
        $indexed = [];
        foreach ($this->schemaFor($provider) as $field) {
            $indexed[$field['id']] = $field;
        }
        return $indexed;
    }

    /**
     * The provider's own schema plus the access lists every provider carries.
     *
     * Appending here rather than in each provider's getSettingsSchema() means
     * access control cannot be forgotten when a provider is added, and the four
     * descriptors exist in exactly one place.
     *
     * @return list<array<string, mixed>>
     */
    private function schemaFor(LLMProviderInterface $provider): array {
        return array_merge(
            $provider->getSettingsSchema(),
            ProviderSettingsSchema::accessLists(),
        );
    }

    /**
     * A descriptor plus its current value. Sensitive fields never carry a value
     * — only `hasValue`, so the UI can say "configured" without the key leaving
     * the credential manager.
     */
    private function describeField(
        array $field,
        string $providerId,
        ?string $userId,
        bool $admin,
        LLMProviderInterface $provider,
        bool $refreshModels,
        ?ModelCatalog $catalog = null,
    ): array {
        $out = $field;

        if (($field['options'] ?? null) === ProviderSettingsSchema::OPTIONS_MODELS) {
            // describe() already fetched the catalog; asking again would
            // refetch it a second time on a refresh.
            $ids = $catalog?->ids() ?? [];
            $out['options'] = $catalog !== null
                ? ($ids !== [] ? $ids : $this->staticModels($provider))
                : $this->listModels($provider, $admin ? null : $userId, $refreshModels);
        }

        // Access lists live in their own table, not app config, and only ever have
        // an instance value — there is no user scope to inherit from.
        if (($field['storage'] ?? null) === ProviderSettingsSchema::STORAGE_ACCESS) {
            $out['options'] = [];
            $out['value'] = $this->access->getLists($providerId)[$field['id']] ?? [];
            return $out;
        }

        if (!empty($field['sensitive'])) {
            $secret = $field['secret'] ?? null;
            $out['hasValue'] = $secret !== null
                ? ($admin && $this->credentials->hasSecret((string)$secret))
                : ($admin
                    ? $this->credentials->hasApiKey(null, $providerId)
                    : ($userId !== null && $this->credentials->hasApiKey($userId, $providerId)));
            unset($out['value']);
            return $out;
        }

        $out['value'] = $admin
            ? $this->readAdmin($field)
            : $this->readUser($field, $userId);

        // The personal page shows what it would inherit when nothing is set.
        if (!$admin) {
            $out['inherited'] = $this->readAdmin($field);
        }

        return $out;
    }

    private function readAdmin(array $field): mixed {
        $key = $field['key'] ?? null;
        if ($key === null) {
            return $field['default'] ?? '';
        }
        $raw = $this->config->getAppValue(self::APP_NAME, $key, $this->encodeDefault($field));
        return $this->decode($field, $raw);
    }

    private function readUser(array $field, ?string $userId): mixed {
        $key = $field['user_key'] ?? null;
        if ($key === null || $userId === null) {
            return $field['type'] === ProviderSettingsSchema::TYPE_CHECKBOX ? null : '';
        }
        $raw = $this->config->getUserValue($userId, self::APP_NAME, $key, '');
        // '' means "not set — follow the instance default", which the UI renders
        // as an empty picker rather than as a false checkbox.
        return $raw === '' ? '' : $this->decode($field, $raw);
    }

    /**
     * A named secret, cleared when submitted empty — the same convention the
     * API key uses, so "wipe this field and save" removes the credential
     * instead of storing an empty string.
     */
    private function writeSecret(string $name, #[\SensitiveParameter] string $value): void {
        if ($value === '') {
            $this->credentials->deleteSecret($name);
            return;
        }
        $this->credentials->setSecret($name, $value);
    }

    private function writeApiKey(string $providerId, ?string $userId, #[\SensitiveParameter] string $value): void {
        if ($value === '') {
            $this->credentials->deleteApiKey($userId, $providerId);
            return;
        }
        $this->credentials->setApiKey($userId, $value, $providerId);
        // A new key can unlock a different model list.
        $this->forgetModels($providerId);
    }

    /**
     * Validate a submitted principal list.
     *
     * Every id must name an account or group that exists right now. Storing an
     * id that does not resolve would be a silent trap: an allow-list entry for a
     * typo'd uid looks like access was granted while granting nothing, and a
     * block-list entry for a group that is later created would start denying
     * people nobody deliberately denied.
     *
     * @return list<string>
     * @throws \InvalidArgumentException when an id does not resolve
     */
    private function principalIds(array $field, mixed $value): array {
        if ($value === '' || $value === null) {
            return [];
        }
        if (!is_array($value)) {
            throw new \InvalidArgumentException(($field['title'] ?? $field['id']) . ': expected a list.');
        }

        $isGroup = ($field['principal_type'] ?? ProviderSettingsSchema::PRINCIPAL_USER)
            === ProviderSettingsSchema::PRINCIPAL_GROUP;

        $ids = [];
        foreach ($value as $entry) {
            // NcSelect hands back either the reduced id or the whole option.
            $id = is_array($entry) ? (string)($entry['id'] ?? '') : (string)$entry;
            $id = trim($id);
            if ($id === '') {
                continue;
            }
            $exists = $isGroup
                ? $this->groupManager->groupExists($id)
                : $this->userManager->userExists($id);
            if (!$exists) {
                throw new \InvalidArgumentException(
                    ($field['title'] ?? $field['id']) . ': no such ' . ($isGroup ? 'group' : 'user') . ' "' . $id . '".'
                );
            }
            $ids[] = $id;
        }

        return array_values(array_unique($ids));
    }

    /**
     * Turn a submitted value into its stored string form.
     *
     * @throws \InvalidArgumentException when the value is not valid for the field
     */
    private function encode(array $field, mixed $value): string {
        if (($field['type'] ?? '') === ProviderSettingsSchema::TYPE_CHECKBOX) {
            if ($value === '' || $value === null) {
                return '';
            }
            $on = $value === true || $value === 1 || $value === '1' || $value === 'yes' || $value === 'true';
            return ($field['storage'] ?? ProviderSettingsSchema::STORAGE_YESNO) === ProviderSettingsSchema::STORAGE_BOOL
                ? ($on ? 'true' : 'false')
                : ($on ? 'yes' : 'no');
        }
        $string = trim((string)$value);

        if (($field['type'] ?? '') === ProviderSettingsSchema::TYPE_URL && $string !== '') {
            $scheme = strtolower((string)parse_url($string, PHP_URL_SCHEME));
            if (($scheme !== 'http' && $scheme !== 'https') || parse_url($string, PHP_URL_HOST) === null) {
                throw new \InvalidArgumentException(
                    ($field['title'] ?? $field['id']) . ': enter a full http:// or https:// URL, for example http://localhost:11434'
                );
            }
        }

        if (($field['type'] ?? '') === ProviderSettingsSchema::TYPE_NUMBER && $string !== '') {
            if (!ctype_digit($string) || (int)$string <= 0) {
                throw new \InvalidArgumentException(($field['title'] ?? $field['id']) . ': enter a positive whole number.');
            }
        }

        $this->validateFormat($field, $string);

        // A select may only receive one of the values it offered. `options` is
        // '@models' at this point for model fields, whose valid set is whatever
        // the provider currently serves — those are checked by the provider on
        // use, not here, since the live list can lag behind reality.
        $options = $field['options'] ?? null;
        if (($field['type'] ?? '') === ProviderSettingsSchema::TYPE_SELECT
            && is_array($options)
            && !in_array($string, $options, true)
        ) {
            throw new \InvalidArgumentException(($field['title'] ?? $field['id']) . ': not one of the allowed values.');
        }

        return $string;
    }

    /**
     * Apply the descriptor's `format` rule, if any. Empty always passes: an
     * empty value means the field is unset, and the caller decides whether that
     * is allowed.
     *
     * @throws \InvalidArgumentException
     */
    private function validateFormat(array $field, string $value): void {
        $format = $field['format'] ?? null;
        if ($format === null || $value === '') {
            return;
        }
        $label = (string)($field['title'] ?? $field['id']);

        try {
            match ($format) {
                ProviderSettingsSchema::FORMAT_HEADER_NAME => HeaderSpec::requireName($value),
                ProviderSettingsSchema::FORMAT_HEADERS => HeaderSpec::parse($value),
                ProviderSettingsSchema::FORMAT_FILE_PATH => $this->requireReadableFile($value),
                ProviderSettingsSchema::FORMAT_AWS_REGION => CloudEndpoints::requireAwsRegion($value),
                ProviderSettingsSchema::FORMAT_GCP_LOCATION => CloudEndpoints::requireGcpLocation($value),
                ProviderSettingsSchema::FORMAT_GCP_PROJECT => CloudEndpoints::requireGcpProject($value),
                ProviderSettingsSchema::FORMAT_AZURE_RESOURCE => CloudEndpoints::requireAzureResource($value),
                ProviderSettingsSchema::FORMAT_WORKSPACE_ID => CloudEndpoints::requireWorkspaceId($value),
                ProviderSettingsSchema::FORMAT_MODEL_ID => CloudEndpoints::requireModelId($value),
                ProviderSettingsSchema::FORMAT_JSON_OBJECT => $this->requireJsonObject($value),
                default => null,
            };
        } catch (\InvalidArgumentException $e) {
            throw new \InvalidArgumentException($label . ': ' . $e->getMessage());
        }
    }

    /**
     * Certificate material is given as a path on the server rather than
     * uploaded, so a typo would otherwise surface as an opaque TLS failure at
     * request time. Checked here as the web-server user, which is exactly who
     * has to read it later.
     *
     * @throws \InvalidArgumentException
     */
    private function requireReadableFile(string $path): void {
        if (!str_starts_with($path, '/')) {
            throw new \InvalidArgumentException('enter an absolute path, for example /etc/ssl/certs/internal-ca.pem.');
        }
        if (!is_file($path) || !is_readable($path)) {
            throw new \InvalidArgumentException(
                '"' . $path . '" does not exist or is not readable by the web server. In Docker it must be mounted into the container.'
            );
        }
    }

    /** @throws \InvalidArgumentException */
    private function requireJsonObject(string $value): void {
        if (!is_array(json_decode($value, true)) || !str_starts_with(ltrim($value), '{')) {
            throw new \InvalidArgumentException('paste the whole JSON key file.');
        }
    }

    /** Turn a stored string back into the type the UI expects. */
    private function decode(array $field, string $raw): mixed {
        if (($field['type'] ?? '') === ProviderSettingsSchema::TYPE_CHECKBOX) {
            return in_array($raw, ['yes', 'true', '1'], true);
        }
        return $raw;
    }

    private function encodeDefault(array $field): string {
        $default = $field['default'] ?? '';
        if (($field['type'] ?? '') === ProviderSettingsSchema::TYPE_CHECKBOX) {
            return $this->encode($field, $default);
        }
        return (string)$default;
    }

    /**
     * Static registry fallback, used when the live listing is unavailable
     * (no key yet, endpoint down, provider without a /models route).
     *
     * @return list<string>
     */
    private function staticModels(LLMProviderInterface $provider): array {
        $models = match ($provider->getId()) {
            // Claude Platform on AWS / Google Cloud use the first-party IDs.
            'anthropic', 'claude_aws', 'claude_gcp' => \OCA\AIquila\Service\ClaudeModels::getAllModels(),
            'mistral' => \OCA\AIquila\Service\MistralModels::getAllModels(),
            'deepseek' => \OCA\AIquila\Service\DeepSeekModels::getAllModels(),
            'hetzner' => \OCA\AIquila\Service\HetznerModels::getAllModels(),
            // Local model tags are arbitrary; the configured one is all we know.
            default => [$provider->getModel()],
        };
        return array_values(array_filter($models, static fn ($m) => is_string($m) && $m !== ''));
    }
}
