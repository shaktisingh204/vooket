import { Alert } from 'react-native';
import { act, fireEvent, screen, waitFor } from '@testing-library/react-native';
import ProductsScreen from '../app/(tabs)/products';
import ProductEditScreen from '../app/product/[id]';
import { useAuthStore } from '@/store/authStore';
import { mockApi, respond } from './support/mockApi';
import { router, setParams } from './support/router';
import { renderScreen } from './support/render';
import { vendorUser } from './support/fixtures';

type Routes = NonNullable<Parameters<typeof mockApi>[0]>;

const groceryUser = {
  ...vendorUser,
  vendor: { ...vendorUser.vendor, business_name: 'FreshMart Saket', vendor_type: 'grocery' },
};

function product(overrides: Record<string, unknown> = {}) {
  return {
    id: 801,
    name: 'Toned Milk',
    description: 'Fresh toned milk',
    category_id: 4,
    price: '30.00',
    compare_at_price: '32.00',
    image: null,
    is_active: true,
    is_available: true,
    manual_available: true,
    in_stock: true,
    unit_type: 'ml',
    unit_value: '500',
    unit_label: '500 ml',
    min_order_qty: 1,
    max_order_qty: null,
    vendor_category_id: null,
    inventory: { quantity: 40, available_quantity: 40, low_stock_threshold: 10, track_inventory: true },
    ...overrides,
  };
}

const categories = [
  { id: 4, name: 'Dairy' },
  { id: 5, name: 'Bakery' },
];

function editorRoutes(extra: Routes = {}): Routes {
  return {
    'GET /vendor/products/categories': categories,
    'GET /vendor/categories': [],
    ...extra,
  };
}

const page = (data: unknown[]) => ({ current_page: 1, last_page: 1, per_page: 30, total: data.length, data });

const request = (api: ReturnType<typeof mockApi>, method: string, path: string) =>
  api.calls.find((c) => c.method === method && c.path === path);

describe('Vendor catalogue list', () => {
  beforeEach(() => {
    useAuthStore.setState({ user: groceryUser as never, isAuthenticated: true, initialized: true, bootError: null });
  });

  it('lists products with price, stock and a low-stock warning', async () => {
    mockApi({
      'GET /vendor/products': page([
        product(),
        product({ id: 802, name: 'Brown Bread', price: '45.00', unit_label: null, inventory: { quantity: 3, available_quantity: 3, low_stock_threshold: 5, track_inventory: true } }),
        product({ id: 803, name: 'Paneer 200g', in_stock: false, is_available: false, inventory: { quantity: 0, track_inventory: true } }),
      ]),
    });
    renderScreen(<ProductsScreen />);

    expect(await screen.findByText('Toned Milk')).toBeOnTheScreen();
    expect(screen.getByText('₹30.00 · 500 ml · Stock 40')).toBeOnTheScreen();
    expect(screen.getByText('Low stock · 3 left (alert at 5)')).toBeOnTheScreen();
    // One "Sold out" is the filter tab, the other marks the product.
    expect(screen.getAllByText('Sold out')).toHaveLength(2);
  });

  it('searches and filters by stock through the API', async () => {
    const api = mockApi({ 'GET /vendor/products': page([product()]) });
    renderScreen(<ProductsScreen />);

    await screen.findByText('Toned Milk');
    fireEvent.changeText(screen.getByPlaceholderText('Search products'), ' milk ');
    fireEvent(screen.getByPlaceholderText('Search products'), 'submitEditing');
    await waitFor(() => expect(api.calls.some((c) => c.query.search === 'milk')).toBe(true));

    fireEvent.press(screen.getByRole('tab', { name: 'Sold out' }));
    await waitFor(() => expect(api.calls.some((c) => c.query.stock === 'out' && c.query.search === 'milk')).toBe(true));
  });

  it('switches a product off with the manual availability flag', async () => {
    const api = mockApi({
      'GET /vendor/products': page([product()]),
      'POST /vendor/products/801/toggle-availability': product({ manual_available: false, is_available: false }),
    });
    renderScreen(<ProductsScreen />);

    fireEvent(await screen.findByLabelText('Toned Milk available'), 'valueChange', false);

    await waitFor(() => expect(request(api, 'POST', '/vendor/products/801/toggle-availability')?.body).toEqual({ available: false }));
  });

  it('shows the toggle refusal from the server', async () => {
    mockApi({
      'GET /vendor/products': page([product()]),
      'POST /vendor/products/801/toggle-availability': respond(403, { success: false, message: 'This product is locked by admin' }),
    });
    renderScreen(<ProductsScreen />);

    fireEvent(await screen.findByLabelText('Toned Milk available'), 'valueChange', false);

    expect(await screen.findByText('This product is locked by admin')).toBeOnTheScreen();
  });

  it('opens the editor for a new or an existing product', async () => {
    mockApi({ 'GET /vendor/products': page([product()]) });
    renderScreen(<ProductsScreen />);

    fireEvent.press(await screen.findByText('Toned Milk'));
    expect(router.push).toHaveBeenCalledWith('/product/801');
    fireEvent.press(screen.getByLabelText('Add product'));
    expect(router.push).toHaveBeenCalledWith('/product/new');
  });
});

describe('Vendor catalogue editor', () => {
  beforeEach(() => {
    useAuthStore.setState({ user: groceryUser as never, isAuthenticated: true, initialized: true, bootError: null });
  });

  it('validates a new product before creating it', async () => {
    setParams({ id: 'new' });
    const api = mockApi(editorRoutes({ 'POST /vendor/products': product({ id: 900 }) }));
    renderScreen(<ProductEditScreen />);

    await screen.findByText('Dairy');
    const add = screen.getByRole('button', { name: 'Add product' });

    fireEvent.press(add);
    expect(await screen.findByText('Enter a product name.')).toBeOnTheScreen();

    fireEvent.changeText(screen.getByLabelText('Name *'), 'Curd 400g');
    fireEvent.changeText(screen.getByLabelText('Your price (₹) *'), '50');
    fireEvent.changeText(screen.getByLabelText('MRP (₹)'), '40');
    fireEvent.press(add);
    expect(await screen.findByText('MRP cannot be lower than the selling price.')).toBeOnTheScreen();

    fireEvent.changeText(screen.getByLabelText('MRP (₹)'), '60');
    fireEvent.press(add);
    expect(await screen.findByText('Choose a category.')).toBeOnTheScreen();

    fireEvent.press(screen.getByText('Dairy'));
    fireEvent(screen.getByLabelText('Track stock'), 'valueChange', true);
    fireEvent.press(add);
    expect(await screen.findByText('Enter the stock quantity.')).toBeOnTheScreen();
    expect(request(api, 'POST', '/vendor/products')).toBeUndefined();

    fireEvent.changeText(screen.getByLabelText('In stock'), '25');
    expect(screen.getByText('Customers see 17% off the MRP.')).toBeOnTheScreen();
    fireEvent.press(add);

    await waitFor(() => expect(router.back).toHaveBeenCalled());
    const body = request(api, 'POST', '/vendor/products')?.body;
    expect(body).toEqual(
      expect.objectContaining({
        name: 'Curd 400g',
        vendor_price: 50,
        compare_at_price: 60,
        category_id: 4,
        is_available: true,
        track_inventory: true,
        quantity: 25,
        low_stock_threshold: 10,
      }),
    );
    // Grocery products carry no restaurant-only fields.
    expect(body).not.toHaveProperty('is_veg');
    expect(body).not.toHaveProperty('option_groups');
  });

  it('edits an existing product and sends the stock it was loaded with', async () => {
    setParams({ id: '801' });
    const api = mockApi(editorRoutes({ 'GET /vendor/products/801': product(), 'PUT /vendor/products/801': product({ price: '28.00' }) }));
    renderScreen(<ProductEditScreen />);

    expect(await screen.findByDisplayValue('Toned Milk')).toBeOnTheScreen();
    fireEvent.changeText(screen.getByLabelText('Your price (₹) *'), '28');
    fireEvent.changeText(screen.getByLabelText('In stock'), '60');
    fireEvent.press(screen.getByRole('button', { name: 'Save changes' }));

    await waitFor(() => expect(router.back).toHaveBeenCalled());
    expect(request(api, 'PUT', '/vendor/products/801')?.body).toEqual(
      expect.objectContaining({ vendor_price: 28, quantity: 60, expected_quantity: 40, category_id: 4 }),
    );
  });

  it('loads and saves whether coupons apply to the item', async () => {
    setParams({ id: '801' });
    const api = mockApi(
      editorRoutes({
        'GET /vendor/products/801': product({ meta: { coupon_eligible: false } }),
        'PUT /vendor/products/801': product(),
      }),
    );
    renderScreen(<ProductEditScreen />);

    await screen.findByDisplayValue('Toned Milk');
    const toggle = screen.getByLabelText('Coupons apply to this item');
    expect(toggle.props.value).toBe(false);
    fireEvent(toggle, 'valueChange', true);
    fireEvent.press(screen.getByRole('button', { name: 'Save changes' }));

    await waitFor(() => expect(router.back).toHaveBeenCalled());
    expect(request(api, 'PUT', '/vendor/products/801')?.body).toEqual(expect.objectContaining({ coupon_eligible: true }));
  });

  it('reloads live stock when an order changed it while editing (409)', async () => {
    setParams({ id: '801' });
    let reads = 0;
    mockApi(
      editorRoutes({
        'GET /vendor/products/801': () => product(reads++ === 0 ? {} : { inventory: { quantity: 37, track_inventory: true, low_stock_threshold: 10 } }),
        'PUT /vendor/products/801': respond(409, { success: false, message: 'Stock changed' }),
      }),
    );
    renderScreen(<ProductEditScreen />);

    await screen.findByDisplayValue('Toned Milk');
    fireEvent.changeText(screen.getByLabelText('In stock'), '60');
    fireEvent.press(screen.getByRole('button', { name: 'Save changes' }));

    expect(await screen.findByText(/Stock changed while you were editing/)).toBeOnTheScreen();
    expect(screen.getByLabelText('In stock')).toHaveDisplayValue('37');
    expect(router.back).not.toHaveBeenCalled();
  });

  it('deletes a product only after confirmation', async () => {
    setParams({ id: '801' });
    const alert = jest.spyOn(Alert, 'alert');
    const api = mockApi(editorRoutes({ 'GET /vendor/products/801': product(), 'DELETE /vendor/products/801': null }));
    renderScreen(<ProductEditScreen />);

    await screen.findByDisplayValue('Toned Milk');
    fireEvent.press(screen.getByRole('button', { name: 'Delete product' }));

    expect(alert).toHaveBeenCalledWith('Delete product?', expect.stringContaining('"Toned Milk"'), expect.any(Array));
    expect(request(api, 'DELETE', '/vendor/products/801')).toBeUndefined();
    const buttons = alert.mock.calls[0][2] as { text: string; onPress?: () => void }[];
    await act(async () => {
      await buttons.find((b) => b.text === 'Delete')?.onPress?.();
    });

    await waitFor(() => expect(router.back).toHaveBeenCalled());
    expect(request(api, 'DELETE', '/vendor/products/801')).toBeDefined();
    alert.mockRestore();
  });

  it('saves restaurant size options with the product', async () => {
    useAuthStore.setState({ user: vendorUser as never });
    setParams({ id: 'new' });
    const api = mockApi(editorRoutes({ 'POST /vendor/products': product({ id: 901 }) }));
    renderScreen(<ProductEditScreen />);

    await screen.findByText('Dairy');
    fireEvent.changeText(screen.getByLabelText('Name *'), 'Paneer Tikka');
    fireEvent.changeText(screen.getByLabelText('Your price (₹) *'), '220');
    fireEvent.press(screen.getByText('Dairy'));
    fireEvent.press(screen.getByRole('button', { name: '+ Size group' }));
    fireEvent.changeText(screen.getByLabelText('Price for Large'), '320');
    fireEvent.press(screen.getByRole('button', { name: 'Add product' }));

    await waitFor(() => expect(router.back).toHaveBeenCalled());
    const body = request(api, 'POST', '/vendor/products')?.body;
    expect(body).toEqual(expect.objectContaining({ is_veg: true, product_type: 'variable' }));
    expect(body.option_groups).toEqual([
      expect.objectContaining({
        name: 'Size',
        selection_type: 'SINGLE',
        options: [expect.objectContaining({ name: 'Regular', vendor_price: 0 }), expect.objectContaining({ name: 'Large', vendor_price: 320 })],
      }),
    ]);
  });

  it('tags a dish with the meals it is for (Breakfast / Lunch / Evening snacks / Dinner)', async () => {
    useAuthStore.setState({ user: vendorUser as never });
    setParams({ id: '802' });
    const api = mockApi(
      editorRoutes({
        'GET /vendor/products/802': product({
          id: 802,
          name: 'Chicken Kassa',
          type: 'food',
          unit_type: 'item',
          inventory: null,
          meal_times: ['dinner'],
          meal_times_inferred: true,
        }),
        'PUT /vendor/products/802': product({ id: 802 }),
      }),
    );
    renderScreen(<ProductEditScreen />);

    await screen.findByDisplayValue('Chicken Kassa');
    expect(screen.getByText('Suggested from the dish name: tap to change.')).toBeTruthy();
    expect(screen.getByRole('checkbox', { name: 'Dinner' }).props.accessibilityState).toEqual({ checked: true });

    fireEvent.press(screen.getByRole('checkbox', { name: 'Lunch' }));
    fireEvent.press(screen.getByRole('button', { name: 'Save changes' }));

    await waitFor(() => expect(router.back).toHaveBeenCalled());
    expect(request(api, 'PUT', '/vendor/products/802')?.body).toEqual(
      expect.objectContaining({ meal_times: ['lunch', 'dinner'] }),
    );
  });

  it('never sends meal times for a grocery product', async () => {
    setParams({ id: '801' });
    const api = mockApi(
      editorRoutes({
        'GET /vendor/products/801': product(),
        'PUT /vendor/products/801': product(),
      }),
    );
    renderScreen(<ProductEditScreen />);

    await screen.findByDisplayValue('Toned Milk');
    expect(screen.queryByText('Meal times')).toBeNull();
    fireEvent.press(screen.getByRole('button', { name: 'Save changes' }));

    await waitFor(() => expect(router.back).toHaveBeenCalled());
    expect(request(api, 'PUT', '/vendor/products/801')?.body).not.toHaveProperty('meal_times');
  });
});

describe('Vendor pricing with platform markup', () => {
  beforeEach(() => {
    useAuthStore.setState({ user: groceryUser as never, isAuthenticated: true, initialized: true, bootError: null });
  });

  it('edits the vendor price and previews the capped customer price', async () => {
    setParams({ id: '801' });
    const api = mockApi(
      editorRoutes({
        'GET /vendor/products/pricing': { enabled: true, service: 'grocery', markup_percent: '20.00', mrp_cap: true },
        'GET /vendor/products/801': product({ price: '32.00', vendor_price: '27.00', markup_rate: '20.00' }),
        'PUT /vendor/products/801': product(),
      }),
    );
    renderScreen(<ProductEditScreen />);

    // The form shows the vendor's own price, not the customer price.
    expect(await screen.findByDisplayValue('27')).toBeOnTheScreen();
    // 27 x 1.2 = 32.40 -> 32 (and within the ₹32 MRP).
    expect(await screen.findByLabelText('Customer price')).toHaveTextContent(/Customer price: ₹32 /);

    fireEvent.changeText(screen.getByLabelText('Your price (₹) *'), '30');
    // 30 x 1.2 = 36 is above the MRP: capped at ₹32.
    expect(screen.getByLabelText('Customer price')).toHaveTextContent(/Customer price: ₹32 /);

    fireEvent.press(screen.getByRole('button', { name: 'Save changes' }));
    await waitFor(() => expect(router.back).toHaveBeenCalled());
    const body = request(api, 'PUT', '/vendor/products/801')?.body;
    expect(body).toEqual(expect.objectContaining({ vendor_price: 30 }));
    expect(body).not.toHaveProperty('price');
  });
});
