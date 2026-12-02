<?php declare(strict_types=1);

namespace PostFinanceCheckoutPayment\Core\Settings\Struct;

use Shopware\Core\Framework\Struct\Struct;
use PostFinanceCheckout\Sdk\ApiClient;
use PostFinanceCheckoutPayment\Core\Settings\Options\Integration;

/**
 * Class Settings
 *
 * @package PostFinanceCheckoutPayment\Core\Settings\Struct
 */
class Settings extends Struct {

	/**
	 * @var \PostFinanceCheckout\Sdk\ApiClient
	 */
	protected $apiClient;

	/**
	 * @var \Closure(Settings): ApiClient|null
	 */
	protected $apiClientFactory;

	/**
	 * Application Key
	 *
	 * @var string
	 */
	protected $applicationKey;

	/**
	 * Enable emails
	 *
	 * @var bool
	 */
	protected $emailEnabled = true;

	/**
	 * Preferred integration
	 *
	 * @var string
	 */
	protected $integration = Integration::PAYMENT_PAGE;

	/**
	 * Enforce line item consistency
	 *
	 * @var bool
	 */
	protected $lineItemConsistencyEnabled = true;

	/**
	 * Enable storefront invoice download
	 *
	 * @var bool
	 */
	protected $storefrontInvoiceDownloadEnabled = true;

	/**
	 * Space Id
	 *
	 * @var int
	 */
	protected $spaceId;

	/**
	 * Space View Id
	 *
	 * @var ?int
	 */
	protected $spaceViewId;

	/**
	 * Enable webhooks update
	 *
	 * @var bool
	 */
	protected $webhooksUpdate = true;

	/**
	 * Enable payments update
	 *
	 * @var bool
	 */
	protected $paymentsUpdate = true;

	/**
	 * Keep failed payments order open
	 *
	 * @var bool
	 */
	protected $keepFailedPaymentsOrderOpen;

	/**
	 * GDPR mode: no customer data is sent to the portal before the order is placed.
	 *
	 * @var bool
	 */
	protected $gdprModeEnabled = false;

	/**
	 * User id
	 *
	 * @var int
	 */
	protected $userId;

	/**
	 * Product custom field names that are transmitted as line item attributes.
	 * Stored as an array of field names (admin multi select) or a
	 * comma-separated string. Empty means no custom fields are transmitted.
	 *
	 * @var array|string|null
	 */
	protected $productCustomFieldsAllowList;

	/**
	 * @return bool
	 */
	public function isEmailEnabled(): bool
	{
		return boolval($this->emailEnabled);
	}

	/**
	 * @param bool $emailEnabled
	 */
	public function setEmailEnabled(bool $emailEnabled): void
	{
		$this->emailEnabled = $emailEnabled;
	}


	/**
	 * @return string
	 */
	public function getIntegration(): string
	{
		return strval($this->integration);
	}

	/**
	 * @param string $integration
	 */
	public function setIntegration(string $integration): void
	{
		$this->integration = $integration;
	}

	/**
	 * @return bool
	 */
	public function isLineItemConsistencyEnabled(): bool
	{
		return boolval($this->lineItemConsistencyEnabled);
	}

	/**
	 * @param bool $lineItemConsistencyEnabled
	 */
	public function setLineItemConsistencyEnabled(bool $lineItemConsistencyEnabled): void
	{
		$this->lineItemConsistencyEnabled = $lineItemConsistencyEnabled;
	}

	/**
	 * @return bool
	 */
	public function isStorefrontInvoiceDownloadEnabled(): bool
	{
		return boolval($this->storefrontInvoiceDownloadEnabled);
	}

	/**
	 * @param bool $storefrontInvoiceDownloadEnabled
	 */
	public function setStorefrontInvoiceDownloadEnabled(bool $storefrontInvoiceDownloadEnabled): void
	{
		$this->storefrontInvoiceDownloadEnabled = $storefrontInvoiceDownloadEnabled;
	}

	/**
	 * @return int
	 */
	public function getSpaceId(): int
	{
		return intval($this->spaceId);
	}

	/**
	 * @param int $spaceId
	 */
	public function setSpaceId(int $spaceId): void
	{
		$this->spaceId = $spaceId;
	}

	/**
	 * @return int|null
	 */
	public function getSpaceViewId(): ?int
	{
		if (!empty($this->spaceViewId) && is_numeric($this->spaceViewId)) {
			return intval($this->spaceViewId);
		}

		return null;
	}

	/**
	 * @param int $spaceViewId
	 */
	public function setSpaceViewId(int $spaceViewId): void
	{
		$this->spaceViewId = $spaceViewId;
	}

	/**
	 * @return bool
	 */
	public function isWebhooksUpdateEnabled(): bool
	{
		return boolval($this->webhooksUpdate);
	}

	/**
	 * @param int $spaceViewId
	 */
	public function setKeepFailedPaymentsOrderOpen(int $keepFailedPaymentsOrderOpen): void
	{
		$this->keepFailedPaymentsOrderOpen = $keepFailedPaymentsOrderOpen;
	}

	/**
	 * @return bool
	 */
	public function isKeepFailedPaymentsOrderOpen(): bool
	{
		return boolval($this->keepFailedPaymentsOrderOpen);
	}

	/**
	 * @return bool
	 */
	public function isGdprModeEnabled(): bool
	{
		return boolval($this->gdprModeEnabled);
	}

	/**
	 * @param bool $gdprModeEnabled
	 */
	public function setGdprModeEnabled(bool $gdprModeEnabled): void
	{
		$this->gdprModeEnabled = $gdprModeEnabled;
	}

	/**
	 * @param bool $webhooksUpdate
	 */
	public function setWebhooksEnabled(bool $webhooksUpdate): void
	{
		$this->webhooksUpdate = $webhooksUpdate;
	}

	/**
	 * @return bool
	 */
	public function isPaymentsUpdateEnabled(): bool
	{
		return boolval($this->paymentsUpdate);
	}

	/**
	 * @param bool $paymentsUpdate
	 */
	public function setPaymentsEnabled(bool $paymentsUpdate): void
	{
		$this->paymentsUpdate = $paymentsUpdate;
	}

	/**
	 * Get SDK ApiClient
	 *
	 * @return \PostFinanceCheckout\Sdk\ApiClient
	 */
	public function getApiClient(): ApiClient
	{
		if (is_null($this->apiClient)) {
			if (is_null($this->apiClientFactory)) {
				throw new \LogicException('Settings have no API client factory. Get them from SettingsService::getSettings().');
			}
			$this->apiClient = ($this->apiClientFactory)($this);
		}
		return $this->apiClient;
	}

	/**
	 * Sets the function that creates the SDK ApiClient for these settings.
	 *
	 * @param \Closure(Settings): ApiClient $apiClientFactory
	 */
	public function setApiClientFactory(\Closure $apiClientFactory): void
	{
		$this->apiClientFactory = $apiClientFactory;
	}

	/**
	 * @return int
	 */
	public function getUserId(): int
	{
		return intval($this->userId);
	}

	/**
	 * @param int $userId
	 */
	public function setUserId(int $userId): void
	{
		$this->userId = $userId;
	}

	/**
	 * @return string
	 */
	public function getApplicationKey(): string
	{
		return strval($this->applicationKey);
	}

	/**
	 * @param string $applicationKey
	 */
	public function setApplicationKey(string $applicationKey): void
	{
		$this->applicationKey = $applicationKey;
	}

	/**
	 * Get the product custom field names that are allowed to be transmitted as line item attributes.
	 *
	 * Accepts both an array of field names (admin multi select) and a
	 * comma-separated string (e.g. set via bin/console system:config:set).
	 *
	 * @return array
	 */
	public function getProductCustomFieldsAllowList(): array
	{
		$value = $this->productCustomFieldsAllowList;

		if (!\is_array($value)) {
			$value = explode(',', (string) $value);
		}

		return array_values(array_filter(array_map(static function ($fieldName) {
			return trim((string) $fieldName);
		}, $value)));
	}

	/**
	 * @param array|string|null $productCustomFieldsAllowList
	 */
	public function setProductCustomFieldsAllowList($productCustomFieldsAllowList): void
	{
		$this->productCustomFieldsAllowList = $productCustomFieldsAllowList;
	}
}
