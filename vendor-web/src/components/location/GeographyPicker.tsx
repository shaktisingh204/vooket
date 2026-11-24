import { useQuery } from '@tanstack/react-query';
import { geoApi } from '@/repositories/vendor';
import { Field, Select } from '@/components/ui/input';

export interface GeographyValue {
  state_id: number | null;
  district_id: number | null;
  zone_id: number | null;
}

export const EMPTY_GEOGRAPHY: GeographyValue = { state_id: null, district_id: null, zone_id: null };

interface GeographyPickerProps {
  value: GeographyValue;
  onChange: (value: GeographyValue) => void;
  /** Only zones that offer this service are listed. */
  service?: 'food' | 'grocery';
  required?: boolean;
  error?: string | null;
  /** Read-only: shows the current pick but cannot be changed. */
  disabled?: boolean;
}

/**
 * Cascading State -> District -> Zone selects. Changing a level clears the
 * levels below it so the three always agree.
 *
 * Dark stores are run by the platform and are never offered here.
 */
export function GeographyPicker({ value, onChange, service, required, error, disabled = false }: GeographyPickerProps) {
  const states = useQuery({ queryKey: ['geo-states'], queryFn: () => geoApi.states(), staleTime: 5 * 60 * 1000 });

  const districts = useQuery({
    queryKey: ['geo-districts', value.state_id],
    queryFn: () => geoApi.districts(value.state_id as number),
    enabled: value.state_id !== null,
    staleTime: 5 * 60 * 1000,
  });

  const zones = useQuery({
    queryKey: ['geo-zones', value.district_id, service],
    queryFn: () => geoApi.zones(value.district_id as number, service),
    enabled: value.district_id !== null,
    staleTime: 5 * 60 * 1000,
  });

  const toId = (raw: string) => (raw === '' ? null : Number(raw));

  return (
    <div>
      <div className="grid gap-4 sm:grid-cols-3">
        <Field label="State" required={required}>
          <Select
            value={value.state_id ?? ''}
            onChange={(e) => onChange({ state_id: toId(e.target.value), district_id: null, zone_id: null })}
            disabled={disabled || states.isLoading}
          >
            <option value="">{states.isLoading ? 'Loading…' : 'Select state'}</option>
            {states.data?.map((s) => (
              <option key={s.id} value={s.id}>
                {s.name}
              </option>
            ))}
          </Select>
        </Field>
        <Field label="District" required={required}>
          <Select
            value={value.district_id ?? ''}
            onChange={(e) => onChange({ ...value, district_id: toId(e.target.value), zone_id: null })}
            disabled={disabled || value.state_id === null || districts.isLoading}
          >
            <option value="">{value.state_id === null ? 'Pick a state first' : 'Select district'}</option>
            {districts.data?.map((d) => (
              <option key={d.id} value={d.id}>
                {d.name}
              </option>
            ))}
          </Select>
        </Field>
        <Field label="Zone" required={required}>
          <Select
            value={value.zone_id ?? ''}
            onChange={(e) => onChange({ ...value, zone_id: toId(e.target.value) })}
            disabled={disabled || value.district_id === null || zones.isLoading}
          >
            <option value="">{value.district_id === null ? 'Pick a district first' : 'Select zone'}</option>
            {zones.data?.map((z) => (
              <option key={z.id} value={z.id}>
                {z.name}
              </option>
            ))}
          </Select>
        </Field>
      </div>
      {value.district_id !== null && zones.data?.length === 0 && (
        <p className="mt-1.5 text-xs text-amber-600">We do not serve this district yet. Please pick another district.</p>
      )}
      {error && <p className="mt-1.5 text-xs font-medium text-red-500">{error}</p>}
    </div>
  );
}
