<?php

namespace App\Services;

use App\Models\MerchOrder;
use App\Models\MerchOrderItem;
use App\Models\MerchProduct;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * R4-3: checkout for the Vooket merch store. The first purchase of a
 * `is_first_time_free` SKU per buyer is written as a complimentary order
 * (`is_complimentary = true`, `total = 0`) so the ledger stays clean.
 */
class MerchService
{
    /**
     * @param  array<int, array{product_id: int, quantity: int}>  $items
     * @param  array<string, mixed>  $shipping  ['name', 'phone', 'address', 'city', 'pincode']
     */
    public function checkout(User $buyerUser, string $buyerType, int $buyerId, array $items, array $shipping, float $shippingFee = 0.0, ?string $paymentReference = null): MerchOrder
    {
        if ($items === []) {
            throw new InvalidArgumentException('Cart is empty.');
        }

        return DB::transaction(function () use ($buyerUser, $buyerType, $buyerId, $items, $shipping, $shippingFee, $paymentReference) {
            $subtotal = 0.0;
            $lines = [];
            $isComplimentary = false;

            foreach ($items as $item) {
                $product = MerchProduct::whereKey($item['product_id'])->lockForUpdate()->firstOrFail();

                if (! $product->isAvailableTo($buyerType)) {
                    throw new InvalidArgumentException("Product {$product->sku} is not available for {$buyerType}.");
                }

                $qty = max(1, (int) $item['quantity']);

                if ($product->stock < $qty) {
                    throw new InvalidArgumentException("Not enough stock for {$product->sku}.");
                }

                $isFirstFreeHit = $qty === 1
                    && $product->is_first_time_free
                    && ! $this->hasPurchasedBefore($buyerType, $buyerId, $product->id);

                $unitPrice = $isFirstFreeHit ? 0.0 : (float) $product->price;
                $lineTotal = $unitPrice * $qty;

                $product->decrement('stock', $qty);

                $lines[] = [
                    'merch_product_id' => $product->id,
                    'quantity' => $qty,
                    'unit_price' => $unitPrice,
                    'line_total' => $lineTotal,
                ];
                $subtotal += $lineTotal;

                if ($isFirstFreeHit && count($items) === 1) {
                    $isComplimentary = true;
                }
            }

            $total = $subtotal + ($isComplimentary ? 0.0 : $shippingFee);

            $order = MerchOrder::create([
                'order_number' => 'MERCH-'.strtoupper(uniqid()),
                'buyer_type' => $buyerType,
                'buyer_id' => $buyerId,
                'buyer_user_id' => $buyerUser->id,
                'shipping_name' => $shipping['name'] ?? $buyerUser->name,
                'shipping_phone' => $shipping['phone'] ?? ($buyerUser->phone ?? ''),
                'shipping_address' => $shipping['address'] ?? '',
                'shipping_city' => $shipping['city'] ?? null,
                'shipping_pincode' => $shipping['pincode'] ?? null,
                'subtotal' => $subtotal,
                'shipping_fee' => $isComplimentary ? 0 : $shippingFee,
                'total' => $total,
                'payment_reference' => $isComplimentary ? null : $paymentReference,
                'status' => $isComplimentary || $paymentReference !== null ? MerchOrder::STATUS_PAID : MerchOrder::STATUS_PENDING,
                'is_complimentary' => $isComplimentary,
            ]);

            foreach ($lines as $line) {
                MerchOrderItem::create(array_merge($line, ['merch_order_id' => $order->id]));
            }

            return $order->fresh('items');
        });
    }

    private function hasPurchasedBefore(string $buyerType, int $buyerId, int $productId): bool
    {
        return MerchOrder::query()
            ->where('buyer_type', $buyerType)
            ->where('buyer_id', $buyerId)
            ->whereHas('items', fn ($q) => $q->where('merch_product_id', $productId))
            ->exists();
    }
}
