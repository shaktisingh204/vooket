import { useCallback, useEffect, useRef } from 'react';
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { repositories } from '@/shared/repositories';
import { useCartStore } from '@/features/cart/store/cartStore';
import { useAppStore } from '@/shared/stores/appStore';
import { useAuthStore } from '@/features/auth/store/authStore';
import { useCartConflictStore } from '@/features/cart/store/cartConflictStore';
import { isCrossStoreError, type CartAddInput } from '@/shared/utils/cartConflict';
import type { Cart, CartItem, OrderType } from '@/shared/types/models';

export const cartKeys = {
  all: ['cart'] as const,
  type: (type: OrderType) => ['cart', type] as const,
};

/**
 * Resolve the single real cart line that a product-level control (menu row,
 * product card, suggestion rail) should display and mutate.
 *
 * Cart lines use the backend's canonical identity: product_id +
 * product_variant_id + line_signature, where line_signature is the md5 of the
 * option selection set (ProductOptionService::selectionSignature). A simple
 * product therefore owns a single line, while a customisable product can own
 * one line per distinct variation.
 *
 * A product-level control has no variation context, so instead of fabricating a
 * combined quantity (which would wrongly merge distinct variations) it binds to
 * an actual cart entry: the most recently added line for the product. Rendering
 * and increment/decrement both use this same line, so variations stay
 * independent and every tap mutates one identifiable cart entry.
 */
export function resolveCartLine(
  items: CartItem[] | null | undefined,
  productId: number
): CartItem | null {
  let active: CartItem | null = null;
  for (const item of items ?? []) {
    if (item.product_id !== productId) continue;
    if (!active || item.id > active.id) active = item;
  }
  return active;
}

function syncCount(type: OrderType, items?: { quantity: number }[] | null) {
  const total = (items ?? []).reduce((n, i) => n + i.quantity, 0);
  useCartStore.getState().setCount(type, total);
}

/**
 * The customer's cart of one type. The cart API is signed-in only, so a guest
 * (home screens, restaurant and store pages, the cart pill) makes no request
 * and reads as an empty cart instead of drawing a 401.
 */
export function useCart(type: OrderType) {
  const isAuthenticated = useAuthStore((s) => s.isAuthenticated);
  return useQuery({
    queryKey: cartKeys.type(type),
    queryFn: async () => {
      const cart = await repositories.cart.getByType(type);
      syncCount(type, cart?.items);
      return cart;
    },
    enabled: isAuthenticated,
  });
}

/**
 * A dish added while a "Schedule for later" slot is chosen for its restaurant
 * carries that slot, which is what lets a closed restaurant take items into
 * the cart. The dish's restaurant is recognised from that restaurant's menu
 * in the query cache (the restaurant page loads it), so a dish from any other
 * restaurant is added as a normal order-now line.
 */
export function withFoodSchedule<T extends { product_id: number; cart_type?: OrderType; scheduled_for?: string }>(
  data: T,
  queryClient: ReturnType<typeof useQueryClient>
): T {
  if (data.scheduled_for !== undefined || (data.cart_type ?? 'food') !== 'food') return data;
  const schedule = useCartStore.getState().foodSchedule;
  if (!schedule) return data;
  const menu = queryClient.getQueryData<{ products?: { id: number }[] }[]>(['menu', schedule.restaurantId]);
  const onMenu = (menu ?? []).some((cat) => (cat.products ?? []).some((p) => p.id === data.product_id));
  return onMenu ? { ...data, scheduled_for: schedule.scheduledFor } : data;
}

export function useAddToCart() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: (data: {
      product_id: number;
      quantity: number;
      cart_type?: OrderType;
      product_variant_id?: number | null;
      selected_options?: { group_id: number; option_id: number }[];
      special_instructions?: string;
      scheduled_for?: string;
    }) => repositories.cart.addItem(withFoodSchedule(data, queryClient)),
    onSuccess: (cart) => {
      syncCount(cart.cart_type, cart.items);
      queryClient.invalidateQueries({ queryKey: ['cart'] });
    },
  });
}

interface CartAddOptions {
  /** Shown in the replacement dialog so the pending item is identifiable. */
  productName?: string;
  onSuccess?: (cart: Cart) => void;
  onError?: (error: unknown) => void;
}

/**
 * Add-to-cart entry point that understands the single-store cart rule.
 *
 * A normal add behaves exactly like `useAddToCart`. If the server rejects the
 * request because the cart already belongs to another restaurant, the exact
 * payload is parked in the conflict store and the replacement dialog opens
 * instead of surfacing a raw error. All other failures fall through to
 * `onError`, so validation messages and availability errors are unaffected.
 */
export function useCartAdd() {
  const add = useAddToCart();
  const openConflict = useCartConflictStore((s) => s.open);

  const submit = useCallback(
    (payload: CartAddInput, options?: CartAddOptions) => {
      add.mutate(payload, {
        onSuccess: (cart) => options?.onSuccess?.(cart),
        onError: (error) => {
          if (isCrossStoreError(error)) {
            openConflict({
              payload,
              productName: options?.productName,
              onAdded: options?.onSuccess,
            });
            return;
          }
          options?.onError?.(error);
        },
      });
    },
    [add, openConflict]
  );

  return { submit, isPending: add.isPending };
}

export function useSetDeliveryAddress() {
  const queryClient = useQueryClient();
  const latestRequested = useRef<number | null | undefined>(undefined);
  return useMutation({
    mutationFn: ({
      addressId,
      type,
      deliveryMode,
    }: {
      addressId: number | null;
      type: OrderType;
      deliveryMode?: 'instant' | 'scheduled';
    }) => {
      latestRequested.current = addressId;
      return repositories.cart.setDeliveryAddress(addressId, type, deliveryMode);
    },
    onMutate: async ({ addressId, type }) => {
      const key = cartKeys.type(type);
      await queryClient.cancelQueries({ queryKey: key });
      const previous = queryClient.getQueryData<Cart>(key);
      if (previous) {
        queryClient.setQueryData<Cart>(key, { ...previous, address_id: addressId });
      }
      return { previous, key };
    },
    onError: (_err, _variables, context) => {
      if (context?.previous) {
        queryClient.setQueryData(context.key, context.previous);
      }
    },
    onSuccess: (cart, variables) => {
      if (latestRequested.current !== variables.addressId) return;
      syncCount(cart.cart_type, cart.items);
      queryClient.setQueryData(cartKeys.type(cart.cart_type), cart);
      queryClient.invalidateQueries({ queryKey: ['cart'] });
    },
  });
}

/**
 * Keep the cart's delivery address in step with the location the customer chose
 * on the home header.
 *
 * Every address picker writes both sides — `setLocation(loc, addressId)` for the
 * header and the cart's `address_id` for checkout — so the two only disagree
 * when the location was picked while the cart did not exist yet: the backend
 * then seeds a new cart with the default address. This re-applies the chosen
 * address as soon as the cart has items, once per address, so it reconciles
 * that case without ever overriding a later pick (which always updates both
 * sides, making the values equal).
 */
export function useSyncCartAddress(type: OrderType, cart: Cart | null | undefined) {
  const locationAddressId = useAppStore((s) => s.locationAddressId);
  const setDeliveryAddress = useSetDeliveryAddress();
  const appliedTo = useRef<number | null>(null);

  const addressId = cart?.address_id ?? null;
  const itemsCount = cart?.items?.length ?? 0;

  useEffect(() => {
    if (itemsCount === 0 || locationAddressId === null) return;

    if (addressId === locationAddressId) {
      appliedTo.current = locationAddressId;
      return;
    }

    if (appliedTo.current === locationAddressId) return;
    appliedTo.current = locationAddressId;

    // Background reconciliation: a rejected call (cart emptied underneath us,
    // address since deleted) just leaves the cart's own address in place.
    setDeliveryAddress.mutate(
      { addressId: locationAddressId, type },
      { onError: () => undefined }
    );
    // `mutate` is stable across renders (react-query), so it is read fresh each
    // run without being a dependency.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [locationAddressId, addressId, itemsCount, type]);
}

export function useUpdateCartItem() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: ({ itemId, quantity }: { itemId: number; quantity: number }) =>
      repositories.cart.updateItem(itemId, quantity),
    onSuccess: (cart) => {
      syncCount(cart.cart_type, cart.items);
      queryClient.invalidateQueries({ queryKey: ['cart'] });
    },
  });
}

export function useRemoveCartItem() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: (itemId: number) => repositories.cart.removeItem(itemId),
    onSuccess: (cart) => {
      syncCount(cart.cart_type, cart.items);
      queryClient.invalidateQueries({ queryKey: ['cart'] });
    },
  });
}

/**
 * Coupon mutations are bound to one cart. The customer can hold a food and a
 * grocery cart at the same time, so the type is always sent and the server
 * applies/removes the coupon on exactly that cart.
 */
export function useApplyCoupon(type: OrderType) {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: (code: string) => repositories.cart.applyCoupon(code, type),
    onSuccess: () => queryClient.invalidateQueries({ queryKey: cartKeys.type(type) }),
  });
}

export function useRemoveCoupon(type: OrderType) {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: () => repositories.cart.removeCoupon(type),
    onSuccess: () => queryClient.invalidateQueries({ queryKey: cartKeys.type(type) }),
  });
}