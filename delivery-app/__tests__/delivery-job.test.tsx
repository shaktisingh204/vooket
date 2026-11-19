import { Alert } from 'react-native';
import { fireEvent, screen, waitFor } from '@testing-library/react-native';
import { DeliveryJob } from '@/components/DeliveryJob';
import { mockApi, respond } from './support/mockApi';
import { router } from './support/router';
import { renderScreen } from './support/render';
import { deliveryOrder } from './support/fixtures';

const path = (p: string) => `/delivery-partner/orders/4401${p}`;
const posted = (api: ReturnType<typeof mockApi>, p: string) => api.calls.filter((c) => c.method === 'POST' && c.path === path(p));

function payment(overrides: Record<string, unknown> = {}) {
  return {
    amount: 412,
    collected_at: '2026-11-19T10:00:00Z',
    settlement: 'pending',
    settled_at: null,
    required: 412,
    available: 100,
    shortfall: 312,
    wallet_balance: 100,
    ...overrides,
  };
}

describe('Partner active delivery', () => {
  let alert: jest.SpyInstance;
  beforeEach(() => {
    alert = jest.spyOn(Alert, 'alert').mockImplementation(() => undefined);
  });
  afterEach(() => alert.mockRestore());

  it('walks pickup → on the way → arrived with the status endpoint', async () => {
    const onChanged = jest.fn();
    const api = mockApi({
      [`POST ${path('/status')}`]: ({ body }) =>
        deliveryOrder({ status: ({ picked_up: 'PICKED_UP', out_for_delivery: 'OUT_FOR_DELIVERY', arrived: 'ARRIVED' } as Record<string, string>)[body.status] }),
      [`POST ${path('/delivery-otp')}`]: { active: true, expires_at: '2099-01-01T00:00:00Z', resend_count: 0, max_resend_attempts: 3 },
    });
    renderScreen(<DeliveryJob job={deliveryOrder() as never} onChanged={onChanged} />);

    expect(screen.getByText('#VK-4401')).toBeOnTheScreen();
    expect(screen.getByText('Paid online — do not collect cash')).toBeOnTheScreen();

    fireEvent.press(screen.getByRole('button', { name: 'Confirm pickup' }));
    fireEvent.press(await screen.findByRole('button', { name: 'Start delivery' }));
    fireEvent.press(await screen.findByRole('button', { name: "I've arrived" }));

    expect(await screen.findByLabelText('Delivery OTP from customer')).toBeOnTheScreen();
    expect(posted(api, '/status').map((c) => c.body)).toEqual([
      { status: 'picked_up' },
      { status: 'out_for_delivery' },
      { status: 'arrived' },
    ]);
    // A fresh code is requested once on arrival.
    await waitFor(() => expect(posted(api, '/delivery-otp')).toHaveLength(1));
    expect(onChanged).toHaveBeenCalledTimes(3);
  });

  it('verifies the customer OTP before the delivery can be completed', async () => {
    const onChanged = jest.fn();
    const api = mockApi({
      [`POST ${path('/delivery-otp')}`]: { active: true, expires_at: '2099-01-01T00:00:00Z', resend_count: 0, max_resend_attempts: 3 },
      [`POST ${path('/verify-delivery-otp')}`]: deliveryOrder({ status: 'ARRIVED', delivery_otp_verified_at: '2026-11-19T10:01:00Z' }),
      [`POST ${path('/status')}`]: deliveryOrder({ status: 'DELIVERED', delivery_otp_verified_at: '2026-11-19T10:01:00Z' }),
    });
    renderScreen(<DeliveryJob job={deliveryOrder({ status: 'ARRIVED' }) as never} onChanged={onChanged} />);

    const complete = screen.getByRole('button', { name: 'Complete delivery' });
    expect(complete).toBeDisabled();
    expect(screen.getByRole('button', { name: 'Verify OTP' })).toBeDisabled();

    // Non-digits are stripped and the code is capped at six digits.
    fireEvent.changeText(screen.getByLabelText('Delivery OTP from customer'), '48-29 13 77');
    expect(screen.getByLabelText('Delivery OTP from customer')).toHaveDisplayValue('482913');
    fireEvent.press(screen.getByRole('button', { name: 'Verify OTP' }));

    expect(await screen.findByText('OTP verified')).toBeOnTheScreen();
    expect(posted(api, '/verify-delivery-otp')[0]?.body).toEqual({ otp: '482913' });

    fireEvent.press(screen.getByRole('button', { name: 'Complete delivery' }));
    await waitFor(() => expect(alert).toHaveBeenCalledWith('Delivered', 'Order completed. Great job!'));
    expect(posted(api, '/status').map((c) => c.body)).toEqual([{ status: 'delivered' }]);
    expect(onChanged).toHaveBeenCalled();
  });

  it('rejects a wrong OTP and keeps completion locked', async () => {
    const api = mockApi({
      [`POST ${path('/delivery-otp')}`]: { active: true, expires_at: '2099-01-01T00:00:00Z', resend_count: 0, max_resend_attempts: 3 },
      [`POST ${path('/verify-delivery-otp')}`]: respond(422, { success: false, message: 'The OTP is incorrect.' }),
    });
    renderScreen(<DeliveryJob job={deliveryOrder({ status: 'ARRIVED' }) as never} onChanged={jest.fn()} />);

    fireEvent.changeText(screen.getByLabelText('Delivery OTP from customer'), '111111');
    fireEvent.press(screen.getByRole('button', { name: 'Verify OTP' }));

    expect(await screen.findByText('The OTP is incorrect.')).toBeOnTheScreen();
    expect(screen.queryByText('OTP verified')).toBeNull();
    expect(screen.getByRole('button', { name: 'Complete delivery' })).toBeDisabled();
    expect(posted(api, '/status')).toHaveLength(0);
  });

  it('resends the delivery OTP on request', async () => {
    const api = mockApi({
      [`POST ${path('/delivery-otp')}`]: { active: true, expires_at: '2099-01-01T00:00:00Z', resend_count: 1, max_resend_attempts: 3 },
    });
    renderScreen(<DeliveryJob job={deliveryOrder({ status: 'ARRIVED' }) as never} onChanged={jest.fn()} />);

    await waitFor(() => expect(posted(api, '/delivery-otp')).toHaveLength(1));
    fireEvent.press(screen.getByRole('button', { name: 'Resend' }));
    await waitFor(() => expect(posted(api, '/delivery-otp')).toHaveLength(2));
  });

  it('requires cash to be collected and settled on a COD order', async () => {
    const cod = deliveryOrder({
      status: 'ARRIVED',
      payment_method: 'cash_on_delivery',
      payment_status: 'pending',
      total_amount: '412.00',
      delivery_otp_verified_at: '2026-11-19T10:01:00Z',
    });
    let settleAttempts = 0;
    const api = mockApi({
      [`POST ${path('/confirm-payment')}`]: {
        order: { ...cod, delivery_payment_collected_at: '2026-11-19T10:02:00Z', payment_status: 'paid' },
        payment: payment(),
      },
      [`POST ${path('/settle-cash')}`]: () =>
        settleAttempts++ === 0
          ? { order: { delivery_payment_collected_at: '2026-11-19T10:02:00Z' }, payment: payment(), settled: false }
          : {
              order: { delivery_payment_collected_at: '2026-11-19T10:02:00Z', delivery_payment_settled_at: '2026-11-19T10:03:00Z' },
              payment: payment({ settlement: 'settled', shortfall: 0 }),
              settled: true,
            },
    });
    renderScreen(<DeliveryJob job={cod as never} onChanged={jest.fn()} />);

    expect(screen.getByText('Collect ₹412 cash')).toBeOnTheScreen();
    expect(screen.getByText('Collect and settle cash before completing.')).toBeOnTheScreen();
    expect(screen.getByRole('button', { name: 'Complete delivery' })).toBeDisabled();

    fireEvent.press(screen.getByRole('button', { name: 'Cash ₹412 collected' }));
    expect(await screen.findByText('Collected — settle to complete')).toBeOnTheScreen();
    expect(posted(api, '/confirm-payment')[0]?.body).toEqual({ method: 'cash' });
    expect(screen.getByRole('button', { name: 'Complete delivery' })).toBeDisabled();

    // Wallet short: the partner is told and offered a top-up.
    fireEvent.press(screen.getByRole('button', { name: 'Settle cash from wallet' }));
    expect(await screen.findByText(/Wallet balance is short/)).toBeOnTheScreen();
    expect(screen.getByText('Wallet short by ₹312 for settlement.')).toBeOnTheScreen();
    fireEvent.press(screen.getByRole('button', { name: 'Add ₹312 to wallet' }));
    expect(router.push).toHaveBeenCalledWith(expect.objectContaining({ pathname: '/wallet-topup', params: expect.objectContaining({ amount: '312' }) }));

    fireEvent.press(screen.getByRole('button', { name: 'Settle cash from wallet' }));
    expect(await screen.findByText('Collected and settled')).toBeOnTheScreen();
    expect(screen.getByRole('button', { name: 'Complete delivery' })).toBeEnabled();
  });

  it('blocks pickup while the store is still packing', () => {
    mockApi({});
    renderScreen(
      <DeliveryJob job={deliveryOrder({ order_type: 'grocery', status: 'PARTNER_ASSIGNED', ready_for_pickup: undefined }) as never} onChanged={jest.fn()} />,
    );

    expect(screen.getByText('Waiting for the store to mark the order ready.')).toBeOnTheScreen();
    expect(screen.getByRole('button', { name: 'Waiting for order to be ready' })).toBeDisabled();
  });

  it('shows the current stop of a grocery batch trip', () => {
    mockApi({});
    const stop2 = deliveryOrder({ id: 4402, order_number: 'VK-4402', status: 'PICKED_UP' });
    renderScreen(
      <DeliveryJob
        job={
          {
            batch_id: 3,
            batch_number: 'TRIP-3',
            status: 'IN_PROGRESS',
            stop_count: 3,
            completed_stops: 1,
            current_stop: { sequence: 2, order_id: 4402, order_number: 'VK-4402' },
            stops: [
              { order_id: 4401, status: 'DELIVERED', order: deliveryOrder({ status: 'DELIVERED' }) },
              { order_id: 4402, status: 'PICKED_UP', order: stop2 },
              { order_id: 4403, status: 'PICKED_UP', order: deliveryOrder({ id: 4403, order_number: 'VK-4403', status: 'PICKED_UP' }) },
            ],
          } as never
        }
        onChanged={jest.fn()}
      />,
    );

    expect(screen.getByText('Grocery trip TRIP-3')).toBeOnTheScreen();
    expect(screen.getByText('Stop 2 of 3')).toBeOnTheScreen();
    expect(screen.getByText('#VK-4402')).toBeOnTheScreen();
    expect(screen.getByRole('button', { name: 'Start delivery' })).toBeOnTheScreen();
  });

  it('shows the server ETA the customer sees, and none while the order is not moving', () => {
    mockApi({});
    const eta = { minutes: 7, distance_km: 2.3, stage: 'to_customer', source: 'google', arrives_at: '2026-11-19T10:07:00Z' };
    const { unmount } = renderScreen(
      <DeliveryJob job={deliveryOrder({ status: 'OUT_FOR_DELIVERY', live_eta: eta }) as never} onChanged={jest.fn()} />,
    );
    expect(screen.getByText('7 min to customer · 2.3 km')).toBeOnTheScreen();
    unmount();

    renderScreen(
      <DeliveryJob
        job={deliveryOrder({ live_eta: { minutes: null, distance_km: null, stage: null, source: null, arrives_at: null } }) as never}
        onChanged={jest.fn()}
      />,
    );
    expect(screen.queryByText('ETA')).toBeNull();
  });
});
