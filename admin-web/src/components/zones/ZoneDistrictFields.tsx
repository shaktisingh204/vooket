import { useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Plus } from 'lucide-react';
import { geoApi } from '@/repositories/admin';
import { Button } from '@/components/ui/button';
import { Input, Select } from '@/components/ui/input';
import { toast } from '@/components/ui/toast';

export interface ZoneDistrictValue {
  state_id: number | null;
  district_id: number | null;
}

const toId = (raw: string) => (raw === '' ? null : Number(raw));

/**
 * State and District for a zone (State -> District -> Zone). The district
 * picked here is what vendors choose from when they register, so every zone
 * needs one. A missing district can be added in place.
 */
export function ZoneDistrictFields({
  value,
  onChange,
  required,
}: {
  value: ZoneDistrictValue;
  /** `stateName` is the picked state's name, to keep the zone's state text in step. */
  onChange: (value: ZoneDistrictValue, stateName: string | null) => void;
  required?: boolean;
}) {
  const qc = useQueryClient();
  const [newDistrict, setNewDistrict] = useState('');

  const states = useQuery({ queryKey: ['admin-geo-states'], queryFn: () => geoApi.states(), staleTime: 5 * 60 * 1000 });
  const districts = useQuery({
    queryKey: ['admin-geo-districts', value.state_id],
    queryFn: () => geoApi.districts(value.state_id),
    enabled: value.state_id !== null,
    staleTime: 5 * 60 * 1000,
  });

  const stateName = (id: number | null) => states.data?.find((s) => s.id === id)?.name ?? null;

  const addDistrict = useMutation({
    mutationFn: () => geoApi.createDistrict({ state_id: value.state_id as number, name: newDistrict.trim() }),
    onSuccess: (district) => {
      toast(`District "${district.name}" added`);
      setNewDistrict('');
      void qc.invalidateQueries({ queryKey: ['admin-geo-districts'] });
      void qc.invalidateQueries({ queryKey: ['admin-geo-states'] });
      onChange({ state_id: value.state_id, district_id: district.id }, stateName(value.state_id));
    },
    onError: (err) => toast(err instanceof Error ? err.message : 'Could not add the district', 'error'),
  });

  return (
    <div className="grid gap-4 sm:col-span-2 sm:grid-cols-2">
      <div>
        <label className="mb-1.5 block text-sm font-medium text-neutral-700">
          State{required && <span className="text-red-500"> *</span>}
        </label>
        <Select
          aria-label="State"
          value={value.state_id ?? ''}
          onChange={(e) => {
            const stateId = toId(e.target.value);
            onChange({ state_id: stateId, district_id: null }, stateName(stateId));
          }}
        >
          <option value="">{states.isLoading ? 'Loading…' : 'Select state'}</option>
          {states.data?.map((s) => (
            <option key={s.id} value={s.id}>
              {s.name}
            </option>
          ))}
        </Select>
      </div>
      <div>
        <label className="mb-1.5 block text-sm font-medium text-neutral-700">
          District{required && <span className="text-red-500"> *</span>}
        </label>
        <Select
          aria-label="District"
          value={value.district_id ?? ''}
          disabled={value.state_id === null}
          onChange={(e) => onChange({ state_id: value.state_id, district_id: toId(e.target.value) }, stateName(value.state_id))}
        >
          <option value="">{value.state_id === null ? 'Pick a state first' : 'Select district'}</option>
          {districts.data?.map((d) => (
            <option key={d.id} value={d.id}>
              {d.name}
            </option>
          ))}
        </Select>
        {value.state_id !== null && (
          <div className="mt-2 flex gap-2">
            <Input
              aria-label="New district name"
              value={newDistrict}
              onChange={(e) => setNewDistrict(e.target.value)}
              placeholder="District not listed? Add it"
            />
            <Button
              type="button"
              size="sm"
              variant="secondary"
              disabled={newDistrict.trim() === '' || addDistrict.isPending}
              onClick={() => addDistrict.mutate()}
            >
              <Plus className="h-3.5 w-3.5" /> Add
            </Button>
          </div>
        )}
      </div>
    </div>
  );
}
