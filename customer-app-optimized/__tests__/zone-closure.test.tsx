import { screen } from '@testing-library/react-native';
import { ServiceabilityNotice } from '../src/shared/components/ServiceabilityNotice';
import { GroceryServiceabilityNotice } from '../src/shared/components/GroceryServiceabilityNotice';
import { ServiceClosureNotice } from '../src/shared/components/ServiceClosureNotice';
import type { ServiceClosure, Serviceability } from '../src/shared/types/api';
import { renderScreen } from './support/render';

const closure: ServiceClosure = {
  id: 4,
  zone_id: 2,
  zone_name: 'Central',
  service: 'food',
  reason_code: 'weather',
  reason_label: 'Weather / natural calamity',
  reason: 'Weather / natural calamity',
  message: 'Heavy rain alert',
  closed_at: '2026-11-24T10:00:00+00:00',
  reopens_at: '2026-11-25T03:30:00+00:00',
  reopens_at_label: 'tomorrow, 9:00 AM',
  until_further_notice: false,
  customer_message: 'Temporarily unavailable in your area: Weather / natural calamity. Expected back tomorrow, 9:00 AM.',
};

function closed(service: string): Serviceability {
  return {
    is_serviceable: false,
    reason: 'SERVICE_TEMPORARILY_CLOSED',
    service,
    zone_id: 2,
    zone_name: 'Central',
    search_radius_km: null,
    closure: { ...closure, service: service as ServiceClosure['service'] },
  };
}

describe('zone service pause', () => {
  it('replaces the food listing with the reason and expected reopen time', () => {
    renderScreen(<ServiceabilityNotice serviceability={closed('food')} />);

    expect(screen.getByText('Temporarily unavailable in your area')).toBeOnTheScreen();
    expect(screen.getByText(/Expected back tomorrow, 9:00 AM\./)).toBeOnTheScreen();
    expect(screen.getByText(/Heavy rain alert/)).toBeOnTheScreen();
    expect(screen.queryByText("We're not serving your location yet")).toBeNull();
  });

  it('replaces the grocery listing the same way', () => {
    renderScreen(<GroceryServiceabilityNotice serviceability={closed('grocery')} />);

    expect(screen.getByText('Temporarily unavailable in your area')).toBeOnTheScreen();
  });

  it('shows a checkout banner from the cart quote', () => {
    renderScreen(<ServiceClosureNotice closure={closure} variant="banner" />);

    expect(screen.getByText(closure.customer_message)).toBeOnTheScreen();
    expect(screen.getByText(/You can't place this order until the service is back\./)).toBeOnTheScreen();
  });
});
