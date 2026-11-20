import { fireEvent, screen, waitFor } from '@testing-library/react-native';
import EditProfileScreen from '../app/profile/edit';
import { useAuthStore } from '@/features/auth/store/authStore';
import { useToastStore } from '@/shared/stores/toastStore';
import { cartLineCompareTotal, formatCurrency, formatINR, roundRupees } from '@/shared/utils/utils';
import { rupees } from '@/modules/food/components/restaurant-detail/model';
import { mockApi } from './support/mockApi';
import { renderScreen } from './support/render';

const customer = { id: 7, name: 'Asha Rao', email: 'asha@example.com', phone: '9876543210', user_type: 'customer' };

describe('Customer amounts are whole rupees (client rounding rule)', () => {
  it('rounds a fraction above 50 paise up and 50 paise or below down', () => {
    expect(roundRupees(100.3)).toBe(100);
    expect(roundRupees(100.5)).toBe(100);
    expect(roundRupees(100.51)).toBe(101);
    expect(roundRupees(100.75)).toBe(101);
    expect(roundRupees(101.2)).toBe(101);
    expect(roundRupees(-2.7)).toBe(-3);
    expect(roundRupees(Number.NaN)).toBe(0);
  });

  it('never prints paise in any customer formatter', () => {
    // Delivery GST of 18% on ₹15 is ₹2.70.
    expect(formatCurrency(2.7)).toBe('₹3');
    expect(formatCurrency('139.50')).toBe('₹139');
    expect(formatCurrency('1250.00')).toBe('₹1,250');
    expect(formatCurrency('abc')).toBe('₹0');
    expect(formatINR('99.51')).toBe('₹100');
    expect(rupees('139.50')).toBe('₹139');
    expect(rupees(279)).toBe('₹279');
    for (const value of [0.01, 2.7, 13.625, 99.99, 1234.56]) {
      expect(formatCurrency(value)).not.toMatch(/\./);
    }
  });
});

describe('Cart line struck-through original price', () => {
  it('is shown only when it is above what the customer pays', () => {
    // Food: vendor ₹100 / original ₹110, sold at ₹120 — a "₹110" strike-through would be a lie.
    expect(cartLineCompareTotal('110.00', 1, '120.00')).toBeNull();
    expect(cartLineCompareTotal('120.00', 2, '240.00')).toBeNull();
    expect(cartLineCompareTotal('132.00', 2, '240.00')).toBe(264);
    expect(cartLineCompareTotal(null, 1, '120.00')).toBeNull();
    expect(cartLineCompareTotal('', 1, '120.00')).toBeNull();
    expect(cartLineCompareTotal('abc', 1, '120.00')).toBeNull();
  });
});

describe('Edit profile email change', () => {
  beforeEach(() => {
    useAuthStore.setState({ user: customer as never, isAuthenticated: true, initialized: true });
    useToastStore.setState({ toasts: [] } as never);
  });

  it('tells the customer the email did not change when the code could not be sent', async () => {
    const api = mockApi({
      'GET /app-config': {},
      'PUT /profile': { ...customer, name: 'Asha R', email_verification_required: false, email_delivery_failed: true, pending_email: null },
    });
    renderScreen(<EditProfileScreen />);

    fireEvent.changeText(screen.getByPlaceholderText('you@example.com'), 'new@example.com');
    fireEvent.press(screen.getByText('Save Changes'));

    await waitFor(() => expect(api.calls.some((c) => c.method === 'PUT' && c.path === '/profile')).toBe(true));
    await waitFor(() =>
      expect(useToastStore.getState().toasts).toContainEqual(
        expect.objectContaining({ type: 'error', message: expect.stringContaining('Your email was not changed') }),
      ),
    );
    // The field goes back to the address the account still has; no code prompt.
    expect(screen.getByDisplayValue('asha@example.com')).toBeOnTheScreen();
    expect(screen.queryByText(/Enter the code/)).toBeNull();
  });
});
