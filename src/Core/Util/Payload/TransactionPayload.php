<?php

declare(strict_types=1);

namespace PostFinanceCheckoutPayment\Core\Util\Payload;


use Psr\Container\ContainerInterface;
use Shopware\Core\{
    Checkout\Cart\Tax\Struct\CalculatedTaxCollection,
    Checkout\Customer\Aggregate\CustomerAddress\CustomerAddressEntity,
    Checkout\Customer\CustomerEntity,
    Checkout\Order\Aggregate\OrderAddress\OrderAddressEntity,
    Checkout\Order\Aggregate\OrderLineItem\OrderLineItemEntity,
    Checkout\Order\OrderEntity,
    Checkout\Payment\Cart\PaymentTransactionStruct,
    Framework\DataAbstractionLayer\Search\Criteria,
    System\SalesChannel\SalesChannelContext
};
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\Framework\Api\Context\SalesChannelApiSource;

use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use PostFinanceCheckout\Sdk\{
    Model\AddressCreate,
    Model\ChargeAttempt,
    Model\CreationEntityState,
    Model\CriteriaOperator,
    Model\EntityQuery,
    Model\EntityQueryFilter,
    Model\EntityQueryFilterType,
    Model\LineItemAttributeCreate,
    Model\LineItemCreate,
    Model\LineItemType,
    Model\TaxCreate,
    Model\TransactionCreate,
    Model\TransactionPending
};
use PostFinanceCheckoutPayment\Core\{
    Api\PaymentMethodConfiguration\Entity\PaymentMethodConfigurationEntity,
    Settings\Struct\Settings,
    Util\Exception\InvalidPayloadException,
    Util\LocaleCodeProvider,
    Util\Payload\CustomFields\ProductCustomFieldAttributeService,
    Util\Payload\CustomProducts\CustomProductsLineItems,
    Util\Payload\CustomProducts\CustomProductsLineItemTypes,
};

use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Core\Framework\Context;
use Shopware\Core\System\Tax\TaxEntity;

/**
 * Class TransactionPayload
 *
 * @package PostFinanceCheckoutPayment\Core\Util\Payload
 */
class TransactionPayload extends AbstractPayload
{

    use CustomProductsLineItems;

    public const ORDER_TRANSACTION_CUSTOM_FIELDS_POSTFINANCECHECKOUT_SPACE_ID = 'postfinancecheckout_space_id';
    public const ORDER_TRANSACTION_CUSTOM_FIELDS_POSTFINANCECHECKOUT_TRANSACTION_ID = 'postfinancecheckout_transaction_id';
    public const ORDER_TRANSACTION_CUSTOM_FIELDS_POSTFINANCECHECKOUT_TOKEN = 'postfinancecheckout_token';

    public const POSTFINANCECHECKOUT_METADATA_SALES_CHANNEL_ID = 'salesChannelId';
    public const POSTFINANCECHECKOUT_METADATA_ORDER_ID = 'orderId';
    public const POSTFINANCECHECKOUT_METADATA_ORDER_TRANSACTION_ID = 'orderTransactionId';
    public const POSTFINANCECHECKOUT_METADATA_CUSTOMER_NAME = 'customerName';


    /**
     * @var \Shopware\Core\System\SalesChannel\SalesChannelContext
     */
    protected $salesChannelContext;

    /**
     * @var \Shopware\Core\Checkout\Payment\Cart\PaymentTransactionStruct
     */
    protected $transaction;

    /**
     * @var \PostFinanceCheckoutPayment\Core\Settings\Struct\Settings
     */
    protected $settings;

    /**
     * @var \Psr\Container\ContainerInterface
     */
    protected $container;

    /**
     * @var \PostFinanceCheckoutPayment\Core\Util\LocaleCodeProvider
     */
    private $localeCodeProvider;

    /**
     * @var TranslatorInterface
     */
    protected $translator;

    protected EntityRepository $orderTransactionRepository;

    protected OrderEntity $order;

    /**
     * @var int
     */
    protected $transactionId;

    protected $productCustomFieldAttributes = null;

    /**
     * Technical custom field name => resolved label. Lazily loaded and cached
     * for the lifetime of this payload instance.
     *
     * @var array<string, string>|null
     */
    protected ?array $productCustomFieldLabels = null;

    public function setTransactionId(int $transactionId): void
    {
        $this->transactionId = $transactionId;
    }

    /**
     * TransactionPayload constructor.
     *
     * @param \Psr\Container\ContainerInterface $container
     * @param \PostFinanceCheckoutPayment\Core\Util\LocaleCodeProvider $localeCodeProvider
     * @param \Shopware\Core\System\SalesChannel\SalesChannelContext $salesChannelContext
     * @param \PostFinanceCheckoutPayment\Core\Settings\Struct\Settings $settings
     * @param \Shopware\Core\Checkout\Payment\Cart\PaymentTransactionStruct $transaction
     */
    public function __construct(
        ContainerInterface            $container,
        LocaleCodeProvider            $localeCodeProvider,
        SalesChannelContext           $salesChannelContext,
        Settings                      $settings,
        PaymentTransactionStruct $transaction
    ) {
        $this->localeCodeProvider = $localeCodeProvider;
        $this->salesChannelContext = $salesChannelContext;
        $this->settings = $settings;
        $this->transaction = $transaction;
        $this->container = $container;
        $this->translator = $this->container->get('translator');
        $this->orderTransactionRepository = $this->container->get('order_transaction.repository');

        $criteria = (new Criteria());
        $criteria->addFilter(new EqualsFilter('id', $this->transaction->getOrderTransactionId()));

        $orders = $this->orderTransactionRepository->search($criteria, $this->salesChannelContext->getContext())->getEntities();
        $orderId = $orders->first()->getOrderId();

        $criteria = new Criteria([$orderId]);
        $criteria
            ->addAssociation('lineItems')
            ->addAssociation('lineItems.product')
            ->addAssociation('orderCustomer')
            ->addAssociation('transactions')
            ->addAssociation('currency')
            // The order addresses are the authoritative source for the payload: they hold
            // the addresses the customer actually confirmed in the checkout, including a
            // shipping address that differs from the customer's default one.
            ->addAssociation('billingAddress.country')
            ->addAssociation('billingAddress.countryState')
            ->addAssociation('billingAddress.salutation')
            ->addAssociation('deliveries.shippingOrderAddress.country')
            ->addAssociation('deliveries.shippingOrderAddress.countryState')
            ->addAssociation('deliveries.shippingOrderAddress.salutation')
        ;

        $this->order = $this->container->get('order.repository')->search($criteria, $this->salesChannelContext->getContext())->getEntities()->first();

        if (!empty($this->settings->getProductCustomFieldsAllowList())) {
            $this->productCustomFieldAttributes = new ProductCustomFieldAttributeService(
                $this->container,
                $this->salesChannelContext,
                $this->localeCodeProvider,
                $this->settings->getProductCustomFieldsAllowList(),
                $this->logger,
                $this->order,
            );
        }
    }

    /**
     * Get Transaction Payload
     *
     * @return \PostFinanceCheckout\Sdk\Model\TransactionPending
     * @throws \Exception
     */
    public function get(int $version): TransactionPending
    {
        $customerId = $this->order->getOrderCustomer()->getCustomerId();
        $criteria = new Criteria([$customerId]);
        // 'activeBillingAddress' and 'activeShippingAddress' are runtime fields (there are no
        // active_*_address_id columns), so they cannot be loaded here - they are only populated
        // by the SalesChannelContextFactory. The default addresses are loaded as a last-resort
        // fallback for resolveBillingAddress()/resolveShippingAddress().
        $criteria->addAssociation('defaultBillingAddress.country')
            ->addAssociation('defaultBillingAddress.countryState')
            ->addAssociation('defaultBillingAddress.salutation')
            ->addAssociation('defaultShippingAddress.country')
            ->addAssociation('defaultShippingAddress.countryState')
            ->addAssociation('defaultShippingAddress.salutation')
            ->addAssociation('salutation');
        $customer = $this->container->get('customer.repository')->search($criteria, $this->salesChannelContext->getContext())->getEntities()->first();

        $lineItems = $this->getLineItems();

        $billingAddressEntity = $this->resolveBillingAddress($customer);
        $shippingAddressEntity = $this->resolveShippingAddress($customer);

        $billingAddress = $this->getAddressPayload($customer, $billingAddressEntity);
        $shippingAddress = $this->getAddressPayload($customer, $shippingAddressEntity, false);

        $customerId = null;
        $customerName = null;
        if ($customer->getGuest() === false) {
            $customerId = $customer->getCustomerNumber();
            $customerName = '';
            if ($customer->getGuest() === false) {
                $customerId = $customer->getCustomerNumber();
                $customerName = $customer->getSalutation()->getDisplayName() . ' ' . $customer->getFirstName() . ' ' . $customer->getLastName();
            }
        }

        $transactionData = [
            'currency' => $this->order->getCurrency()->getIsoCode(),
            'customer_email_address' => $customer->getEmail(),
            'customer_id' => $customerId,
            'language' => $this->localeCodeProvider->getLocaleCodeFromContext($this->salesChannelContext->getContext()) ?? null,
            'merchant_reference' => $this->fixLength($this->order->getOrderNumber(), 100),
            'meta_data' => [
                self::POSTFINANCECHECKOUT_METADATA_ORDER_ID => $this->order->getId(),
                self::POSTFINANCECHECKOUT_METADATA_ORDER_TRANSACTION_ID => $this->transaction->getOrderTransactionId(),
                self::POSTFINANCECHECKOUT_METADATA_SALES_CHANNEL_ID => $this->salesChannelContext->getSalesChannel()->getId(),
                self::POSTFINANCECHECKOUT_METADATA_CUSTOMER_NAME => $customerName,
            ],
            'shipping_method' => $this->salesChannelContext->getShippingMethod()->getName() ? $this->fixLength($this->salesChannelContext->getShippingMethod()->getName(), 200) : null,
            'space_view_id' => $this->settings->getSpaceViewId() ?? null,
        ];

        // we have to manually check for these additional fields as they might not be active
        if (!empty($additionalAddress1 = $billingAddressEntity->getAdditionalAddressLine1())) {
            $transactionData['meta_data']['additionalAddress1'] = $additionalAddress1;
        }

        if (!empty($additionalAddress2 = $billingAddressEntity->getAdditionalAddressLine2())) {
            $transactionData['meta_data']['additionalAddress2'] = $additionalAddress2;
        }

        if (!empty($this->order->getCustomerComment())) {
            $transactionData['meta_data']['customer_comment'] = $this->order->getCustomerComment();
        }

        $vatIds = $customer->getVatIds();
        if (!empty($vatIds)) {
            $taxNumber = $vatIds[0];
            $transactionData['meta_data']['taxNumber'] = $taxNumber;
        }

        if (!empty($companyDepartment = $billingAddressEntity->getDepartment())) {
            $transactionData['meta_data']['billingCompanyDepartment'] = $companyDepartment;
        }

        if (!empty($companyDepartment = $shippingAddressEntity->getDepartment())) {
            $transactionData['meta_data']['shippingCompanyDepartment'] = $companyDepartment;
        }

        $transactionPayload = (new TransactionPending())
            ->setId($this->transactionId)
            ->setVersion($version)
            ->setBillingAddress($billingAddress)
            ->setCurrency($transactionData['currency'])
            ->setCustomerEmailAddress($transactionData['customer_email_address'])
            ->setCustomerId($transactionData['customer_id'])
            ->setLanguage($transactionData['language'])
            ->setLineItems($lineItems)
            ->setMerchantReference($transactionData['merchant_reference'])
            ->setMetaData($transactionData['meta_data'])
            ->setShippingAddress($shippingAddress)
            ->setShippingMethod($transactionData['shipping_method']);

        $paymentConfiguration = $this->getPaymentConfiguration(
            $this->salesChannelContext->getPaymentMethod()->getId(),
            $this->settings->getSpaceId()
        );

        if ($paymentConfiguration) {
            $transactionPayload->setAllowedPaymentMethodConfigurations([
                $paymentConfiguration->getPaymentMethodConfigurationId()
            ]);
        }

        $successUrl = $this->transaction->getReturnUrl() . '&status=paid';
        // For headless clients, use the returnUrl for failure as well (they handle the status parameter).
        // For Storefront, use the recreate-cart route.
        $failedUrl = $this->getFailUrl($this->order->getId(), $this->transaction->getReturnUrl()) . '&status=fail';
        $transactionPayload->setSuccessUrl($successUrl)
            ->setFailedUrl($failedUrl);

        if (!$transactionPayload->valid()) {
            $this->logger->critical('Transaction payload invalid:', $transactionPayload->listInvalidProperties());
            throw new InvalidPayloadException('Transaction payload invalid:' . json_encode($transactionPayload->listInvalidProperties()));
        }

        return $transactionPayload;
    }

    /**
     * Get transaction line items
     *
     * @return \PostFinanceCheckout\Sdk\Model\LineItemCreate[]
     * @throws \Exception
     */
    protected function getLineItems(): array
    {
        $lineItems = [];
        $items = $this->order->getLineItems() ?? [];

        foreach ($items as $shopLineItem) {
            if ($this->shouldSkipLineItem($shopLineItem)) {
                continue;
            }

            if ($this->isCustomProductOption($shopLineItem)) {
                $shopLineItem = $this->updateCustomProductOptionLabel($shopLineItem);
            }

            $lineItem = $this->createLineItem($shopLineItem);
            $this->validateLineItem($lineItem);

            $lineItems[] = $lineItem;
        }

        $this->processDiscounts($items, $lineItems);
        $this->sortLineItemsByName($lineItems);

        $this->addOptionalLineItems($lineItems);

        return $lineItems;
    }

    /**
     * Determine if a line item should be skipped.
     *
     * Promotions are added separately by processDiscounts() and a customized product is replaced
     * by the line items of its own subtree, so both containers are left out here.
     */
    protected function shouldSkipLineItem($shopLineItem): bool
    {
        if (in_array($shopLineItem->getType(), [
            CustomProductsLineItemTypes::LINE_ITEM_TYPE_CUSTOMIZED_PRODUCTS,
            'promotion'
        ], true)) {
            return true;
        }

        return $shopLineItem->getParentId() !== null
            && !$this->belongsToCustomizedProduct($shopLineItem);
    }

    /**
     * Check if a child line item belongs to a customized product.
     *
     * Shopware's order total only counts root line items: a child line item breaks down the amount
     * its parent already carries, so sending both the parent and the child counts that amount
     * twice. Child items are therefore skipped, with the customized product as the only exception
     * - its container is left out of the payload and the whole subtree below it takes its place.
     */
    protected function belongsToCustomizedProduct($shopLineItem): bool
    {
        $orderLineItems = $this->order->getLineItems();
        $parentId = $shopLineItem->getParentId();

        while ($orderLineItems !== null && $parentId !== null) {
            $parent = $orderLineItems->get($parentId);
            if ($parent === null) {
                return false;
            }

            if ($parent->getType() === CustomProductsLineItemTypes::LINE_ITEM_TYPE_CUSTOMIZED_PRODUCTS) {
                return true;
            }

            $parentId = $parent->getParentId();
        }

        return false;
    }

    /**
     * Check if the line item is a custom product option.
     */
    protected function isCustomProductOption($shopLineItem): bool
    {
        return $shopLineItem->getType() === CustomProductsLineItemTypes::LINE_ITEM_TYPE_CUSTOMIZED_PRODUCTS_OPTION;
    }

    /**
     * Update the label of a custom product option.
     */
    protected function updateCustomProductOptionLabel($shopLineItem)
    {
        $customProductOptionParentLabel = $this->getCustomProductOptionLabel($shopLineItem->getParentId());
        $shopLineItem->setLabel($customProductOptionParentLabel . ': ' . $shopLineItem->getLabel());
        return $shopLineItem;
    }

    /**
     * Validate the created line item.
     */
    protected function validateLineItem($lineItem): void
    {
        if (!$lineItem->valid()) {
            $this->logger->critical('LineItem payload invalid:', $lineItem->listInvalidProperties());
            throw new InvalidPayloadException('LineItem payload invalid: ' . json_encode($lineItem->listInvalidProperties()));
        }
    }

    /**
     * Process discounts from the order items and add them to the line items array.
     */
    protected function processDiscounts($items, array &$lineItems): void
    {
        $itemsArray = is_array($items) ? $items : iterator_to_array($items);
        $discounts = array_filter($itemsArray, function ($orderItem) {
            return $orderItem->getType() === 'promotion';
        });

        if ($discounts) {
            foreach ($discounts as $discount) {
                $this->addDiscountLineItem($discount, $lineItems);
            }
        }
    }

    /**
     * Adds a promotion to the payload as one discount line item per tax rate.
     *
     * Each line item carries that rate's share of the discount, taken from the taxes Shopware
     * calculated for the promotion, so the line items add up to the discount total. Tax-free
     * orders, or a discount without a tax breakdown, get a single line item.
     */
    protected function addDiscountLineItem($discount, array &$lineItems): void
    {
        $calculatedPrice = $discount->getPrice();
        $discountName = $discount->getLabel() ?? 'Unnamed';
        $calculatedTaxes = $calculatedPrice->getCalculatedTaxes();

        if ($calculatedTaxes === null || $calculatedTaxes->count() === 0 || $this->order->getTaxStatus() === 'tax-free') {
            $taxRules = $calculatedPrice->getTaxRules();
            if ($this->order->getTaxStatus() === 'tax-free') {
                $rate = 0.0;
            } elseif ($taxRules && $taxRules->count() === 1) {
                $rate = $taxRules->first()->getTaxRate();
            } else {
                $rate = $this->getDefaultTaxRate();
            }
            $lineItems[] = $this->createDiscountLineItem($discountName, $calculatedPrice->getTotalPrice(), $rate, $discount->getId());
            return;
        }

        $portions = [];
        foreach ($calculatedTaxes as $calculatedTax) {
            $portions[] = [
                'rate' => $calculatedTax->getTaxRate(),
                'amount' => $this->calculateDiscountAmount($calculatedTax),
            ];
        }

        if ($this->order->getTaxStatus() !== 'net') {
            $sum = self::round(array_sum(array_column($portions, 'amount')));
            $difference = self::round($calculatedPrice->getTotalPrice() - $sum);
            if ($difference != 0.0) {
                $largest = 0;
                foreach ($portions as $index => $portion) {
                    if (abs($portion['amount']) > abs($portions[$largest]['amount'])) {
                        $largest = $index;
                    }
                }
                $portions[$largest]['amount'] = self::round($portions[$largest]['amount'] + $difference);
            }
        }

        foreach ($portions as $portion) {
            $lineItems[] = $this->createDiscountLineItem($discountName, $portion['amount'], $portion['rate'], $discount->getId());
        }
    }

    /**
     * @param string $discountName
     * @param float $amount
     * @param float $rate
     * @return LineItemCreate
     */
    private function createDiscountLineItem(string $discountName, float $amount, float $rate, string $discountId): LineItemCreate
    {
        $lineItem = new LineItemCreate();

        $discountSkuName = 'sku-discount-' . $rate . '-' . $discountName;
        $discountTitle = sprintf('DISCOUNT: %s (%s%% tax)', $discountName, $rate);
        if ($this->order->getTaxStatus() === 'tax-free') {
            $discountSkuName = 'sku-discount-' . $discountName;
            $discountTitle = sprintf('DISCOUNT: %s', $discountName);
        }

        $roundedAmount = self::round($amount);

        // Truncate the name part only, so the discount id keeps the unique id unique.
        $uniqueIdPrefix = 'coupon-';
        $uniqueIdSuffix = '-' . $discountId;
        $uniqueId = $uniqueIdPrefix . $this->fixLength(
                $discountSkuName,
                max(1, PayloadLimits::LINE_ITEM_UNIQUE_ID - mb_strlen($uniqueIdPrefix . $uniqueIdSuffix, 'UTF-8'))
            ) . $uniqueIdSuffix;

        $lineItem->setAmountIncludingTax($roundedAmount)
            ->setName($this->fixLength($discountTitle, PayloadLimits::LINE_ITEM_NAME))
            ->setQuantity(1)
            ->setShippingRequired(false)
            ->setSku($this->fixLength($discountSkuName, PayloadLimits::LINE_ITEM_SKU))
            ->setType(LineItemType::DISCOUNT)
            ->setUniqueId($uniqueId);

        $taxRate = new TaxCreate([
            'title' => 'Discount Tax: ' . $rate,
            'rate' => $rate,
        ]);

        if ($this->order->getTaxStatus() !== 'tax-free') {
            $lineItem->setTaxes([$taxRate]);
        }

        return $lineItem;
    }

    /**
     * @return float
     */
    private function getDefaultTaxRate(): float
    {
        /** @var SystemConfigService $systemConfigService */
        $systemConfigService = $this->container->get(SystemConfigService::class);
        $taxId = $systemConfigService->get('core.tax.defaultTaxRate');

        if (!$taxId || !is_string($taxId)) {
            return 21.0;
        }

        $criteria = new Criteria([$taxId]);
        /** @var TaxRepository $taxRepository */
        $taxRepository = $this->container->get('tax.repository');
        $tax = $taxRepository->search($criteria, Context::createDefaultContext())->get($taxId);

        return $tax instanceof TaxEntity ? $tax->getTaxRate() : 21.0;
    }

    /**
     * Calculate discount amount including tax if necessary.
     */
    protected function calculateDiscountAmount($calculatedTax): float
    {
        $amount = self::round($calculatedTax->getPrice());
        if ($this->order->getTaxStatus() === 'net') {
            $amount = self::round($amount + $calculatedTax->getTax());
        }
        return $amount;
    }

    /**
     * Sort line items by name.
     */
    protected function sortLineItemsByName(array &$lineItems): void
    {
        usort($lineItems, function ($lineItem1, $lineItem2) {
            return strcmp($lineItem1->getName(), $lineItem2->getName());
        });
    }

    /**
     * Add optional shipping and adjustment line items.
     */
    protected function addOptionalLineItems(array &$lineItems): void
    {
        if ($this->order->getShippingCosts() && $this->order->getShippingTotal() > 0) {
            if ($shippingLineItem = $this->getShippingLineItem()) {
                $lineItems[] = $shippingLineItem;
            }
        } else {
            if ($multipleShippingLineItems = $this->getMultipleShippingLineItems()) {
                $lineItems = array_merge($lineItems, $multipleShippingLineItems);
            }
        }

        if ($adjustmentLineItem = $this->getAdjustmentLineItem($lineItems)) {
            $lineItems[] = $adjustmentLineItem;
        }
    }

    /**
     * @param string $lineItemParentId
     * @return string
     */
    protected function getCustomProductOptionLabel(string $lineItemParentId): string
    {
        $label = '';
        foreach ($this->order->getLineItems() as $shopLineItem) {
            if ($shopLineItem->getParentId() === $lineItemParentId && $shopLineItem->getType() === CustomProductsLineItemTypes::LINE_ITEM_TYPE_PRODUCT) {
                $label = $shopLineItem->getLabel();
                break;
            }
        }

        return $label;
    }

    /**
     *
     * @return \PostFinanceCheckout\Sdk\Model\LineItemCreate|null
     * @throws \Exception
     * @var \Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemEntity $shopLineItem
     */
    protected function createLineItem(OrderLineItemEntity $shopLineItem): ?LineItemCreate
    {
        $uniqueId = $shopLineItem->getId();
        $sku = $shopLineItem->getProductId() ? $shopLineItem->getProductId() : $uniqueId;
        $payLoad = $shopLineItem->getPayload();
        if (!empty($payLoad) && !empty($payLoad['productNumber'])) {
            $sku = $payLoad['productNumber'];
        }
        $sku = $this->fixLength($sku, PayloadLimits::LINE_ITEM_SKU);

        $amount = $shopLineItem->getTotalPrice() ? self::round($shopLineItem->getTotalPrice()) : 0;

        //include Tax Excluded for Net Tax display customer group
        if ($this->order->getTaxStatus() === 'net') {
            $amount = self::round($amount + $shopLineItem->getPrice()->getCalculatedTaxes()->getAmount());
        }

        $roundedAmount = self::round($amount);

        $lineItem = (new LineItemCreate())
            ->setName($this->fixLength($shopLineItem->getLabel(), PayloadLimits::LINE_ITEM_NAME))
            ->setUniqueId($this->fixLength($uniqueId, PayloadLimits::LINE_ITEM_UNIQUE_ID))
            ->setSku($sku)
            ->setQuantity($shopLineItem->getQuantity() ?? 1)
            ->setAmountIncludingTax($roundedAmount);


        if (!empty($shopLineItem->getType()) && $shopLineItem->getType() == CustomProductsLineItemTypes::LINE_ITEM_TYPE_CUSTOMIZED_PRODUCTS) {

            $productAttributes = $this->getCustomProductLineItemAttribute($shopLineItem);
            $taxes = $this->getCustomProductTaxes(
                $shopLineItem->getPrice()->getCalculatedTaxes(),
                $this->translator->trans('postfinancecheckout.payload.taxes'),
                $amount
            );
        } else {
            $productAttributes = $this->getProductAttributes($shopLineItem);

            $taxes = $this->getTaxes(
                $shopLineItem->getPrice()->getCalculatedTaxes(),
                $this->translator->trans('postfinancecheckout.payload.taxes')
            );
        }

        if (!empty($this->settings->getProductCustomFieldsAllowList()) && $this->productCustomFieldAttributes !== null) {
            $customFieldAttributes = [];
            $this->productCustomFieldAttributes->setLogger($this->logger);
            $customFieldAttributes = $this->productCustomFieldAttributes->buildProductCustomFieldAttributes()[$shopLineItem->getId()] ?? [];
            if (!empty($customFieldAttributes)) {
                $productAttributes = array_merge($productAttributes ?? [], $customFieldAttributes);
            }
        }

        if (!empty($productAttributes)) {
            $lineItem->setAttributes($productAttributes);
        }

        if (!empty($taxes)) {
            if ($this->order->getTaxStatus() !== 'tax-free') {
                $lineItem->setTaxes($taxes);
            }
        }

        if ($shopLineItem->getTotalPrice() >= 0) {
            $lineItem->setType(LineItemType::PRODUCT);
        } else {
            $lineItem->setType(LineItemType::DISCOUNT);
        }

        return $lineItem;
    }

    /**
     * @param \Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection $calculatedTaxes
     * @param string $title
     *
     * @return array
     */
    protected function getTaxes(CalculatedTaxCollection $calculatedTaxes, string $title): array
    {
        $taxes = [];
        foreach ($calculatedTaxes as $calculatedTax) {

            $tax = (new TaxCreate())
                ->setRate($calculatedTax->getTaxRate())
                ->setTitle($this->fixLength($title . ' : ' . $calculatedTax->getTaxRate(), PayloadLimits::TAX_TITLE));

            if (!$tax->valid()) {
                $this->logger->critical('Tax payload invalid:', $tax->listInvalidProperties());
                throw new InvalidPayloadException('Tax payload invalid:' . json_encode($tax->listInvalidProperties()));
            }

            $taxes[] = $tax;
        }

        return $taxes;
    }

    /**
     * @param \Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemEntity $shopLineItem
     *
     * @return array|null
     */
    protected function getProductAttributes(OrderLineItemEntity $shopLineItem): ?array
    {
        $productAttributes = [];
        $lineItemPayload = $shopLineItem->getPayload();

        if (is_array($lineItemPayload) && !empty($lineItemPayload['options'])) {
            foreach ($lineItemPayload['options'] as $option) {

                $label = $option['group'];
                $lineItemAttributeCreate = (new LineItemAttributeCreate())
                    ->setLabel($this->fixLength($label, PayloadLimits::LINE_ITEM_ATTRIBUTE_LABEL))
                    ->setValue($this->fixLength((string)$option['option'], PayloadLimits::LINE_ITEM_ATTRIBUTE_VALUE));

                if ($lineItemAttributeCreate->valid()) {
                    $key = $this->fixLength('option_' . md5($label), 40);
                    $productAttributes[$key] = $lineItemAttributeCreate;
                } else {
                    $this->logger->critical('LineItemAttributeCreate payload invalid:', $lineItemAttributeCreate->listInvalidProperties());
                    throw new InvalidPayloadException('LineItemAttributeCreate payload invalid:' . json_encode($lineItemAttributeCreate->listInvalidProperties()));
                }
            }
        }

        return empty($productAttributes) ? null : $productAttributes;
    }

    /**
     * @return \PostFinanceCheckout\Sdk\Model\LineItemCreate|null
     */
    protected function getShippingLineItem(): ?LineItemCreate
    {
        try {

            $amount = $this->order->getShippingTotal();
            $amount = self::round($amount);

            if ($amount > 0) {

                $shippingName = $this->salesChannelContext->getShippingMethod()->getName() ?? $this->translator->trans('postfinancecheckout.payload.shipping.name');
                $taxes = $this->getTaxes(
                    $this->order->getShippingCosts()->getCalculatedTaxes(),
                    $shippingName
                );
                if ($this->order->getTaxStatus() === 'net') {
                    $amount = self::round($amount + $this->order->getShippingCosts()->getCalculatedTaxes()->getAmount());
                }

                $roundedAmount = self::round($amount);

                $lineItem = (new LineItemCreate())
                    ->setAmountIncludingTax($roundedAmount)
                    ->setName($this->fixLength($shippingName . ' ' . $this->translator->trans('postfinancecheckout.payload.shipping.lineItem'), PayloadLimits::LINE_ITEM_NAME))
                    ->setQuantity($this->order->getShippingCosts()->getQuantity() ?? 1)
                    ->setSku($this->fixLength($shippingName . '-Shipping', PayloadLimits::LINE_ITEM_SKU))
                    /** @noinspection PhpParamsInspection */
                    ->setType(LineItemType::SHIPPING)
                    ->setUniqueId($this->fixLength($shippingName . '-Shipping', PayloadLimits::LINE_ITEM_UNIQUE_ID));

                if ($this->order->getTaxStatus() !== 'tax-free') {
                    $lineItem->setTaxes($taxes);
                }

                if (!$lineItem->valid()) {
                    $this->logger->critical('Shipping LineItem payload invalid:', $lineItem->listInvalidProperties());
                    throw new InvalidPayloadException('Shipping LineItem payload invalid:' . json_encode($lineItem->listInvalidProperties()));
                }

                return $lineItem;
            }
        } catch (\Exception $exception) {
            $this->logger->critical(__CLASS__ . ' : ' . __FUNCTION__ . ' : ' . $exception->getMessage());
        }
        return null;
    }

    /**
     * @return array
     */
    protected function getMultipleShippingLineItems(): array
    {
        try {
            if ($this->order->getShippingTotal() > 0) {
                $lineItems = [];
                $shippingName = $this->salesChannelContext->getShippingMethod()->getName() ?? $this->translator->trans('postfinancecheckout.payload.shipping.name');

                $isFirst = true;

                foreach ($this->order->getShippingCosts()->getCalculatedTaxes() as $taxItem) {
                    $amount = self::round($taxItem->getPrice());
                    if ($this->order->getTaxStatus() === 'net') {
                        $amount = self::round($amount + $taxItem->getTax());
                    }
                    $taxRate = $taxItem->getTaxRate();
                    $tax = (new TaxCreate())
                        ->setRate($taxRate)
                        ->setTitle('Tax rate: ' . $taxRate);

                    $roundedAmount = self::round($amount);

                    $name = $taxRate . '%-' . $shippingName;
                    $lineItem = (new LineItemCreate())
                        ->setAmountIncludingTax($roundedAmount)
                        ->setName($this->fixLength($name . ' ' . $this->translator->trans('postfinancecheckout.payload.shipping.lineItem'), PayloadLimits::LINE_ITEM_NAME))
                        ->setQuantity($this->order->getShippingCosts()->getQuantity() ?? 1)
                        ->setSku($this->fixLength($name . '-Shipping', PayloadLimits::LINE_ITEM_SKU))
                        ->setType($isFirst ? LineItemType::SHIPPING : LineItemType::FEE) // First item as SHIPPING, rest as FEE
                        ->setUniqueId($this->fixLength($name . '-Shipping', PayloadLimits::LINE_ITEM_UNIQUE_ID));

                    if ($this->order->getTaxStatus() !== 'tax-free') {
                        $lineItem->setTaxes([$tax]);
                    }

                    if (!$lineItem->valid()) {
                        $this->logger->critical('Shipping LineItem payload invalid:', $lineItem->listInvalidProperties());
                        throw new InvalidPayloadException('Shipping LineItem payload invalid:' . json_encode($lineItem->listInvalidProperties()));
                    }

                    $lineItems[] = $lineItem;
                    $isFirst = false;
                }
                return $lineItems;
            }
        } catch (\Exception $exception) {
            $this->logger->critical(__CLASS__ . ' : ' . __FUNCTION__ . ' : ' . $exception->getMessage());
        }
        return [];
    }

    /**
     * Get Adjustment Line Item
     *
     * @param \PostFinanceCheckout\Sdk\Model\LineItemCreate[] $lineItems
     *
     * @return \PostFinanceCheckout\Sdk\Model\LineItemCreate|null
     * @throws \Exception
     */
    protected function getAdjustmentLineItem(array &$lineItems): ?LineItemCreate
    {
        $lineItem = null;

        // Calculate total of all current line items
        $lineItemPriceTotal = array_sum(array_map(static fn(LineItemCreate $li) => $li->getAmountIncludingTax(), $lineItems));

        $this->logger->debug("LineItem price total before adjustment: $lineItemPriceTotal");
        // Get shipping total including taxes from the order
        $shippingCosts = $this->order->getShippingCosts();
        $shippingTotal = $shippingCosts ? self::round($shippingCosts->getTotalPrice()) : 0.0;

        // Add shipping to the line items total if it's not already included
        $hasShippingLineItem = array_filter($lineItems, static fn(LineItemCreate $li) => $li->getType() === LineItemType::SHIPPING);
        if (!$hasShippingLineItem && $shippingTotal > 0) {
            $lineItemPriceTotal += $shippingTotal;
        }

        $adjustmentPrice = self::round($this->order->getAmountTotal() - $lineItemPriceTotal);

        if (abs($adjustmentPrice) != 0) {
            if ($this->settings->isLineItemConsistencyEnabled()) {
                $error = strtr('LineItems total :lineItemTotal does not add up to order total :orderTotal', [
                    ':lineItemTotal' => $lineItemPriceTotal,
                    ':orderTotal' => $this->order->getAmountTotal(),
                ]);
                $this->logger->critical($error);
                throw new \Exception($error);
            } else {
                $lineItem = (new LineItemCreate())
                    ->setName($this->fixLength($this->translator->trans('postfinancecheckout.payload.adjustmentLineItem'), PayloadLimits::LINE_ITEM_NAME))
                    ->setUniqueId('Adjustment-Line-Item')
                    ->setSku('Adjustment-Line-Item')
                    ->setQuantity(1);
                /** @noinspection PhpParamsInspection */
                $roundedAdjustmentPrice = self::round($adjustmentPrice);
                $lineItem->setAmountIncludingTax($roundedAdjustmentPrice)
                    ->setType(($adjustmentPrice > 0) ? LineItemType::FEE : LineItemType::DISCOUNT);

                if (!$lineItem->valid()) {
                    $this->logger->critical('Adjustment LineItem payload invalid:', $lineItem->listInvalidProperties());
                    throw new InvalidPayloadException('Adjustment LineItem payload invalid:' . json_encode($lineItem->listInvalidProperties()));
                }
            }
        }

        return $lineItem;
    }

    /**
     * Resolve the billing address that belongs to this transaction.
     *
     * The order address is authoritative: it holds the address the customer confirmed in the
     * checkout. Only if it is unavailable we fall back to the address of the current sales
     * channel context and finally to the customer's default address.
     *
     * @throws \PostFinanceCheckoutPayment\Core\Util\Exception\InvalidPayloadException
     */
    protected function resolveBillingAddress(CustomerEntity $customer): CustomerAddressEntity|OrderAddressEntity
    {
        $address = $this->order->getBillingAddress()
            ?? $this->salesChannelContext->getCustomer()?->getActiveBillingAddress()
            ?? $customer->getActiveBillingAddress();

        if ($address === null) {
            throw new InvalidPayloadException(sprintf(
                'No billing address could be resolved for order %s.',
                $this->order->getId()
            ));
        }

        return $address;
    }

    /**
     * Resolve the shipping address that belongs to this transaction.
     *
     * @see self::resolveBillingAddress() for the fallback chain.
     *
     * @throws \PostFinanceCheckoutPayment\Core\Util\Exception\InvalidPayloadException
     */
    protected function resolveShippingAddress(CustomerEntity $customer): CustomerAddressEntity|OrderAddressEntity
    {
        $deliveries = $this->order->getDeliveries();
        $delivery = $deliveries?->get($this->order->getPrimaryOrderDeliveryId() ?? '') ?? $deliveries?->first();

        $address = $delivery?->getShippingOrderAddress()
            ?? $this->salesChannelContext->getCustomer()?->getActiveShippingAddress()
            ?? $customer->getActiveShippingAddress();

        if ($address === null) {
            throw new InvalidPayloadException(sprintf(
                'No shipping address could be resolved for order %s.',
                $this->order->getId()
            ));
        }

        return $address;
    }

    /**
     * Get address payload
     *
     * @param \Shopware\Core\Checkout\Customer\CustomerEntity $customer
     * @param \Shopware\Core\Checkout\Customer\Aggregate\CustomerAddress\CustomerAddressEntity|\Shopware\Core\Checkout\Order\Aggregate\OrderAddress\OrderAddressEntity $customerAddressEntity
     *
     * @return \PostFinanceCheckout\Sdk\Model\AddressCreate
     * @throws \Exception
     */
    protected function getAddressPayload(
        CustomerEntity $customer,
        CustomerAddressEntity|OrderAddressEntity $customerAddressEntity,
        bool $returnSalesTaxNumber = true
    ): AddressCreate
    {
        // Family name
        $family_name = null;
        if (!empty($customerAddressEntity->getLastName())) {
            $family_name = $customerAddressEntity->getLastName();
        } else {
            if (!empty($customer->getLastName())) {
                $family_name = $customer->getLastName();
            }
        }
        $family_name = !empty($family_name) ? $this->fixLength($family_name, 100) : null;

        // Given name
        $given_name = null;
        if (!empty($customerAddressEntity->getFirstName())) {
            $given_name = $customerAddressEntity->getFirstName();
        } else {
            if (!empty($customer->getFirstName())) {
                $given_name = $customer->getFirstName();
            }
        }
        $given_name = !empty($given_name) ? $this->fixLength($given_name, 100) : null;

        // Organization name
        $organization_name = null;
        if (!empty($customerAddressEntity->getCompany())) {
            $organization_name = $customerAddressEntity->getCompany();
        }

        $organization_name = !empty($organization_name) ? $this->fixLength($organization_name, 100) : null;

        $salesTaxNumber = null;
        if ($returnSalesTaxNumber) {
            // salesTaxNumber
            $vatIds = $customer->getVatIds();
            if (!empty($vatIds)) {
                $salesTaxNumber = $vatIds[0];
            }
        }

        // Salutation
        $salutation = null;
        if (!(
            empty($customerAddressEntity->getSalutation()) ||
            empty($customerAddressEntity->getSalutation()->getDisplayName())
        )) {
            $salutation = $customerAddressEntity->getSalutation()->getDisplayName();
        } else {
            if (!empty($customer->getSalutation())) {
                $salutation = $customer->getSalutation()->getDisplayName();
            }
        }
        $salutation = !empty($salutation) ? $this->fixLength($salutation, 20) : null;

        $birthday = null;
        if (!empty($customer->getBirthday())) {
            $birthday = new \DateTime();
            $birthday->setTimestamp($customer->getBirthday()->getTimestamp());
            $birthday = $birthday->format('Y-m-d');
        }

        $postalState = $customerAddressEntity?->getCountryState()?->getName() ?? '';
        if (empty($postalState)) {
            $postalState = $customerAddressEntity?->getCountryState()?->getShortCode() ?? '';
        }

        // Street incl. additional address lines - the SDK AddressCreate has no dedicated
        // field for them, so they are appended to the (multi-line capable) street field.
        $streetLines = array_filter(
            [
                $customerAddressEntity->getStreet(),
                $customerAddressEntity->getAdditionalAddressLine1(),
                $customerAddressEntity->getAdditionalAddressLine2(),
            ],
            static fn ($line) => $line !== null && trim((string) $line) !== ''
        );
        $combinedStreet = implode("\n", $streetLines);

        // AddressCreate::setStreet() rejects values over 300 characters, so the
        // combined value is always cut to fit. Log it so a truncation (e.g. a very
        // long additional address line) doesn't silently drop data unnoticed.
        if (mb_strlen($combinedStreet, 'UTF-8') > 300) {
            $this->logger->warning(sprintf(
                'Street plus additional address lines exceed 300 characters (%d) and will be truncated for customer address %s.',
                mb_strlen($combinedStreet, 'UTF-8'),
                $customerAddressEntity->getId()
            ));
        }

        $street = !empty($streetLines) ? $this->fixLength($combinedStreet, 300) : null;

        $addressData = [
            'city' => $customerAddressEntity->getCity() ? $this->fixLength($customerAddressEntity->getCity(), 100) : null,
            'country' => $customerAddressEntity->getCountry() ? $customerAddressEntity->getCountry()->getIso() : null,
            'email_address' => $customer->getEmail() ? $this->fixLength($customer->getEmail(), 254) : null,
            'family_name' => $family_name,
            'given_name' => $given_name,
            'organization_name' => $organization_name,
            'phone_number' => $customerAddressEntity->getPhoneNumber() ? $this->fixLength($customerAddressEntity->getPhoneNumber(), 100) : null,
            'postcode' => $customerAddressEntity->getZipcode() ? $this->fixLength($customerAddressEntity->getZipcode(), 40) : null,
            'postal_state' => $postalState,
            'salutation' => $salutation,
            'street' => $street,
            'birthday' => $birthday
        ];

        if ($returnSalesTaxNumber) {
            $addressData['sales_tax_number'] = $salesTaxNumber;
        }

        $addressPayload = (new AddressCreate())
            ->setCity($addressData['city'])
            ->setCountry($addressData['country'])
            ->setEmailAddress($addressData['email_address'])
            ->setFamilyName($addressData['family_name'])
            ->setGivenName($addressData['given_name'])
            ->setOrganizationName($addressData['organization_name'])
            ->setPhoneNumber($addressData['phone_number'])
            ->setPostCode($addressData['postcode'])
            ->setPostalState($addressData['postal_state'])
            ->setSalutation($addressData['salutation'])
            ->setStreet($addressData['street']);

        if ($returnSalesTaxNumber) {
            $addressPayload->setSalesTaxNumber($addressData['sales_tax_number']);
        }

        if (!empty($addressData['birthday'])) {
            $addressPayload->setDateOfBirth($addressData['birthday']);
        }

        if (!$addressPayload->valid()) {
            $this->logger->critical('Address payload invalid:', $addressPayload->listInvalidProperties());
            throw new InvalidPayloadException('Address payload invalid:' . json_encode($addressPayload->listInvalidProperties()));
        }

        return $addressPayload;
    }

    /**
     * One Shopware payment method can carry more than one configuration row: deleting a payment
     * method in the portal and recreating it under the same name yields a new configuration that
     * maps onto the same payment method, while the row of the deleted one stays behind as INACTIVE.
     * Confirming a transaction against the deleted configuration fails with "The entity with id …
     * is deleted and as such it cannot be modified anymore", so only ACTIVE rows may be used, most
     * recent first (updatedAt is null on a freshly inserted row, hence the createdAt tie-break).
     *
     * @param string $paymentMethodId
     * @param int $spaceId
     * @return PaymentMethodConfigurationEntity|null
     */
    protected function getPaymentConfiguration(string $paymentMethodId, int $spaceId): ?PaymentMethodConfigurationEntity
    {
        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('paymentMethodId', $paymentMethodId));
        $criteria->addFilter(new EqualsFilter('spaceId', $spaceId));
        $criteria->addFilter(new EqualsFilter('state', CreationEntityState::ACTIVE));
        $criteria->addSorting(new FieldSorting('updatedAt', FieldSorting::DESCENDING));
        $criteria->addSorting(new FieldSorting('createdAt', FieldSorting::DESCENDING));
        $criteria->setLimit(1);

        return $this->container->get('postfinancecheckout_payment_method_configuration.repository')
            ->search($criteria, $this->salesChannelContext->getContext())
            ->first();
    }

    /**
     * Generates the failure URL for payment transactions.
     * For headless clients (Store API), returns the client's returnUrl.
     * For Storefront, returns the recreate-cart route.
     *
     * @param string $orderId The order ID for the Storefront route.
     * @param string|null $returnUrl The client's return URL (used for headless).
     * @return string The failure URL.
     */
    protected function getFailUrl(string $orderId, ?string $returnUrl = null): string
    {
        // For headless clients (Store API) or custom integrations, we use the returnUrl so the client can handle the failure.
        // We detect "Standard Storefront" usage by checking if the returnUrl matches the standard Shopware 'finalize-transaction' route.
        // If it DOES match, we usually redirect to 'recreate-cart' for better error handling. (Storefront / Edit Order)
        // If it DOES NOT match (e.g. custom URL, headless URL), we return it as is.

        $isStandardShopwareUrl = strpos($returnUrl ?? '', 'payment/finalize-transaction') !== false;

        $request = $this->container->get('request_stack')->getCurrentRequest();
        $isJsonRequest = false;
        if ($request) {
            // Check for JSON preference
            $format = $request->getPreferredFormat();
            $contentTypes = $request->getAcceptableContentTypes();
            $isJsonRequest = $format === 'json' || in_array('application/json', $contentTypes);
        }

        if ($returnUrl) {
            // Case 1: Custom URL (Headless detection part 1)
            // If the URL is custom (not standard Shopware), we always respect it.
            if (!$isStandardShopwareUrl) {
                return $returnUrl;
            }

            // Case 2: Standard URL + JSON Request (Headless detection part 2)
            // If URL is standard BUT request prefers JSON, it's likely a headless app (Store API) being proxied.
            if ($isStandardShopwareUrl && $isJsonRequest) {
                return $returnUrl;
            }
        }

        // Default: Storefront (SystemSource, SalesChannelSource, or AdminSalesChannelApiSource via Edit Order/HTML)
        // We generate the recreate-cart route to restore the cart and show the error.
        return $this->container->get('router')->generate(
            'frontend.postfinancecheckout.checkout.recreate-cart',
            ['orderId' => $orderId,],
            UrlGeneratorInterface::ABSOLUTE_URL
        );
    }
}
