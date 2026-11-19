import { fireEvent, screen } from '@testing-library/react-native';
import FoodHome from '../app/food/index';
import { FeaturedRestaurantCard } from '../src/modules/food/components/restaurant/FeaturedRestaurantCard';
import {
  partitionByDelivering,
  restaurantEtaRange,
  restaurantListingStatus,
  restaurantPhotos,
  restaurantRibbonLabel,
} from '../src/modules/food/components/restaurant/restaurantStatus';
import { useFavouritesStore } from '../src/shared/stores/favouritesStore';
import type { Restaurant } from '../src/shared/types/catalog';
import { mockApi } from './support/mockApi';
import { renderScreen } from './support/render';
import { page, restaurant } from './support/fixtures';

const open = {
  ...restaurant,
  id: 21,
  name: 'Open Tandoor',
  delivering: true,
  eta_min: 25,
  eta_max: 30,
  distance_km: 2.3,
  free_delivery_above: '499',
};
const closedWithOpening = {
  ...restaurant,
  id: 22,
  name: 'Arjunpur Roll Adda',
  is_open_now: false,
  delivering: false,
  opens_at_label: 'Opens at 11:00 AM',
  is_pure_veg: true,
};
const notServiceable = {
  ...restaurant,
  id: 23,
  name: 'Zaika Junction',
  delivering: false,
};

const asRestaurant = (r: unknown) => r as Restaurant;

describe('restaurant listing status', () => {
  it('derives delivering / closed lines from the listing contract', () => {
    expect(restaurantListingStatus(asRestaurant(open))).toMatchObject({ delivering: true, label: null });
    // Closed by its hours: the card still says "Not delivering currently" in red
    // (the opening time is shown on the restaurant page banner).
    expect(restaurantListingStatus(asRestaurant(closedWithOpening))).toMatchObject({
      delivering: false,
      label: 'Not delivering currently',
      tone: 'red',
    });
    // Open but not serviceable / not accepting: red, never an opening time.
    expect(restaurantListingStatus(asRestaurant(notServiceable))).toMatchObject({
      delivering: false,
      label: 'Not delivering currently',
      tone: 'red',
    });
  });

  it('falls back to the older fields when the contract fields are missing', () => {
    const legacyClosed = asRestaurant({ ...restaurant, is_open_now: false, opens_at: '11:00' });
    expect(restaurantListingStatus(legacyClosed)).toMatchObject({ delivering: false, label: 'Not delivering currently' });
    expect(restaurantListingStatus(asRestaurant(restaurant)).delivering).toBe(true);
    expect(restaurantEtaRange(asRestaurant(restaurant))).toBe('30 mins');
    // Switched off by the vendor: no known reopening time, so no stale "Opens at".
    const switchedOff = asRestaurant({ ...restaurant, is_open: false, is_open_now: false, opens_at: '11:00' });
    expect(restaurantListingStatus(switchedOff)).toMatchObject({
      delivering: false,
      label: 'Not delivering currently',
      tone: 'red',
    });
  });

  it('flags a delivering restaurant that is about to close', () => {
    const closing = asRestaurant({ ...open, closes_in_minutes: 20, closing_soon: true });
    expect(restaurantListingStatus(closing).closingSoonLabel).toBe('Closes in 20 mins');
    const later = asRestaurant({ ...open, closes_in_minutes: 50, closing_soon: false });
    expect(restaurantListingStatus(later).closingSoonLabel).toBeNull();
  });

  it('keeps delivering restaurants first, preserving server order', () => {
    const list = [closedWithOpening, open, notServiceable].map(asRestaurant);
    const { delivering, notDelivering } = partitionByDelivering(list);
    expect(delivering.map((r) => r.id)).toEqual([21]);
    expect(notDelivering.map((r) => r.id)).toEqual([22, 23]);
  });

  it('builds the ribbon and photo list from real data only', () => {
    expect(restaurantRibbonLabel(asRestaurant(open))).toBe('Free delivery above ₹499');
    expect(restaurantRibbonLabel(asRestaurant({ ...open, best_offer_label: 'Flat ₹150 OFF above ₹349' }))).toBe(
      'Flat ₹150 OFF above ₹349'
    );
    expect(restaurantRibbonLabel(asRestaurant(restaurant))).toBeNull();
    expect(restaurantPhotos(asRestaurant({ ...restaurant, photos: ['a.jpg', 'a.jpg', null, 'b.jpg'] }))).toEqual([
      'a.jpg',
      'b.jpg',
    ]);
    expect(restaurantPhotos(asRestaurant({ ...restaurant, cover_image: 'c.jpg', photos: [] }))).toEqual(['c.jpg']);
    expect(restaurantPhotos(asRestaurant(restaurant))).toEqual([]);
  });
});

describe('FeaturedRestaurantCard', () => {
  beforeEach(() => useFavouritesStore.setState({ restaurantIds: [] }));

  it('shows the delivering line, ribbon and pure-veg chip', () => {
    mockApi({});
    renderScreen(
      <FeaturedRestaurantCard restaurant={asRestaurant({ ...open, is_pure_veg: true, photos: ['x.jpg'] })} />
    );
    expect(screen.getByText('Open Tandoor')).toBeOnTheScreen();
    expect(screen.getByText('25–30 mins · 2.3 km')).toBeOnTheScreen();
    expect(screen.getByText('Free delivery above ₹499')).toBeOnTheScreen();
    expect(screen.getByText('Pure Veg restaurant')).toBeOnTheScreen();
    expect(screen.queryByText(/closed/i)).toBeNull();
  });

  it('shows the not-delivering status instead of an ETA, without a CLOSED overlay', () => {
    mockApi({});
    renderScreen(<FeaturedRestaurantCard restaurant={asRestaurant({ ...notServiceable, photos: [] })} />);
    expect(screen.getByText('Not delivering currently')).toBeOnTheScreen();
    expect(screen.queryByText(/mins/)).toBeNull();
    expect(screen.queryByText(/^closed$/i)).toBeNull();
    expect(screen.queryByText('Pure Veg restaurant')).toBeNull();
  });

  it('toggles the restaurant in the persisted favourites', () => {
    mockApi({});
    renderScreen(<FeaturedRestaurantCard restaurant={asRestaurant({ ...open, photos: [] })} />);
    fireEvent.press(screen.getByTestId('favourite-21'));
    expect(useFavouritesStore.getState().restaurantIds).toEqual([21]);
    expect(screen.getByLabelText('Remove Open Tandoor from favourites')).toBeOnTheScreen();
    fireEvent.press(screen.getByTestId('favourite-21'));
    expect(useFavouritesStore.getState().restaurantIds).toEqual([]);
  });
});

describe('Food home feed', () => {
  it('lists delivering restaurants first and the rest under "Not delivering right now"', async () => {
    mockApi({
      'GET /app-config': {},
      'GET /discovery/home': { recommended_restaurants: [], food: {} },
      'GET /food/categories': [],
      'GET /banners': [],
      'GET /food/restaurants': page([closedWithOpening, open, notServiceable].map((r) => ({ ...r, photos: [] }))),
    });
    renderScreen(<FoodHome />);

    expect(await screen.findByText('Open Tandoor')).toBeOnTheScreen();
    expect(screen.getByText('1 RESTAURANTS DELIVERING TO YOU')).toBeOnTheScreen();
    expect(screen.getByText('NOT DELIVERING RIGHT NOW')).toBeOnTheScreen();
    expect(screen.getAllByText('Not delivering currently')).toHaveLength(2);

    // Render order: the delivering card precedes the section header, which
    // precedes both not-delivering cards.
    const order = screen
      .getAllByText(/^(Open Tandoor|NOT DELIVERING RIGHT NOW|Arjunpur Roll Adda|Zaika Junction)$/)
      .map((n) => n.props.children);
    expect(order).toEqual(['Open Tandoor', 'NOT DELIVERING RIGHT NOW', 'Arjunpur Roll Adda', 'Zaika Junction']);
  });
});
