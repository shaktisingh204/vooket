import { useQuery } from '@tanstack/react-query';
import { geoApi } from '@/repositories/admin';
import { Field, Select } from '@/components/ui/input';
import { cn } from '@/lib/utils';

export interface GeographyValue {
  state_id: number | null;
  district_id: number | null;
  zone_id: number | null;
}

export const EMPTY_GEOGRAPHY: GeographyValue = { state_id: null, district_id: null, zone_id: null };

interface GeographySelectsProps {
  value: GeographyValue;
  onChange: (value: GeographyValue) => void;
  /**
   * `filter`: compact selects with "All …" options for list pages.
   * `form`: labelled selects for create/edit forms.
   */
  variant?: 'filter' | 'form';
  required?: boolean;
  className?: string;
}

const toId = (raw: string) => (raw === '' ? null : Number(raw));

/**
 * Cascading State -> District -> Zone selects. Changing a level clears the
 * levels below it, so the three always agree. Zones can also be picked with
 * only a state chosen (the list is then narrowed by state).
 */
export function GeographySelects({ value, onChange, variant = 'filter', required, className }: GeographySelectsProps) {
  const states = useQuery({ queryKey: ['admin-geo-states'], queryFn: () => geoApi.states(), staleTime: 5 * 60 * 1000 });

  const districts = useQuery({
    queryKey: ['admin-geo-districts', value.state_id],
    queryFn: () => geoApi.districts(value.state_id),
    enabled: value.state_id !== null,
    staleTime: 5 * 60 * 1000,
  });

  const zones = useQuery({
    queryKey: ['admin-geo-zones', value.state_id, value.district_id],
    queryFn: () => geoApi.zones({ state_id: value.state_id, district_id: value.district_id }),
    staleTime: 5 * 60 * 1000,
  });

  const isFilter = variant === 'filter';
  const selectClass = isFilter ? 'h-10 w-full sm:w-44' : undefined;

  const stateSelect = (
    <Select
      aria-label="State"
      className={selectClass}
      value={value.state_id ?? ''}
      onChange={(e) => onChange({ state_id: toId(e.target.value), district_id: null, zone_id: null })}
    >
      <option value="">{isFilter ? 'All states' : 'Select state'}</option>
      {states.data?.map((s) => (
        <option key={s.id} value={s.id}>
          {s.name}
        </option>
      ))}
    </Select>
  );

  const districtSelect = (
    <Select
      aria-label="District"
      className={selectClass}
      value={value.district_id ?? ''}
      disabled={value.state_id === null}
      onChange={(e) => onChange({ ...value, district_id: toId(e.target.value), zone_id: null })}
    >
      <option value="">{value.state_id === null ? 'Pick a state first' : isFilter ? 'All districts' : 'Select district'}</option>
      {districts.data?.map((d) => (
        <option key={d.id} value={d.id}>
          {d.name}
        </option>
      ))}
    </Select>
  );

  const zoneSelect = (
    <Select
      aria-label="Zone"
      className={selectClass}
      value={value.zone_id ?? ''}
      onChange={(e) => {
        const zoneId = toId(e.target.value);
        const zone = zones.data?.find((z) => z.id === zoneId);
        // Picking a zone directly fills in its district and state.
        onChange({
          state_id: zone?.state_id ?? value.state_id,
          district_id: zone?.district_id ?? value.district_id,
          zone_id: zoneId,
        });
      }}
    >
      <option value="">{isFilter ? 'All zones' : 'Select zone'}</option>
      {zones.data?.map((z) => (
        <option key={z.id} value={z.id}>
          {z.name}
          {z.is_active ? '' : ' (inactive)'}
        </option>
      ))}
    </Select>
  );

  if (isFilter) {
    return (
      <div className={cn('flex flex-wrap items-center gap-2', className)}>
        {stateSelect}
        {districtSelect}
        {zoneSelect}
      </div>
    );
  }

  return (
    <div className={cn('grid gap-3 sm:grid-cols-3', className)}>
      <Field label="State" required={required}>
        {stateSelect}
      </Field>
      <Field label="District" required={required}>
        {districtSelect}
      </Field>
      <Field label="Zone" required={required}>
        {zoneSelect}
      </Field>
    </div>
  );
}
