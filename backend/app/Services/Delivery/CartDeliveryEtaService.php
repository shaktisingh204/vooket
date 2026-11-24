<?php

namespace App\Services\Delivery;

use App\Models\Address;
use App\Models\Cart;
use App\Models\Restaurant;
use App\Models\Store;

/**
 * The server's distance and delivery-time quote for a cart: the outlet the
 * cart's items come from, to the cart's delivery address. Food carts use the
 * restaurant estimate ({@see FoodRestaurantEtaService}), grocery carts the
 * store estimate ({@see GroceryStoreEtaService}); both return the same
 * `delivery_eta` payload, including the routed `travel_distance_km`, so the
 * cart never has to work out a straight-line ETA of its own.
 */
class CartDeliveryEtaService
{
    public function __construct(
        private FoodRestaurantEtaService $foodEta,
        private GroceryStoreEtaService $groceryEta,
    ) {}

    /**
     * @return array<string, mixed>|null null for an empty cart or one whose outlet cannot be found
     */
    public function forCart(Cart $cart): ?array
    {
        $cart->loadMissing('items.product');
        $product = $cart->items->first()?->product;

        if (! $product) {
            return null;
        }

        // Queried directly so the cart's serialized payload does not gain a
        // `user` relation.
        $address = $cart->address_id
            ? Address::where('user_id', $cart->user_id)->find($cart->address_id)
            : null;
        $destination = $address ? ['latitude' => $address->latitude, 'longitude' => $address->longitude] : null;

        if ($cart->cart_type === 'grocery') {
            $store = $product->store_id ? Store::find($product->store_id) : null;

            if (! $store) {
                return null;
            }

            $weather = app(ZoneWeatherService::class);

            return $weather->applyEtaBuffer($this->groceryEta->estimate($store, $destination), $weather->etaBufferAt($destination));
        }

        $restaurant = $product->restaurant_id ? Restaurant::find($product->restaurant_id) : null;

        if (! $restaurant) {
            return null;
        }

        // attach() also scores nearby partners, so the cart shows the same
        // estimate as the restaurant card.
        $this->foodEta->attach([$restaurant], $destination);

        return $restaurant->getAttribute('delivery_eta');
    }
}
