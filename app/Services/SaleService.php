<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\Item;
use App\Models\Offer;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\User;
use Exception;
use Illuminate\Support\Facades\DB;

class SaleService
{
    private const DEFAULT_TRANSACTION_TYPES = ['1001', '1002', '1003'];

    private const DEFAULT_SALES_TYPES = ['Retail', 'Wholesale', 'Credit Sale', 'Cash Sale'];

    public function __construct(
        private CompanySettingService $companySettingService,
        private PaymentService $paymentService,
        private LocationService $locationService,
        private OrderTransactionService $orderTransactionService,
        private HardwareSettingService $hardwareSettingService,
        private SaleReceiptService $saleReceiptService,
        private OfferDiscountService $offerDiscountService,
        private TaxSettingService $taxSettingService,
    ) {
    }

    public function getPosContextForUser(User $user): array
    {
        $company = $this->companySettingService->getCompanyForUser($user);

        return [
            'order_settings' => $this->orderTransactionService->getPosSettings($user),
            'hardware_settings' => $this->hardwareSettingService->getForUser($user),
            'print_context' => $this->saleReceiptService->getPrintContextForUser($user),
            'next_sales_id' => $this->getNextSalesIdForUser($user),
            'filters' => $this->getFilterOptions($company->id),
            'applicable_offers' => $this->offerDiscountService->getApplicableOffersForUser($user),
            'tax_settings' => $this->taxSettingService->getPosTaxContextForUser($user),
        ];
    }

    public function getReceiptForUser(User $user, int $saleId, ?string $language = null): array
    {
        return $this->saleReceiptService->getReceiptForUser($user, $saleId, $language);
    }

    public function buildReceiptFromSale(User $user, array $sale, ?string $language = null): array
    {
        return $this->saleReceiptService->buildReceiptFromSale($user, $sale, $language);
    }

    public function getHoldOrdersForUser(User $user, ?string $location = null): array
    {
        $company = $this->companySettingService->getCompanyForUser($user);
        $query = Sale::where('company_id', $company->id)
            ->where('order_status', OrderTransactionService::ORDER_STATUS_HOLD);

        if ($location && $location !== 'all') {
            $query->where('location', $location);
        }

        $sales = $query
            ->orderByDesc('updated_at')
            ->get()
            ->map(fn (Sale $s) => $this->formatSale($s->load('items')));

        return [
            'hold_orders' => $sales,
            'order_settings' => $this->orderTransactionService->getPosSettings($user),
        ];
    }

    public function completeHoldForUser(User $user, int $id, array $data = []): array
    {
        $sale = $this->findForUser($user, $id);
        if ($sale->order_status !== OrderTransactionService::ORDER_STATUS_HOLD) {
            throw new Exception('This sale is not on hold.');
        }

        $data['order_status'] = OrderTransactionService::ORDER_STATUS_COMPLETED;
        if (!isset($data['items'])) {
            $sale->load('items');
            $data['items'] = $sale->items->map(fn (SaleItem $line) => [
                'item_id' => $line->item_id,
                'item_number' => $line->item_number,
                'description' => $line->description,
                'qty' => (float) $line->qty,
                'unit_price' => (float) $line->unit_price,
                'imei_serial' => $line->imei_serial,
                'batch_id' => $line->batch_id,
                'secondary_uom' => $line->secondary_uom,
                'secondary_uom_qty' => $line->secondary_uom_qty !== null ? (float) $line->secondary_uom_qty : null,
                'additional_details' => $line->additional_details,
            ])->all();
        }

        return $this->updateForUser($user, $id, $data);
    }

    public function getAllForUser(
        User $user,
        ?string $transactionType = null,
        ?string $location = null,
        ?string $dateFrom = null,
        ?string $dateTo = null,
    ): array {
        $company = $this->companySettingService->getCompanyForUser($user);
        $companyId = $company->id;

        $query = Sale::where('company_id', $companyId);

        if ($transactionType && $transactionType !== 'all') {
            $query->where('transaction_type', $transactionType);
        }

        if ($location && $location !== 'all') {
            $query->where('location', $location);
        }

        if ($dateFrom) {
            $query->whereDate('sale_date', '>=', $dateFrom);
        }
        if ($dateTo) {
            $query->whereDate('sale_date', '<=', $dateTo);
        }

        $sales = $query
            ->with(['items', 'offer'])
            ->orderByDesc('sale_date')
            ->orderByDesc('id')
            ->get()
            ->map(fn (Sale $s) => $this->formatSale($s));

        $summaryQuery = Sale::where('company_id', $companyId);
        if ($transactionType && $transactionType !== 'all') {
            $summaryQuery->where('transaction_type', $transactionType);
        }
        if ($location && $location !== 'all') {
            $summaryQuery->where('location', $location);
        }
        if ($dateFrom) {
            $summaryQuery->whereDate('sale_date', '>=', $dateFrom);
        }
        if ($dateTo) {
            $summaryQuery->whereDate('sale_date', '<=', $dateTo);
        }

        return [
            'sales' => $sales,
            'summary' => [
                'total_orders' => $sales->count(),
                'total_sales_amount' => round((float) $summaryQuery->sum('net_amount'), 2),
            ],
            'filters' => $this->getFilterOptions($companyId),
            'order_settings' => $this->orderTransactionService->getPosSettings($user),
        ];
    }

    public function getForUser(User $user, int $id): array
    {
        $sale = $this->findForUser($user, $id);
        $sale->load('items');

        $formatted = $this->formatSale($sale);
        $formatted['order_settings'] = $this->orderTransactionService->getPosSettings($user);

        return $formatted;
    }

    public function createForUser(User $user, array $data): array
    {
        $company = $this->companySettingService->getCompanyForUser($user);

        return DB::transaction(function () use ($user, $company, $data) {
            $data['location'] = $this->locationService->assertValidForUser($user, $data['location'] ?? null);
            $payload = $this->buildAttributes($company->id, $data);
            $payload['company_id'] = $company->id;
            $rawLines = $this->parseRawLineItems($company->id, $data['items'] ?? []);
            if ($rawLines === []) {
                throw new Exception('Add at least one product to the sale.');
            }

            $applied = $this->orderTransactionService->applySaleRules($user, $payload, $rawLines, true);
            $lines = $applied['lines'];
            $allowNegative = (bool) ($applied['payload']['_allow_negative_inventory'] ?? false);
            $skipStockPayment = (bool) ($applied['payload']['_skip_stock_and_payment'] ?? false);
            $payload = $this->stripInternalSaleKeys($applied['payload']);
            $payload['company_id'] = $company->id;

            $salesId = $payload['sales_id'];
            if (Sale::where('company_id', $company->id)->where('sales_id', $salesId)->exists()) {
                throw new Exception('Sales ID already exists.');
            }

            $sale = Sale::create($payload);
            $this->syncLineItems($sale, $lines);

            if (!$skipStockPayment) {
                $this->applyStockMovementForCompletedSale(
                    $company->id,
                    $lines,
                    $payload['location'],
                    (string) $payload['transaction_type'],
                    $allowNegative,
                );
                $this->paymentService->syncFromSale($sale->fresh());
            }

            return $this->formatSale($sale->fresh()->load('items'));
        });
    }

    public function updateForUser(User $user, int $id, array $data): array
    {
        $sale = $this->findForUser($user, $id);
        $sale->load('items');

        return DB::transaction(function () use ($user, $sale, $data) {
            if ($sale->order_status === OrderTransactionService::ORDER_STATUS_HOLD) {
                $this->orderTransactionService->assertHoldModificationAllowed(
                    $user,
                    $sale,
                    'update',
                    $data['hold_pin'] ?? null,
                );
            }

            $previousLocation = $sale->location;
            $previousLines = $this->inventoryLinesFromSale($sale);
            $hadStockMovement = $sale->order_status === OrderTransactionService::ORDER_STATUS_COMPLETED;
            $previousTransactionType = (string) $sale->transaction_type;

            if (array_key_exists('location', $data)) {
                $data['location'] = $this->locationService->assertValidForUser($user, $data['location']);
            }
            $payload = $this->buildAttributes($sale->company_id, $data, $sale);
            $payload['company_id'] = $sale->company_id;

            $rawLines = null;
            if (array_key_exists('items', $data)) {
                $rawLines = $this->parseRawLineItems($sale->company_id, $data['items'] ?? []);
                if ($rawLines === []) {
                    throw new Exception('Add at least one product to the sale.');
                }
            }

            $lines = null;
            $allowNegative = false;
            $skipStockPayment = $sale->order_status !== OrderTransactionService::ORDER_STATUS_COMPLETED;

            if ($rawLines !== null) {
                $applied = $this->orderTransactionService->applySaleRules($user, $payload, $rawLines, false, $sale);
                $payload = $this->stripInternalSaleKeys($applied['payload']);
                $lines = $applied['lines'];
                $allowNegative = (bool) ($applied['payload']['_allow_negative_inventory'] ?? false);
                $skipStockPayment = (bool) ($applied['payload']['_skip_stock_and_payment'] ?? false);
            } elseif ($this->hasPricingOrChargeChanges($data)) {
                $sale->load('items');
                $existingLines = $this->parseRawLineItems($sale->company_id, $sale->items->map(fn (SaleItem $line) => [
                    'item_id' => $line->item_id,
                    'item_number' => $line->item_number,
                    'description' => $line->description,
                    'qty' => (float) $line->qty,
                    'unit_price' => (float) $line->unit_price,
                ])->all());
                $applied = $this->orderTransactionService->applySaleRules($user, $payload, $existingLines, false, $sale);
                $payload = $this->stripInternalSaleKeys($applied['payload']);
                $skipStockPayment = (bool) ($applied['payload']['_skip_stock_and_payment'] ?? false);
            }

            if (isset($payload['sales_id'])) {
                $exists = Sale::where('company_id', $sale->company_id)
                    ->where('sales_id', $payload['sales_id'])
                    ->where('id', '!=', $sale->id)
                    ->exists();
                if ($exists) {
                    throw new Exception('Sales ID already exists.');
                }
            }

            $completingHold = ($sale->order_status === OrderTransactionService::ORDER_STATUS_HOLD)
                && (($payload['order_status'] ?? '') === OrderTransactionService::ORDER_STATUS_COMPLETED);

            $sale->update($payload);
            $sale->refresh();

            $newLocation = $sale->location;
            $willDeductStock = !$skipStockPayment && (
                $completingHold
                || $sale->order_status === OrderTransactionService::ORDER_STATUS_COMPLETED
            );

            $newTransactionType = (string) ($payload['transaction_type'] ?? $sale->transaction_type);

            if ($lines !== null) {
                if ($hadStockMovement) {
                    $this->revertStockMovementForCompletedSale(
                        $sale->company_id,
                        $previousLines,
                        $previousLocation,
                        $previousTransactionType,
                    );
                }
                $sale->items()->delete();
                $this->syncLineItems($sale, $lines);
                if ($willDeductStock) {
                    $this->applyStockMovementForCompletedSale(
                        $sale->company_id,
                        $lines,
                        $newLocation,
                        $newTransactionType,
                        $allowNegative,
                    );
                }
            } elseif (isset($payload['location']) && $payload['location'] !== $previousLocation && $hadStockMovement && $willDeductStock) {
                $this->revertStockMovementForCompletedSale(
                    $sale->company_id,
                    $previousLines,
                    $previousLocation,
                    $previousTransactionType,
                );
                $this->applyStockMovementForCompletedSale(
                    $sale->company_id,
                    $previousLines,
                    $newLocation,
                    $newTransactionType,
                    $allowNegative,
                );
            }

            if ($willDeductStock) {
                $this->paymentService->syncFromSale($sale->fresh());
            } elseif ($sale->order_status !== OrderTransactionService::ORDER_STATUS_COMPLETED) {
                $this->paymentService->deleteBySource($sale->company_id, PaymentService::SOURCE_SALE, $sale->id);
            }

            return $this->formatSale($sale->fresh()->load('items'));
        });
    }

    public function deleteForUser(User $user, int $id, ?string $holdPin = null): void
    {
        $sale = $this->findForUser($user, $id);
        $sale->load('items');

        if ($sale->order_status === OrderTransactionService::ORDER_STATUS_HOLD) {
            $this->orderTransactionService->assertHoldModificationAllowed($user, $sale, 'delete', $holdPin);
        }

        $companyId = $sale->company_id;
        $saleId = $sale->id;

        DB::transaction(function () use ($sale, $companyId, $saleId) {
            if ($sale->order_status === OrderTransactionService::ORDER_STATUS_COMPLETED) {
                $this->revertStockMovementForCompletedSale(
                    $companyId,
                    $this->inventoryLinesFromSale($sale),
                    $sale->location,
                    (string) $sale->transaction_type,
                );
            }
            $sale->delete();
            $this->paymentService->deleteBySource($companyId, PaymentService::SOURCE_SALE, $saleId);
        });
    }

    public function verifyRefundCardForUser(User $user, ?string $last4): void
    {
        $this->orderTransactionService->assertRefundCardVerification($user, $last4);
    }

    public function getNextSalesIdForUser(User $user): string
    {
        $company = $this->companySettingService->getCompanyForUser($user);

        $max = Sale::where('company_id', $company->id)
            ->where('sales_id', 'like', 'SAL-%')
            ->get()
            ->map(function (Sale $s) {
                if (preg_match('/SAL-(\d+)/', $s->sales_id, $m)) {
                    return (int) $m[1];
                }

                return 0;
            })
            ->max();

        $next = ((int) $max) + 1;

        return 'SAL-'.str_pad((string) max(1, $next), 4, '0', STR_PAD_LEFT);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function parseRawLineItems(int $companyId, mixed $items): array
    {
        if (!is_array($items)) {
            return [];
        }

        $lines = [];
        foreach ($items as $row) {
            if (!is_array($row)) {
                continue;
            }
            $description = trim((string) ($row['description'] ?? ''));
            $itemId = isset($row['item_id']) && $row['item_id'] !== '' ? (int) $row['item_id'] : null;
            $itemNumber = trim((string) ($row['item_number'] ?? ''));

            if ($itemId) {
                $item = Item::where('company_id', $companyId)->where('id', $itemId)->first();
                if ($item) {
                    $itemNumber = $item->item_number;
                    if ($description === '' || $description === $itemNumber) {
                        $description = $item->description;
                    }
                }
            }

            if ($description === '') {
                continue;
            }

            $lines[] = array_merge($row, [
                'item_id' => $itemId,
                'item_number' => $itemNumber ?: null,
                'description' => $description,
                'qty' => max(0.01, (float) ($row['qty'] ?? 1)),
                'unit_price' => max(0, (float) ($row['unit_price'] ?? 0)),
            ]);
        }

        return $lines;
    }

    private function syncLineItems(Sale $sale, array $lines): void
    {
        foreach ($lines as $line) {
            SaleItem::create([
                'sale_id' => $sale->id,
                'item_id' => $line['item_id'],
                'item_number' => $line['item_number'],
                'description' => $line['description'],
                'qty' => $line['qty'],
                'unit_price' => $line['unit_price'],
                'line_total' => $line['line_total'],
                'imei_serial' => $line['imei_serial'] ?? null,
                'batch_id' => $line['batch_id'] ?? null,
                'secondary_uom' => $line['secondary_uom'] ?? null,
                'secondary_uom_qty' => $line['secondary_uom_qty'] ?? null,
                'additional_details' => $line['additional_details'] ?? null,
                'purchase_price' => $line['purchase_price'] ?? null,
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function stripInternalSaleKeys(array $payload): array
    {
        unset($payload['_allow_negative_inventory'], $payload['_skip_stock_and_payment']);

        return $payload;
    }

    private function hasPricingOrChargeChanges(array $data): bool
    {
        return array_key_exists('discount', $data)
            || array_key_exists('service_charge', $data)
            || array_key_exists('payment_method', $data)
            || array_key_exists('pricing_mode', $data)
            || array_key_exists('order_status', $data);
    }

    /**
     * @return array<int, array{item_id: ?int, qty: float}>
     */
    private function inventoryLinesFromSale(Sale $sale): array
    {
        $items = $sale->relationLoaded('items') ? $sale->items : $sale->items()->get();

        return $items->map(fn (SaleItem $line) => [
            'item_id' => $line->item_id,
            'qty' => (float) $line->qty,
        ])->values()->all();
    }

    private function buildAttributes(int $companyId, array $data, ?Sale $existing = null): array
    {
        $customerName = trim((string) ($data['customer_name'] ?? ''));
        $customerId = $data['customer_id'] ?? null;

        if ($customerId) {
            $customer = Customer::where('company_id', $companyId)->where('id', $customerId)->first();
            if ($customer) {
                $customerName = $customer->customer_name
                    ?: $customer->business_name
                    ?: $customer->first_name
                    ?: $customerName;
            }
        }

        $subTotal = round((float) ($data['sub_total'] ?? 0), 2);
        $discount = round((float) ($data['discount'] ?? 0), 2);
        $vatAmount = round((float) ($data['vat_amount'] ?? $existing?->vat_amount ?? 0), 2);
        $netAmount = round(
            (float) ($data['net_amount'] ?? ($subTotal - $discount + $vatAmount)),
            2
        );

        $salesId = trim((string) ($data['sales_id'] ?? ''));
        if ($salesId === '' && !$existing) {
            throw new Exception('Sales ID is required');
        }

        $orderStatus = strtolower(trim((string) ($data['order_status'] ?? $existing?->order_status ?? OrderTransactionService::ORDER_STATUS_COMPLETED)));
        if (!in_array($orderStatus, [
            OrderTransactionService::ORDER_STATUS_COMPLETED,
            OrderTransactionService::ORDER_STATUS_HOLD,
            OrderTransactionService::ORDER_STATUS_QUOTATION,
        ], true)) {
            $orderStatus = OrderTransactionService::ORDER_STATUS_COMPLETED;
        }

        $pricingMode = strtolower(trim((string) ($data['pricing_mode'] ?? $existing?->pricing_mode ?? 'retail')));
        if (!in_array($pricingMode, ['retail', 'wholesale'], true)) {
            $pricingMode = 'retail';
        }

        $payload = [
            'transaction_type' => trim((string) ($data['transaction_type'] ?? '1001')) ?: '1001',
            'order_status' => $orderStatus,
            'sales_type' => trim((string) ($data['sales_type'] ?? 'Retail')) ?: 'Retail',
            'pricing_mode' => $pricingMode,
            'location' => trim((string) ($data['location'] ?? 'Main Location')) ?: 'Main Location',
            'sale_date' => $data['sale_date'] ?? now()->toDateString(),
            'customer_id' => $customerId ?: null,
            'customer_name' => $customerName ?: null,
            'sub_total' => $subTotal,
            'discount' => $discount,
            'vat_amount' => $vatAmount,
            'vat_rate_id' => isset($data['vat_rate_id']) && $data['vat_rate_id'] !== ''
                ? (int) $data['vat_rate_id']
                : ($existing?->vat_rate_id ?? null),
            'service_charge' => round((float) ($data['service_charge'] ?? $existing?->service_charge ?? 0), 2),
            'card_payment_charge' => round((float) ($data['card_payment_charge'] ?? $existing?->card_payment_charge ?? 0), 2),
            'net_amount' => $netAmount,
            'offer_applied' => (bool) ($data['offer_applied'] ?? $existing?->offer_applied ?? false),
            'offer_id' => isset($data['offer_id']) && $data['offer_id'] !== ''
                ? (int) $data['offer_id']
                : ($existing?->offer_id ?? null),
            'offer_promo_code' => isset($data['offer_promo_code'])
                ? (trim((string) $data['offer_promo_code']) ?: null)
                : ($existing?->offer_promo_code ?? null),
            'payment_method' => trim((string) ($data['payment_method'] ?? 'Cash')) ?: 'Cash',
            'refund_card_last4' => $data['refund_card_last4'] ?? $existing?->refund_card_last4,
            'amount_received' => isset($data['amount_received'])
                ? round((float) $data['amount_received'], 2)
                : null,
            'bank_id' => $data['bank_id'] ?? null,
            'cheque_number' => $data['cheque_number'] ?? null,
            'notes' => $data['notes'] ?? null,
        ];

        if ($salesId !== '') {
            $payload['sales_id'] = $salesId;
        }

        if (!$existing) {
            $payload['company_id'] = $companyId;
        }

        return $payload;
    }

    private function getFilterOptions(int $companyId): array
    {
        $types = Sale::where('company_id', $companyId)
            ->distinct()
            ->pluck('transaction_type')
            ->filter()
            ->values()
            ->all();

        $transactionTypes = array_values(array_unique(array_merge(self::DEFAULT_TRANSACTION_TYPES, $types)));

        $salesTypes = Sale::where('company_id', $companyId)
            ->distinct()
            ->pluck('sales_type')
            ->filter()
            ->values()
            ->all();

        $salesTypes = array_values(array_unique(array_merge(self::DEFAULT_SALES_TYPES, $salesTypes)));

        $storedLocations = Sale::where('company_id', $companyId)
            ->distinct()
            ->pluck('location')
            ->filter()
            ->values()
            ->all();

        $locations = $this->locationService->getOptionsForCompany($companyId, $storedLocations);

        return [
            'transaction_types' => $transactionTypes,
            'sales_types' => $salesTypes,
            'locations' => $locations,
            'payment_methods' => PaymentService::defaultPaymentMethods(),
        ];
    }

    private function findForUser(User $user, int $id): Sale
    {
        $company = $this->companySettingService->getCompanyForUser($user);
        $sale = Sale::where('company_id', $company->id)->where('id', $id)->first();

        if (!$sale) {
            throw new Exception('Sale not found');
        }

        return $sale;
    }

    /**
     * @param  array<int, array{item_id: ?int, qty: float, unit_price?: float}>  $lines
     */
    private function applyStockMovementForCompletedSale(
        int $companyId,
        array $lines,
        string $location,
        string $transactionType,
        bool $allowNegativeInventory,
    ): void {
        if (OrderTransactionService::isSalesReturn($transactionType)) {
            $this->locationService->addStockForLines($companyId, $lines, $location);

            return;
        }

        $this->locationService->removeStockForLines(
            $companyId,
            $lines,
            $location,
            $allowNegativeInventory,
        );
    }

    /**
     * @param  array<int, array{item_id: ?int, qty: float, unit_price?: float}>  $lines
     */
    private function revertStockMovementForCompletedSale(
        int $companyId,
        array $lines,
        string $location,
        string $transactionType,
    ): void {
        if (OrderTransactionService::isSalesReturn($transactionType)) {
            $this->locationService->removeStockForLines($companyId, $lines, $location, true);

            return;
        }

        $this->locationService->addStockForLines($companyId, $lines, $location);
    }

    private function formatSale(Sale $sale): array
    {
        $items = $sale->relationLoaded('items')
            ? $sale->items
            : $sale->items()->get();

        return [
            'id' => $sale->id,
            'transaction_type' => $sale->transaction_type,
            'order_status' => $sale->order_status ?? OrderTransactionService::ORDER_STATUS_COMPLETED,
            'sales_type' => $sale->sales_type,
            'pricing_mode' => $sale->pricing_mode ?? 'retail',
            'location' => $sale->location,
            'sale_date' => $sale->sale_date->format('Y-m-d'),
            'sale_datetime' => ($sale->created_at ?? $sale->sale_date)->format('d-m-Y H:i'),
            'sales_id' => $sale->sales_id,
            'customer_id' => $sale->customer_id,
            'customer_name' => $sale->customer_name,
            'sub_total' => (float) $sale->sub_total,
            'discount' => (float) $sale->discount,
            'vat_amount' => (float) ($sale->vat_amount ?? 0),
            'vat_rate_id' => $sale->vat_rate_id,
            'service_charge' => (float) ($sale->service_charge ?? 0),
            'card_payment_charge' => (float) ($sale->card_payment_charge ?? 0),
            'net_amount' => (float) $sale->net_amount,
            'offer_applied' => (bool) ($sale->offer_applied ?? false),
            'offer_id' => $sale->offer_id,
            'offer_promo_code' => $sale->offer_promo_code,
            'offer_name' => $sale->relationLoaded('offer') && $sale->offer
                ? $sale->offer->name
                : ($sale->offer_id ? Offer::find($sale->offer_id)?->name : null),
            'payment_method' => $sale->payment_method,
            'amount_received' => $sale->amount_received !== null ? (float) $sale->amount_received : null,
            'bank_id' => $sale->bank_id,
            'cheque_number' => $sale->cheque_number,
            'refund_card_last4' => $sale->refund_card_last4,
            'notes' => $sale->notes,
            'items' => $items->map(fn (SaleItem $line) => [
                'id' => $line->id,
                'item_id' => $line->item_id,
                'item_number' => $line->item_number,
                'description' => $line->description,
                'qty' => (float) $line->qty,
                'unit_price' => (float) $line->unit_price,
                'line_total' => (float) $line->line_total,
                'imei_serial' => $line->imei_serial,
                'batch_id' => $line->batch_id,
                'secondary_uom' => $line->secondary_uom,
                'secondary_uom_qty' => $line->secondary_uom_qty !== null ? (float) $line->secondary_uom_qty : null,
                'additional_details' => $line->additional_details,
                'purchase_price' => $line->purchase_price !== null ? (float) $line->purchase_price : null,
            ])->values()->all(),
        ];
    }
}
