import { EmptyState } from '@/shared/components/ui/primitives';
import { useAppStore } from '@/shared/stores/appStore';
import { ServiceClosureNotice } from '@/shared/components/ServiceClosureNotice';
import { SERVICE_TEMPORARILY_CLOSED, type Serviceability } from '@/shared/types/api';
import { UnservedAreaScreen } from '@/shared/components/unserved/UnservedAreaScreen';
import { isOutsideEveryZone } from '@/shared/repositories/serviceAreas';

interface ServiceabilityNoticeProps {
  /**
   * The backend verdict for the requested delivery location. When it is
   * missing (the endpoint did not report one) or reports the location *is*
   * serviceable, the notice renders nothing.
   */
  serviceability?: Serviceability | null;
  /**
   * Home screens: when the location is outside every service zone, show the
   * Vooket-branded "vote to bring Vooket to your area" screen instead of the
   * plain empty state.
   */
  showVote?: boolean;
}

/**
 * The unavailable-location state every Food listing surface shares.
 *
 * The backend is the only authority on serviceability: when it reports the
 * delivery location is outside the served area — or inside a zone where Food is
 * switched off — the listing surfaces render this instead of restaurants. They
 * never fall back to an unfiltered list, and the app never derives the zone
 * itself.
 *
 * "Change location" opens the single delivery-location sheet that `AppHeader`
 * renders, so there is exactly one selector in the app.
 */
export function ServiceabilityNotice({ serviceability, showVote = false }: ServiceabilityNoticeProps) {
  const openLocationSelector = useAppStore((s) => s.openLocationSelector);
  const location = useAppStore((s) => s.location);

  if (!serviceability || serviceability.is_serviceable) return null;

  // An admin has paused this service in the zone: say why and when it is
  // expected back instead of the "not serving your location" copy.
  if (serviceability.reason === SERVICE_TEMPORARILY_CLOSED && serviceability.closure) {
    return <ServiceClosureNotice closure={serviceability.closure} onChangeLocation={openLocationSelector} />;
  }

  if (showVote && isOutsideEveryZone(serviceability.reason)) {
    return (
      <UnservedAreaScreen
        service="food"
        location={location ? { latitude: location.latitude, longitude: location.longitude } : null}
        onChangeLocation={() => openLocationSelector()}
      />
    );
  }

  const foodDisabled = serviceability.reason === 'SERVICE_NOT_AVAILABLE_IN_ZONE';

  return (
    <EmptyState
      title={foodDisabled ? "Food isn't available in your area yet" : "We're not serving your location yet"}
      message={
        foodDisabled
          ? 'Your delivery address is inside a service zone where Food is not switched on yet. Try another delivery address to see what is available.'
          : "We're expanding our delivery coverage. Try another delivery address to discover restaurants available in your area."
      }
      actionLabel="Change location"
      onAction={openLocationSelector}
    />
  );
}
