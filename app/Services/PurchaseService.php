<?php

namespace App\Services;

use App\Models\Item;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\Supplier;
use App\Models\User;
use Exception;
use Illuminate\Support\Facades\DB;

class PurchaseService
{
    private const DEFAULT_PURCHASE_TYPES = ['1001', '1002', '1003'];

    public function __construct(
        private CompanySettingService $companySettingService,
        private PaymentService $paymentService,
        private LocationService $locationService,
    ) {
    }

    public function getAllForUser(
        User $user,
        ?string $purchaseType = null,
        ?string $location = null,
        ?string $dateFrom = null,
        ?string $dateTo = null,
    ): array {
        $company = $this->companySettingService->getCompanyForUser($user);
        $companyId = $company->id;

        $query = Purchase::where('company_id', $companyId);
        $this->applyListFilters($query, $purchaseType, $location, $dateFrom, $dateTo);

        $purchases = $query
            ->with('items')
            ->orderByDesc('purchase_date')
            ->orderByDesc('id')
            ->get()
            ->map(fn (Purchase $p) => $this->formatPurchase($p));

        $summaryQuery = Purchase::where('company_id', $companyId);
        $this->applyListFilters($summaryQuery, $purchaseType, $location, $dateFrom, $dateTo);

        return [
            'purchases' => $purchases,
            'summary' => [
                'total_purchases' => $purchases->count(),
                'total_purchase_amount' => round((float) $summaryQuery->sum('amount'), 2),
            ],
            'filters' => $this->getFilterOptions($companyId),
            'payment_methods' => PaymentService::defaultPaymentMethods(),
        ];
    }

    public function getForUser(User $user, int $id): array
    {
        $purchase = $this->findForUser($user, $id);
        $purchase->load('items');

        return $this->formatPurchase($purchase);
    }

    public function createForUser(User $user, array $data): array
    {
        $company = $this->companySettingService->getCompanyForUser($user);

        return DB::transaction(function () use ($user, $company, $data) {
            $data['location'] = $this->locationService->assertValidForUser($user, $data['location'] ?? null);
            $payload = $this->buildAttributes($company->id, $data);
            $lines = $this->normalizeLineItems($company->id, $data['items'] ?? []);
            if ($lines === []) {
                throw new Exception('Add at least one product to the purchase.');
            }

            if ($lines !== []) {
                $payload['sub_total'] = round(array_sum(array_column($lines, 'line_total')), 2);
                $payload['amount'] = round($payload['sub_total'] - ($payload['discount'] ?? 0), 2);
            }

            $invoiceId = $payload['invoice_id'];
            if (Purchase::where('company_id', $company->id)->where('invoice_id', $invoiceId)->exists()) {
                throw new Exception('Invoice ID already exists.');
            }

            $purchase = Purchase::create($payload);
            $this->syncLineItems($purchase, $lines);
            $this->locationService->addStockForLines($company->id, $lines, $payload['location']);
            $this->paymentService->syncFromPurchase($purchase->fresh());

            return $this->formatPurchase($purchase->fresh()->load('items'));
        });
    }

    public function updateForUser(User $user, int $id, array $data): array
    {
        $purchase = $this->findForUser($user, $id);
        $purchase->load('items');

        return DB::transaction(function () use ($user, $purchase, $data) {
            $previousLocation = $purchase->location;
            $previousLines = $this->inventoryLinesFromPurchase($purchase);

            if (array_key_exists('location', $data)) {
                $data['location'] = $this->locationService->assertValidForUser($user, $data['location']);
            }
            $payload = $this->buildAttributes($purchase->company_id, $data, $purchase);
            $lines = $this->normalizeLineItems($purchase->company_id, $data['items'] ?? null);

            if ($lines !== null) {
                if ($lines === []) {
                    throw new Exception('Add at least one product to the purchase.');
                }
                $payload['sub_total'] = round(array_sum(array_column($lines, 'line_total')), 2);
                $payload['amount'] = round($payload['sub_total'] - ($payload['discount'] ?? 0), 2);
            }

            if (isset($payload['invoice_id'])) {
                $exists = Purchase::where('company_id', $purchase->company_id)
                    ->where('invoice_id', $payload['invoice_id'])
                    ->where('id', '!=', $purchase->id)
                    ->exists();
                if ($exists) {
                    throw new Exception('Invoice ID already exists.');
                }
            }

            $purchase->update($payload);
            $purchase->refresh();

            $newLocation = $purchase->location;

            if ($lines !== null) {
                $this->locationService->removeStockForLines($purchase->company_id, $previousLines, $previousLocation);
                $purchase->items()->delete();
                $this->syncLineItems($purchase, $lines);
                $this->locationService->addStockForLines($purchase->company_id, $lines, $newLocation);
            } elseif (isset($payload['location']) && $payload['location'] !== $previousLocation) {
                $this->locationService->removeStockForLines($purchase->company_id, $previousLines, $previousLocation);
                $this->locationService->addStockForLines($purchase->company_id, $previousLines, $newLocation);
            }

            $this->paymentService->syncFromPurchase($purchase->fresh());

            return $this->formatPurchase($purchase->fresh()->load('items'));
        });
    }

    public function deleteForUser(User $user, int $id): void
    {
        $purchase = $this->findForUser($user, $id);
        $purchase->load('items');
        $companyId = $purchase->company_id;
        $purchaseId = $purchase->id;

        DB::transaction(function () use ($purchase, $companyId, $purchaseId) {
            $this->locationService->removeStockForLines(
                $companyId,
                $this->inventoryLinesFromPurchase($purchase),
                $purchase->location
            );
            $purchase->delete();
            $this->paymentService->deleteBySource($companyId, PaymentService::SOURCE_PURCHASE, $purchaseId);
        });
    }

    public function getNextInvoiceIdForUser(User $user): string
    {
        $company = $this->companySettingService->getCompanyForUser($user);

        $max = Purchase::where('company_id', $company->id)
            ->where('invoice_id', 'like', 'INV-%')
            ->get()
            ->map(function (Purchase $p) {
                if (preg_match('/INV-(\d+)/', $p->invoice_id, $m)) {
                    return (int) $m[1];
                }

                return 0;
            })
            ->max();

        $next = ((int) $max) + 1;

        return 'INV-'.str_pad((string) max(1, $next), 4, '0', STR_PAD_LEFT);
    }

    private function normalizeLineItems(int $companyId, mixed $items): ?array
    {
        if ($items === null) {
            return null;
        }

        if (!is_array($items)) {
            return [];
        }

        $lines = [];
        foreach ($items as $row) {
            if (!is_array($row)) {
                continue;
            }
            $description = trim((string) ($row['description'] ?? ''));
            if ($description === '') {
                continue;
            }
            $qty = max(0.01, (float) ($row['qty'] ?? 1));
            $unitPrice = max(0, (float) ($row['unit_price'] ?? 0));
            $lineTotal = round($qty * $unitPrice, 2);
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

            $lines[] = [
                'item_id' => $itemId,
                'item_number' => $itemNumber ?: null,
                'description' => $description,
                'qty' => $qty,
                'unit_price' => $unitPrice,
                'line_total' => $lineTotal,
            ];
        }

        return $lines;
    }

    private function syncLineItems(Purchase $purchase, array $lines): void
    {
        foreach ($lines as $line) {
            PurchaseItem::create([
                'purchase_id' => $purchase->id,
                'item_id' => $line['item_id'],
                'item_number' => $line['item_number'],
                'description' => $line['description'],
                'qty' => $line['qty'],
                'unit_price' => $line['unit_price'],
                'line_total' => $line['line_total'],
            ]);
        }
    }

    /**
     * @return array<int, array{item_id: ?int, qty: float, unit_price: float}>
     */
    private function inventoryLinesFromPurchase(Purchase $purchase): array
    {
        $items = $purchase->relationLoaded('items') ? $purchase->items : $purchase->items()->get();

        return $items->map(fn (PurchaseItem $line) => [
            'item_id' => $line->item_id,
            'qty' => (float) $line->qty,
            'unit_price' => (float) $line->unit_price,
        ])->values()->all();
    }

    private function buildAttributes(int $companyId, array $data, ?Purchase $existing = null): array
    {
        $supplierName = trim((string) ($data['supplier_name'] ?? ''));
        $supplierId = $data['supplier_id'] ?? null;

        if ($supplierId) {
            $supplier = Supplier::where('company_id', $companyId)->where('id', $supplierId)->first();
            if ($supplier) {
                $supplierName = $supplier->first_name;
            }
        }

        if ($supplierName === '') {
            throw new Exception('Supplier name is required');
        }

        $subTotal = round((float) ($data['sub_total'] ?? 0), 2);
        $discount = round((float) ($data['discount'] ?? 0), 2);
        $amount = round((float) ($data['amount'] ?? ($subTotal - $discount)), 2);

        $invoiceId = trim((string) ($data['invoice_id'] ?? ''));
        if ($invoiceId === '' && !$existing) {
            throw new Exception('Invoice ID is required');
        }

        $payload = [
            'purchase_type' => trim((string) ($data['purchase_type'] ?? '1001')) ?: '1001',
            'location' => trim((string) ($data['location'] ?? 'Main Location')) ?: 'Main Location',
            'purchase_date' => $data['purchase_date'] ?? now()->toDateString(),
            'supplier_id' => $supplierId ?: null,
            'supplier_name' => $supplierName,
            'sub_total' => $subTotal,
            'discount' => $discount,
            'amount' => $amount,
            'payment_method' => $this->normalizePaymentMethod($data['payment_method'] ?? $existing?->payment_method ?? 'Cash'),
            'bank_id' => $data['bank_id'] ?? $existing?->bank_id ?? null,
            'cheque_number' => $data['cheque_number'] ?? $existing?->cheque_number ?? null,
            'net_terms' => $data['net_terms'] ?? null,
            'notes' => $data['notes'] ?? null,
        ];

        if ($invoiceId !== '') {
            $payload['invoice_id'] = $invoiceId;
        }

        if (!$existing) {
            $payload['company_id'] = $companyId;
        }

        return $payload;
    }

    private function getFilterOptions(int $companyId): array
    {
        $types = Purchase::where('company_id', $companyId)
            ->distinct()
            ->pluck('purchase_type')
            ->filter()
            ->values()
            ->all();

        $purchaseTypes = array_values(array_unique(array_merge(self::DEFAULT_PURCHASE_TYPES, $types)));

        $storedLocations = Purchase::where('company_id', $companyId)
            ->distinct()
            ->pluck('location')
            ->filter()
            ->values()
            ->all();

        $locations = $this->locationService->getOptionsForCompany($companyId, $storedLocations);

        return [
            'purchase_types' => $purchaseTypes,
            'locations' => $locations,
        ];
    }

    private function normalizePaymentMethod(?string $method): string
    {
        $value = trim((string) $method);
        $allowed = PaymentService::defaultPaymentMethods();

        return in_array($value, $allowed, true) ? $value : 'Cash';
    }

    private function findForUser(User $user, int $id): Purchase
    {
        $company = $this->companySettingService->getCompanyForUser($user);
        $purchase = Purchase::where('company_id', $company->id)->where('id', $id)->first();

        if (!$purchase) {
            throw new Exception('Purchase not found');
        }

        return $purchase;
    }

    private function applyListFilters(
        $query,
        ?string $purchaseType,
        ?string $location,
        ?string $dateFrom,
        ?string $dateTo,
    ): void {
        if ($purchaseType && $purchaseType !== 'all') {
            $query->where('purchase_type', $purchaseType);
        }
        if ($location && $location !== 'all') {
            $query->where('location', $location);
        }
        if ($dateFrom) {
            $query->whereDate('purchase_date', '>=', $dateFrom);
        }
        if ($dateTo) {
            $query->whereDate('purchase_date', '<=', $dateTo);
        }
    }

    private function formatPurchase(Purchase $purchase): array
    {
        $items = $purchase->relationLoaded('items')
            ? $purchase->items
            : $purchase->items()->get();

        $details = $items->map(fn (PurchaseItem $line) => [
            'item_number' => $line->item_number,
            'description' => $line->description,
            'qty' => (float) $line->qty,
            'unit_price' => (float) $line->unit_price,
            'discount' => 0,
            'net_price' => (float) $line->qty > 0
                ? round((float) $line->line_total / (float) $line->qty, 2)
                : (float) $line->unit_price,
            'amount' => (float) $line->line_total,
        ])->values()->all();

        return [
            'id' => $purchase->id,
            'purchase_type' => $purchase->purchase_type,
            'location' => $purchase->location,
            'purchase_date' => $purchase->purchase_date->format('Y-m-d'),
            'purchase_datetime' => ($purchase->created_at ?? $purchase->purchase_date)->format('d-m-Y H:i'),
            'invoice_id' => $purchase->invoice_id,
            'supplier_id' => $purchase->supplier_id,
            'supplier_name' => $purchase->supplier_name,
            'sub_total' => (float) $purchase->sub_total,
            'discount' => (float) $purchase->discount,
            'amount' => (float) $purchase->amount,
            'payment_method' => $purchase->payment_method ?? 'Cash',
            'bank_id' => $purchase->bank_id,
            'cheque_number' => $purchase->cheque_number,
            'net_terms' => $purchase->net_terms,
            'notes' => $purchase->notes,
            'items' => $items->map(fn (PurchaseItem $line) => [
                'id' => $line->id,
                'item_id' => $line->item_id,
                'item_number' => $line->item_number,
                'description' => $line->description,
                'qty' => (float) $line->qty,
                'unit_price' => (float) $line->unit_price,
                'line_total' => (float) $line->line_total,
            ])->values()->all(),
            'details' => $details,
        ];
    }
}
