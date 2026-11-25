import { Clipboard, Linking, StyleSheet } from 'react-native';
import { fireEvent, screen, waitFor } from '@testing-library/react-native';
import RestaurantScreen from '../app/restaurant/[id]';
import { FeaturedRestaurantCard, signatureDishLabel } from '../src/modules/food/components/restaurant/FeaturedRestaurantCard';
import { NotchRestaurantCard } from '../src/modules/food/components/restaurant/NotchRestaurantCard';
import { FoodRecommendedCard } from '../src/modules/food/components/food';
import { __resetAppearanceForTests, contrastRatio } from '../src/shared/theme';
import { offerCardText } from '@/modules/food/components/restaurant-detail/model';
import { useAuthStore } from '@/features/auth/store/authStore';
import { useCartStore } from '@/features/cart/store/cartStore';
import { useToastStore } from '@/shared/stores/toastStore';
import type { Restaurant } from '@/shared/types/catalog';
import { mockApi } from './support/mockApi';
import { setParams } from './support/router';
import { renderScreen } from './support/render';
import { page, product, restaurant } from './support/fixtures';

const customer = { id: 7, name: 'Asha Rao', email: 'asha@example.com', phone: '9876543210', user_type: 'customer' };

const detail = {
  ...restaurant,
  name: 'Shahi Darbar',
  delivering: true,
  fssai_license_number: '22025010002429',
  best_offer_label: '50% OFF up to ₹100 above ₹100',
  offers_count: 2,
  offers: [
    {
      title: '50% OFF up to ₹100 above ₹100',
      headline: '50% OFF up to ₹100',
      subtitle: 'You will get 50% flat discount',
      terms: 'On orders above ₹100 · valid till 28 Dec 2028',
      code: 'GET50',
    },
    { title: 'Flat ₹20 OFF above ₹100', headline: 'Flat ₹20 OFF', subtitle: null, terms: 'On orders above ₹100 · valid till 18 May 2028', code: 'GET20' },
  ],
};

const biryani = { ...product, id: 801, name: 'Chicken Biryani', is_veg: false, price: '149.00' };
const menu = [{ id: 1, name: 'Biryani', slug: 'biryani', products: [biryani] }];

function routes(body: object) {
  return {
    'GET /app-config': {},
    'GET /food/restaurants/11': body,
    'GET /food/restaurants/11/menu': menu,
    'GET /food/restaurants/11/reviews': page([]),
    'GET /cart': { cart: null, items: [] },
    'GET /orders': page([]),
  };
}

describe('Restaurant page: offers sheet, invite sheet and FSSAI licence', () => {
  beforeEach(() => {
    setParams({ id: '11' });
    useAuthStore.setState({ user: customer as never, isAuthenticated: true, initialized: true });
    useCartStore.setState({ foodSchedule: null });
    useToastStore.setState({ toasts: [] } as never);
  });

  afterEach(() => jest.restoreAllMocks());

  it('lists every offer with its code and copies a code with a toast', async () => {
    const setString = jest.spyOn(Clipboard, 'setString');
    mockApi(routes(detail));
    renderScreen(<RestaurantScreen />);

    fireEvent.press(await screen.findByText('2 offers'));
    expect(await screen.findByText('Offers (2)')).toBeOnTheScreen();
    expect(screen.getByText('50% OFF up to ₹100')).toBeOnTheScreen();
    expect(screen.getByText('You will get 50% flat discount')).toBeOnTheScreen();
    expect(screen.getByText('On orders above ₹100 · valid till 28 Dec 2028')).toBeOnTheScreen();
    expect(screen.getByText('GET20')).toBeOnTheScreen();
    expect(screen.getByText('Apply a code in your cart under "Apply a coupon".')).toBeOnTheScreen();

    fireEvent.press(screen.getByLabelText('Copy code GET50'));
    expect(setString).toHaveBeenCalledWith('GET50');
    expect(useToastStore.getState().toasts).toContainEqual(expect.objectContaining({ message: 'Code GET50 copied' }));
  });

  it('shows the FSSAI licence under the name and in the menu footer', async () => {
    mockApi(routes(detail));
    renderScreen(<RestaurantScreen />);

    expect(await screen.findByText('FSSAI Lic. No. 22025010002429')).toBeOnTheScreen();
    expect(await screen.findByText('Lic. No. 22025010002429')).toBeOnTheScreen();
    expect(screen.getByText('fssai')).toBeOnTheScreen();
    expect(screen.getByText('Packaging charges are decided and charged by the restaurant.')).toBeOnTheScreen();
  });

  it('hides the FSSAI lines when no licence is on file', async () => {
    mockApi(routes({ ...detail, fssai_license_number: null }));
    renderScreen(<RestaurantScreen />);

    expect(await screen.findByTestId('menu-footer')).toBeOnTheScreen();
    expect(screen.queryByText(/FSSAI Lic\. No\./)).toBeNull();
    expect(screen.queryByText('fssai')).toBeNull();
  });

  it('invites friends over WhatsApp with the restaurant link, falling back to wa.me', async () => {
    const openURL = jest
      .spyOn(Linking, 'openURL')
      .mockImplementationOnce(() => Promise.reject(new Error('no app')))
      .mockImplementation(() => Promise.resolve(true));
    const setString = jest.spyOn(Clipboard, 'setString');
    mockApi(routes(detail));
    renderScreen(<RestaurantScreen />);

    fireEvent.press(await screen.findByLabelText('Invite friends to Shahi Darbar'));
    expect(await screen.findByText('Invite friends')).toBeOnTheScreen();
    expect(screen.getByText('https://new.vooket.com/restaurant/11')).toBeOnTheScreen();

    fireEvent.press(screen.getByLabelText('Copy link'));
    expect(setString).toHaveBeenCalledWith('https://new.vooket.com/restaurant/11');

    fireEvent.press(screen.getByLabelText('Share on WhatsApp'));
    const text = encodeURIComponent('Check out Shahi Darbar on Vooket: https://new.vooket.com/restaurant/11');
    await waitFor(() => expect(openURL).toHaveBeenCalledWith(`https://wa.me/?text=${text}`));
    expect(openURL).toHaveBeenNthCalledWith(1, `whatsapp://send?text=${text}`);
  });
});

describe('Offer card text', () => {
  it('builds the terms line from older payload fields', () => {
    expect(offerCardText({ title: 'Flat ₹20 OFF above ₹100', description: 'Use code GET20', min_order_amount: 100, valid_till_label: '18 May 2028' })).toEqual({
      headline: 'Flat ₹20 OFF above ₹100',
      subtitle: 'Use code GET20',
      terms: 'On orders above ₹100 · valid till 18 May 2028',
    });
  });
});

describe('Listing card signature dish chip', () => {
  const asRestaurant = (r: object) => r as unknown as Restaurant;

  it('names the signature dish and its price over the photo', () => {
    mockApi({});
    renderScreen(
      <FeaturedRestaurantCard
        restaurant={asRestaurant({ ...restaurant, id: 31, delivering: true, photos: [], signature_dish: { name: 'Chicken noodles', price: 240, label: 'Chicken noodles · ₹240' } })}
      />
    );
    expect(screen.getByText('Chicken noodles · ₹240')).toBeOnTheScreen();
  });

  it('formats a label when the server sent none and shows nothing without a dish', () => {
    expect(signatureDishLabel(asRestaurant({ ...restaurant, signature_dish: { name: 'Veg thali', price: '1249.00' } }))).toBe('Veg thali · ₹1,249');
    expect(signatureDishLabel(asRestaurant({ ...restaurant, signature_dish: null }))).toBeNull();
  });

  const withDish = asRestaurant({
    ...restaurant,
    id: 32,
    delivering: true,
    free_delivery_above: '199.00',
    signature_dish: { product_id: 9, name: 'Chicken noodles', price: 240, label: 'Chicken noodles · ₹240' },
  });
  const withoutDish = asRestaurant({ ...restaurant, id: 33, delivering: true, signature_dish: null });

  it('shows the dish chip under the offer on the compact grid card, and nothing without a dish', () => {
    mockApi({});
    const { unmount } = renderScreen(<NotchRestaurantCard restaurant={withDish} />);
    expect(screen.getByTestId('signature-dish-32')).toBeOnTheScreen();
    expect(screen.getByText('Chicken noodles · ₹240')).toBeOnTheScreen();
    expect(screen.getByText(/^Free above/)).toBeOnTheScreen();
    // One line, truncated with an ellipsis on a narrow card.
    expect(screen.getByText('Chicken noodles · ₹240').props.numberOfLines).toBe(1);
    unmount();

    renderScreen(<NotchRestaurantCard restaurant={withoutDish} />);
    expect(screen.queryByTestId('signature-dish-33')).toBeNull();
  });

  it('shows the dish chip on the 3-across "Recommended for you" card', () => {
    mockApi({});
    const { unmount } = renderScreen(<FoodRecommendedCard restaurant={withDish} width={110} />);
    expect(screen.getByTestId('signature-dish-32')).toBeOnTheScreen();
    expect(screen.getByText('Chicken noodles · ₹240').props.numberOfLines).toBe(1);
    unmount();

    renderScreen(<FoodRecommendedCard restaurant={withoutDish} width={110} />);
    expect(screen.queryByTestId('signature-dish-33')).toBeNull();
  });

  it('keeps the chip a dark scrim with white text in dark mode', () => {
    __resetAppearanceForTests('dark');
    try {
      mockApi({});
      renderScreen(<NotchRestaurantCard restaurant={withDish} />);
      const chip = StyleSheet.flatten(screen.getByTestId('signature-dish-32').props.style);
      const text = StyleSheet.flatten(screen.getByText('Chicken noodles · ₹240').props.style);
      expect(chip.backgroundColor).toBe('rgba(16,14,10,0.72)');
      expect(text.color).toBe('#fff');
      expect(contrastRatio('#fff', '#100e0a')).toBeGreaterThanOrEqual(4.5);
    } finally {
      __resetAppearanceForTests('system', 'light');
    }
  });
});
