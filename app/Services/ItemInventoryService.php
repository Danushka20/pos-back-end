<?php

namespace App\Services;

use App\Models\InventoryMovement;
use App\Models\Item;
use App\Models\ItemAdditionalCharge;
use App\Models\ItemBatch;
use App\Models\PurchaseItem;
use App\Models\SaleItem;
use App\Models\User;
use Exception;
use Illuminate\Support\Facades\DB;

class ItemInventoryService
{
    public function __construct(
        private CompanySettingService $companySettingService,
        private InventorySettingService $inventorySettingService,
        private ItemService $itemService,
    ) {
    }

    public function getHistoryForUser(User $user, int $itemId, int $limit = 100): array
    {
        $item = $this->findItemForUser($user, $itemId);
        $companyId = $item->company_id;

        $movements = InventoryMovement::where('company_id', $companyId)
            ->where('item_id', $item->id)
            ->orderByDesc('created_at')
            ->limit($limit)
            ->get()
            ->map(fn (InventoryMovement $m) => $this->formatMovement($m));

        $sales = SaleItem::where('item_id', $item->id)
            ->whereHas('sale', fn ($q) => $q->where('company_id', $companyId))
            ->with('sale:id,sales_id,sale_date,location,transaction_type')
            ->orderByDesc('created_at')
            ->limit($limit)
            ->get()
            ->map(function (SaleItem $line) {
                $sale = $line->sale;
                $isReturn = $sale && ($sale->transaction_type ?? '') === '1002';

                return [
                    'source' => 'sale',
                    'movement_type' => $isReturn ? 'return' : 'sale',
                    'reference_label' => $sale?->sales_id ?? '—',
                    'reference_id' => $sale?->id,
                    'location' => $sale?->location,
                    'qty_change' => $isReturn ? (float) $line->qty : -(float) $line->qty,
                    'unit_cost' => (float) ($line->purchase_price ?? $line->unit_price ?? 0),
                    'notes' => $line->description,
                    'created_at' => $line->created_at?->format('Y-m-d H:i:s'),
                ];
            });

        $purchases = PurchaseItem::where('item_id', $item->id)
            ->whereHas('purchase', fn ($q) => $q->where('company_id', $companyId))
            ->with('purchase:id,invoice_id,purchase_date,location')
            ->orderByDesc('created_at')
            ->limit($limit)
            ->get()
            ->map(fn (PurchaseItem $line) => [
                'source' => 'purchase',
                'movement_type' => 'purchase',
                'reference_label' => $line->purchase?->invoice_id ?? '—',
                'reference_id' => $line->purchase?->id,
                'location' => $line->purchase?->location,
                'qty_change' => (float) $line->qty,
                'unit_cost' => (float) $line->unit_price,
                'notes' => $line->description,
                'created_at' => $line->created_at?->format('Y-m-d H:i:s'),
            ]);

        $rows = collect()
            ->merge($movements)
            ->merge($sales)
            ->merge($purchases)
            ->sortByDesc('created_at')
            ->values()
            ->take($limit)
            ->all();

        return [
            'item' => $this->itemService->getForUser($user, $itemId),
            'history' => $rows,
        ];
    }

    public function getCostViewForUser(User $user, int $itemId): array
    {
        $item = $this->itemService->getForUser($user, $itemId);
        $qty = (float) ($item['qty'] ?? 0);
        $unitCost = (float) ($item['unit_cost'] ?? 0);
        $purchase = (float) ($item['purchase_price'] ?? 0);
        $selling = (float) ($item['selling_price'] ?? 0);

        return [
            'item' => $item,
            'costing' => [
                'costing_method' => $item['costing_method'] ?? 'FIFO',
                'bid' => $item['bid'] ?? $unitCost,
                'unit_cost' => $unitCost,
                'last_purchase_price' => $item['last_purchase_price'] ?? $purchase,
                'purchase_price' => $purchase,
                'selling_price' => $selling,
                'qty_on_hand' => $qty,
                'inventory_value' => round($qty * $unitCost, 2),
                'margin_percent' => $item['margin_percent'] ?? 0,
                'markup_percent' => $item['markup_percent'] ?? 0,
                'profit_per_unit' => $item['profit'] ?? round($selling - $purchase, 2),
            ],
        ];
    }

    public function adjustInventoryForUser(User $user, int $itemId, array $data): array
    {
        $item = $this->findItemForUser($user, $itemId);

        if (!$item->track_with_inventory) {
            throw new Exception('This item is not tracked with inventory.');
        }

        return DB::transaction(function () use ($user, $item, $data) {
            $item->refresh();
            $qtyBefore = (float) $item->qty;
            $newQty = isset($data['new_qty'])
                ? max(0, (float) $data['new_qty'])
                : $qtyBefore + (float) ($data['qty_change'] ?? 0);
            $newQty = max(0, $newQty);
            $qtyChange = round($newQty - $qtyBefore, 2);

            if ($qtyChange == 0.0) {
                throw new Exception('Quantity did not change.');
            }

            $settings = $this->inventorySettingService->getForUser($user);
            $unitCost = $this->resolveUnitCostFromItem($item, $settings['costing_method'] ?? 'FIFO');

            $item->qty = $newQty;
            $item->save();

            InventoryMovement::create([
                'company_id' => $item->company_id,
                'item_id' => $item->id,
                'movement_type' => InventoryMovement::TYPE_ADJUSTMENT,
                'reference_label' => 'Manual adjustment',
                'location' => $item->location,
                'qty_before' => $qtyBefore,
                'qty_change' => $qtyChange,
                'qty_after' => $newQty,
                'unit_cost' => $unitCost,
                'notes' => $data['notes'] ?? null,
                'user_id' => $user->id,
            ]);

            return $this->itemService->getForUser($user, $item->id);
        });
    }

    public function writeOffForUser(User $user, int $itemId, array $data): array
    {
        $item = $this->findItemForUser($user, $itemId);

        if (!$item->track_with_inventory) {
            throw new Exception('This item is not tracked with inventory.');
        }

        $writeOffQty = max(0.01, (float) ($data['qty'] ?? 0));
        if ($writeOffQty <= 0) {
            throw new Exception('Write-off quantity must be greater than zero.');
        }

        return DB::transaction(function () use ($user, $item, $data, $writeOffQty) {
            $item->refresh();
            $qtyBefore = (float) $item->qty;
            if ($writeOffQty > $qtyBefore) {
                throw new Exception('Write-off quantity cannot exceed stock on hand.');
            }

            $newQty = round($qtyBefore - $writeOffQty, 2);
            $settings = $this->inventorySettingService->getForUser($user);
            $unitCost = $this->resolveUnitCostFromItem($item, $settings['costing_method'] ?? 'FIFO');

            $item->qty = $newQty;
            $item->save();

            InventoryMovement::create([
                'company_id' => $item->company_id,
                'item_id' => $item->id,
                'movement_type' => InventoryMovement::TYPE_WRITE_OFF,
                'reference_label' => 'Write-off',
                'location' => $item->location,
                'qty_before' => $qtyBefore,
                'qty_change' => -$writeOffQty,
                'qty_after' => $newQty,
                'unit_cost' => $unitCost,
                'notes' => $data['notes'] ?? null,
                'user_id' => $user->id,
            ]);

            return $this->itemService->getForUser($user, $item->id);
        });
    }

    public function getBatchesForUser(User $user, int $itemId): array
    {
        $item = $this->findItemForUser($user, $itemId);

        $batches = ItemBatch::where('company_id', $item->company_id)
            ->where('item_id', $item->id)
            ->orderByDesc('created_at')
            ->get()
            ->map(fn (ItemBatch $b) => $this->formatBatch($b));

        return [
            'item' => $this->itemService->getForUser($user, $itemId),
            'batches' => $batches,
        ];
    }

    public function createBatchForUser(User $user, int $itemId, array $data): array
    {
        $item = $this->findItemForUser($user, $itemId);
        $batchNumber = trim((string) ($data['batch_number'] ?? ''));

        if ($batchNumber === '') {
            $batchNumber = 'BATCH-'.now()->format('YmdHis');
        }

        $exists = ItemBatch::where('item_id', $item->id)
            ->where('batch_number', $batchNumber)
            ->exists();
        if ($exists) {
            throw new Exception('Batch number already exists for this item.');
        }

        $qty = max(0, (float) ($data['qty'] ?? 0));

        return DB::transaction(function () use ($user, $item, $data, $batchNumber, $qty) {
            $batch = ItemBatch::create([
                'company_id' => $item->company_id,
                'item_id' => $item->id,
                'batch_number' => $batchNumber,
                'location' => $data['location'] ?? $item->location,
                'qty' => $qty,
                'purchase_price' => max(0, (float) ($data['purchase_price'] ?? $item->purchase_price ?? 0)),
                'expiry_date' => $data['expiry_date'] ?? null,
                'notes' => $data['notes'] ?? null,
            ]);

            if ($qty > 0 && $item->track_with_inventory) {
                $qtyBefore = (float) $item->qty;
                $item->qty = round($qtyBefore + $qty, 2);
                $item->save();

                InventoryMovement::create([
                    'company_id' => $item->company_id,
                    'item_id' => $item->id,
                    'movement_type' => InventoryMovement::TYPE_OPENING,
                    'reference_type' => 'item_batch',
                    'reference_id' => $batch->id,
                    'reference_label' => $batchNumber,
                    'location' => $batch->location,
                    'qty_before' => $qtyBefore,
                    'qty_change' => $qty,
                    'qty_after' => (float) $item->qty,
                    'unit_cost' => (float) $batch->purchase_price,
                    'notes' => 'New batch stock',
                    'user_id' => $user->id,
                ]);
            }

            return [
                'batch' => $this->formatBatch($batch),
                'item' => $this->itemService->getForUser($user, $item->id),
            ];
        });
    }

    public function getAdditionalChargesForUser(User $user, int $itemId): array
    {
        $item = $this->findItemForUser($user, $itemId);

        $charges = ItemAdditionalCharge::where('company_id', $item->company_id)
            ->where('item_id', $item->id)
            ->orderBy('name')
            ->get()
            ->map(fn (ItemAdditionalCharge $c) => $this->formatCharge($c));

        return [
            'item_id' => $item->id,
            'charges' => $charges,
        ];
    }

    public function saveAdditionalChargesForUser(User $user, int $itemId, array $charges): array
    {
        $item = $this->findItemForUser($user, $itemId);

        DB::transaction(function () use ($item, $charges) {
            ItemAdditionalCharge::where('item_id', $item->id)->delete();

            foreach ($charges as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $name = trim((string) ($row['name'] ?? ''));
                if ($name === '') {
                    continue;
                }
                ItemAdditionalCharge::create([
                    'company_id' => $item->company_id,
                    'item_id' => $item->id,
                    'name' => $name,
                    'amount' => max(0, (float) ($row['amount'] ?? 0)),
                    'charge_type' => in_array($row['charge_type'] ?? 'fixed', ['fixed', 'percent'], true)
                        ? $row['charge_type']
                        : 'fixed',
                    'is_active' => (bool) ($row['is_active'] ?? true),
                ]);
            }
        });

        return $this->getAdditionalChargesForUser($user, $itemId);
    }

    private function findItemForUser(User $user, int $id): Item
    {
        $company = $this->companySettingService->getCompanyForUser($user);
        $item = Item::where('company_id', $company->id)->where('id', $id)->first();

        if (!$item) {
            throw new Exception('Item not found');
        }

        return $item;
    }

    private function resolveUnitCostFromItem(Item $item, string $costingMethod): float
    {
        $purchase = (float) ($item->purchase_price ?? 0);

        return round($purchase, 2);
    }

    private function formatMovement(InventoryMovement $m): array
    {
        return [
            'source' => 'movement',
            'movement_type' => $m->movement_type,
            'reference_label' => $m->reference_label,
            'reference_id' => $m->reference_id,
            'location' => $m->location,
            'qty_before' => (float) $m->qty_before,
            'qty_change' => (float) $m->qty_change,
            'qty_after' => (float) $m->qty_after,
            'unit_cost' => (float) ($m->unit_cost ?? 0),
            'notes' => $m->notes,
            'created_at' => $m->created_at?->format('Y-m-d H:i:s'),
        ];
    }

    private function formatBatch(ItemBatch $b): array
    {
        return [
            'id' => $b->id,
            'batch_number' => $b->batch_number,
            'location' => $b->location,
            'qty' => (float) $b->qty,
            'purchase_price' => (float) $b->purchase_price,
            'expiry_date' => $b->expiry_date?->format('Y-m-d'),
            'notes' => $b->notes,
            'created_at' => $b->created_at?->format('Y-m-d H:i:s'),
        ];
    }

    private function formatCharge(ItemAdditionalCharge $c): array
    {
        return [
            'id' => $c->id,
            'name' => $c->name,
            'amount' => (float) $c->amount,
            'charge_type' => $c->charge_type,
            'is_active' => (bool) $c->is_active,
        ];
    }
}
