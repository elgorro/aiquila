<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method string getDisplayName()
 * @method void setDisplayName(string $displayName)
 * @method string getUrl()
 * @method void setUrl(string $url)
 * @method string getAuthType()
 * @method void setAuthType(string $authType)
 * @method string|null getAuthToken()
 * @method void setAuthToken(?string $authToken)
 * @method string|null getLastStatus()
 * @method void setLastStatus(?string $lastStatus)
 * @method string|null getLastError()
 * @method void setLastError(?string $lastError)
 * @method int|null getToolCount()
 * @method void setToolCount(?int $toolCount)
 * @method int|null getLastConnectedAt()
 * @method void setLastConnectedAt(?int $lastConnectedAt)
 * @method int|null getStatusSince()
 * @method void setStatusSince(?int $statusSince)
 * @method int|null getLastCheckedAt()
 * @method void setLastCheckedAt(?int $lastCheckedAt)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 * @method int getUpdatedAt()
 * @method void setUpdatedAt(int $updatedAt)
 * @method string|null getOauthClientId()
 * @method void setOauthClientId(?string $oauthClientId)
 * @method string|null getOauthAccessToken()
 * @method void setOauthAccessToken(?string $oauthAccessToken)
 * @method string|null getOauthRefreshToken()
 * @method void setOauthRefreshToken(?string $oauthRefreshToken)
 * @method int|null getOauthTokenExpiresAt()
 * @method void setOauthTokenExpiresAt(?int $oauthTokenExpiresAt)
 * @method string|null getOauthCodeVerifier()
 * @method void setOauthCodeVerifier(?string $oauthCodeVerifier)
 * @method string|null getOauthState()
 * @method void setOauthState(?string $oauthState)
 * @method string|null getOauthMetadata()
 * @method void setOauthMetadata(?string $oauthMetadata)
 * @method string|null getOauthRegistrationToken()
 * @method void setOauthRegistrationToken(?string $oauthRegistrationToken)
 * @method string|null getOauthStaticClientId()
 * @method void setOauthStaticClientId(?string $oauthStaticClientId)
 * @method string|null getOauthStaticClientSecret()
 * @method void setOauthStaticClientSecret(?string $oauthStaticClientSecret)
 * @method string|null getOauthClientIssuer()
 * @method void setOauthClientIssuer(?string $oauthClientIssuer)
 * @method string|null getOauthResourceMetadata()
 * @method void setOauthResourceMetadata(?string $oauthResourceMetadata)
 * @method string|null getOauthScope()
 * @method void setOauthScope(?string $oauthScope)
 * @method string|null getOauthFlowIssuer()
 * @method void setOauthFlowIssuer(?string $oauthFlowIssuer)
 * @method bool|null getOauthFlowIssRequired()
 * @method void setOauthFlowIssRequired(?bool $oauthFlowIssRequired)
 */
class McpServer extends Entity {
    use InsertsFullRow;

    protected string $displayName = '';
    protected string $url = '';
    protected string $authType = 'none';
    protected ?string $authToken = null;
    protected int $isEnabled = 1;
    protected ?string $lastStatus = null;
    protected ?string $lastError = null;
    protected ?int $toolCount = null;
    protected ?int $lastConnectedAt = null;
    protected ?int $statusSince = null;
    protected ?int $lastCheckedAt = null;
    protected int $createdAt = 0;
    protected int $updatedAt = 0;
    protected ?string $oauthClientId = null;
    protected ?string $oauthAccessToken = null;
    protected ?string $oauthRefreshToken = null;
    protected ?int $oauthTokenExpiresAt = null;
    protected ?string $oauthCodeVerifier = null;
    protected ?string $oauthState = null;
    protected ?string $oauthMetadata = null;
    protected ?string $oauthRegistrationToken = null;
    protected ?string $oauthStaticClientId = null;
    protected ?string $oauthStaticClientSecret = null;
    protected ?string $oauthClientIssuer = null;
    protected ?string $oauthResourceMetadata = null;
    protected ?string $oauthScope = null;
    protected ?string $oauthFlowIssuer = null;
    protected ?bool $oauthFlowIssRequired = null;

    public function __construct() {
        $this->addType('displayName', 'string');
        $this->addType('url', 'string');
        $this->addType('authType', 'string');
        $this->addType('authToken', 'string');
        $this->addType('isEnabled', 'integer');
        $this->addType('lastStatus', 'string');
        $this->addType('lastError', 'string');
        $this->addType('toolCount', 'integer');
        $this->addType('lastConnectedAt', 'integer');
        $this->addType('statusSince', 'integer');
        $this->addType('lastCheckedAt', 'integer');
        $this->addType('createdAt', 'integer');
        $this->addType('updatedAt', 'integer');
        $this->addType('oauthClientId', 'string');
        $this->addType('oauthAccessToken', 'string');
        $this->addType('oauthRefreshToken', 'string');
        $this->addType('oauthTokenExpiresAt', 'integer');
        $this->addType('oauthCodeVerifier', 'string');
        $this->addType('oauthState', 'string');
        $this->addType('oauthMetadata', 'string');
        $this->addType('oauthRegistrationToken', 'string');
        $this->addType('oauthStaticClientId', 'string');
        $this->addType('oauthStaticClientSecret', 'string');
        $this->addType('oauthClientIssuer', 'string');
        $this->addType('oauthResourceMetadata', 'string');
        $this->addType('oauthScope', 'string');
        $this->addType('oauthFlowIssuer', 'string');
        $this->addType('oauthFlowIssRequired', 'boolean');
        $this->markFieldsForInsert();
    }

    public function getIsEnabled(): bool {
        return $this->isEnabled === 1;
    }

    public function setIsEnabled(bool $isEnabled): void {
        $intValue = $isEnabled ? 1 : 0;
        if ($this->isEnabled !== $intValue) {
            $this->isEnabled = $intValue;
            $this->markFieldUpdated('isEnabled');
        }
    }
}
