/**
 * Legacy `/checkout` deep link.
 *
 * Checkout lives on the cart screen (food and grocery), so no in-app flow
 * navigates here. The route is kept only so old links still land on the
 * matching cart instead of an unmatched-route screen.
 */
import { Redirect, useLocalSearchParams } from 'expo-router';

export default function CheckoutRedirect() {
  const { type } = useLocalSearchParams<{ type?: string }>();
  return <Redirect href={type === 'grocery' ? '/cart?type=grocery' : '/cart'} />;
}
