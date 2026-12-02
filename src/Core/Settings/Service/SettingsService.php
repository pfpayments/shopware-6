<?php declare(strict_types=1);

namespace PostFinanceCheckoutPayment\Core\Settings\Service;

use Psr\Log\LoggerInterface;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use PostFinanceCheckout\PluginCore\Sdk\ClientMetadataProviderInterface;
use PostFinanceCheckout\PluginCore\Sdk\SdkProvider;
use PostFinanceCheckout\PluginCore\Settings\Settings as PluginCoreSettings;
use PostFinanceCheckoutPayment\Core\PluginCore\Exception\PluginCoreNotConfiguredException;
use PostFinanceCheckoutPayment\Core\PluginCore\Settings\SettingsProvider;
use PostFinanceCheckoutPayment\Core\Settings\Struct\Settings;

/**
 * Class SettingsService
 *
 * @package PostFinanceCheckoutPayment\Core\Settings\Service
 */
class SettingsService {

	/**
	 * Prefix to PostFinanceCheckout configs
	 */
	public const SYSTEM_CONFIG_DOMAIN                       = 'PostFinanceCheckoutPayment.config.';
	public const CONFIG_APPLICATION_KEY                     = 'applicationKey';
	public const CONFIG_EMAIL_ENABLED                       = 'emailEnabled';
	public const CONFIG_INTEGRATION                         = 'integration';
	public const CONFIG_LINE_ITEM_CONSISTENCY_ENABLED       = 'lineItemConsistencyEnabled';
	public const CONFIG_SPACE_ID                            = 'spaceId';
	public const CONFIG_SPACE_VIEW_ID                       = 'spaceViewId';
	public const CONFIG_STOREFRONT_INVOICE_DOWNLOAD_ENABLED = 'storefrontInvoiceDownloadEnabled';
	public const CONFIG_USER_ID                             = 'userId';
	public const CONFIG_STOREFRONT_WEBHOOKS_UPDATE_ENABLED  = 'storefrontWebhooksUpdateEnabled';
	public const CONFIG_STOREFRONT_PAYMENTS_UPDATE_ENABLED  = 'storefrontPaymentsUpdateEnabled';
	public const CONFIG_KEEP_FAILED_PAYMENTS_ORDER_OPEN     = 'keepFailedPaymentsOrderOpen';
	public const CONFIG_PRODUCT_CUSTOM_FIELDS_ALLOW_LIST    = 'productCustomFieldsAllowList';
	public const CONFIG_GDPR_MODE_ENABLED                   = 'gdprModeEnabled';

	/**
	 * GDPR mode value written on a fresh installation.
	 *
	 * The default for new installations is still an open product decision, so it lives in one place
	 * and can be flipped late. Existing installations are not affected by it: the update routine
	 * always writes "disabled" for them, so their behaviour does not change after an update.
	 */
	public const GDPR_MODE_DEFAULT_FOR_NEW_INSTALLATIONS = false;

	/**
	 * List of config properties whose values allowed to be empty without triggering a warning in logger.
	 * 
	 * This list is derived from testing of all config properties. The plugin fails only when either spaceId, userId, applicationKey and/or integration is empty.
	 * On top of that, spaceId, userId, applicationKey are marked as "required" input fields in admin interface.
	 * 
	 * It is worth considering updating this list whenever a new config is introduced in settings.
	 * If new config is optional, left empty by design and not required for transactions to work, this list should be updated to avoid false-positive warnings.
	 * 
	 * @var array
	 */
	private const ALLOWED_EMPTY_CONFIGS = [
		// Options
		self::CONFIG_SPACE_VIEW_ID,
		self::CONFIG_LINE_ITEM_CONSISTENCY_ENABLED,
		self::CONFIG_EMAIL_ENABLED,
		
		// Storefront Options
		self::CONFIG_STOREFRONT_INVOICE_DOWNLOAD_ENABLED,

		// Advanced Options
		self::CONFIG_STOREFRONT_WEBHOOKS_UPDATE_ENABLED,
		self::CONFIG_STOREFRONT_PAYMENTS_UPDATE_ENABLED,
		self::CONFIG_KEEP_FAILED_PAYMENTS_ORDER_OPEN,
		self::CONFIG_GDPR_MODE_ENABLED,

		// Line Items
		self::CONFIG_PRODUCT_CUSTOM_FIELDS_ALLOW_LIST
	];

	/**
	 * @var \Shopware\Core\System\SystemConfig\SystemConfigService
	 */
	private $systemConfigService;

	/**
	 * @var \Psr\Log\LoggerInterface
	 */
	private $logger;

	/**
	 * Provides the shop and plugin version headers for the SDK ApiClient.
	 *
	 * @var \PostFinanceCheckout\PluginCore\Sdk\ClientMetadataProviderInterface|null
	 */
	private $clientMetadataProvider;

	/**
	 * SettingsService constructor.
	 *
	 * NOTE: settings are deliberately NOT memoized here. Settings::getApiClient() lazily builds and
	 * holds an SDK ApiClient, and callers mutate that client persistently - see
	 * TransactionService::createRecurringTransaction(), which adds a subscription header to it.
	 * Sharing one struct across a request would leak that header into every later API call.
	 * Building a fresh struct is cheap; the SDK opens a new connection per call regardless, so
	 * there is nothing to reuse.
	 *
	 * @param \Shopware\Core\System\SystemConfig\SystemConfigService $systemConfigService
	 */
	public function __construct(
		SystemConfigService $systemConfigService,
		?ClientMetadataProviderInterface $clientMetadataProvider = null,
	) {
		$this->systemConfigService = $systemConfigService;
		$this->clientMetadataProvider = $clientMetadataProvider;
	}

	/**
	 * @param \Psr\Log\LoggerInterface $logger
	 * @internal
	 * @required
	 *
	 */
	public function setLogger(LoggerInterface $logger): void
	{
		$this->logger = $logger;
	}

	/**
	 * Update setting
	 *
	 * @param array       $settings
	 * @param string|null $salesChannelId
	 */
	public function updateSettings(array $settings, ?string $salesChannelId = null): void
	{
		foreach ($settings as $key => $value) {
			$this->systemConfigService->set(
				self::SYSTEM_CONFIG_DOMAIN . $key,
				$value,
				$salesChannelId
			);
		}
	}

	/**
	 * Get valid settings
	 *
	 * @param string|null $salesChannelId
	 * @return \PostFinanceCheckoutPayment\Core\Settings\Struct\Settings|null
	 */
	public function getValidSettings(?string $salesChannelId = null): ?Settings
	{
		$settings = $this->getSettings($salesChannelId);

		if (empty($settings->getSpaceId())) {
			$this->logger->critical('Empty spaceId setting');
			return null;
		}

		if (empty($settings->getUserId())) {
			$this->logger->critical('Empty userId setting');
			return null;
		}

		if (empty($settings->getIntegration())) {
			$this->logger->critical('Empty integration setting');
			return null;
		}

		if (empty($settings->getApplicationKey())) {
			$this->logger->critical('Empty applicationKey setting');
			return null;
		}

		return $settings;
	}

	/**
	 * Get settings
	 *
	 * @param string|null $salesChannelId
	 * @return \PostFinanceCheckoutPayment\Core\Settings\Struct\Settings
	 */
	public function getSettings(?string $salesChannelId = null): Settings
	{
		$values = $this->systemConfigService->getDomain(
			self::SYSTEM_CONFIG_DOMAIN,
			$salesChannelId,
			true
		);

		$propertyValuePairs = [];

		/** @var string $key */
		foreach ($values as $key => $value) {
			$property = (string) \mb_substr($key, \mb_strlen(self::SYSTEM_CONFIG_DOMAIN));
			if ($property === '') {
				continue;
			}
			// Space view id is only numeric setting which can be 0. If it is, rest of the loop is skipped.
			if ($property === self::CONFIG_SPACE_VIEW_ID && $value === 0) {
				$propertyValuePairs[$property] = $value;
				continue;
			}
			// Check if $value is empty and is not in the list of configs which are allowed to be empty
			if (empty($value) && !in_array($property, self::ALLOWED_EMPTY_CONFIGS, true)) {
				$this->logger->warning(strtr('Empty value :value for settings :property.', [':property' => $property, ':value' => $value]));
			}
			$propertyValuePairs[$property] = $value;
		}

		$settings = (new Settings())->assign($propertyValuePairs);
		$settings->setApiClientFactory(fn (Settings $settings) => $this->createApiClient($settings, $salesChannelId));

		return $settings;
	}

	/**
	 * Creates the SDK ApiClient for the given settings through plugin-core's SdkProvider.
	 *
	 * @param Settings $settings
	 * @param string|null $salesChannelId
	 * @return \PostFinanceCheckout\Sdk\ApiClient
	 * @throws \InvalidArgumentException
	 */
	private function createApiClient(Settings $settings, ?string $salesChannelId)
	{
		$settingsProvider = new SettingsProvider($this, $salesChannelId, $settings);
		try {
			return (new SdkProvider(new PluginCoreSettings($settingsProvider), $this->clientMetadataProvider))->getApiClient();
		} catch (\InvalidArgumentException $e) {
			throw PluginCoreNotConfiguredException::forSalesChannel($salesChannelId, $e);
		}
	}
}