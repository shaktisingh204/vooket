import { useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Card, CardHeader, CardTitle } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Field, Input, Select } from '@/components/ui/input';
import { Checkbox } from '@/components/ui/controls';
import { StatusBadge } from '@/components/ui/status';
import { toast } from '@/components/ui/toast';
import { useAuthStore } from '@/store/authStore';
import { vehicleApi } from '@/repositories/driver';
import { fleetRoleApi } from '@/repositories/operations';
import type { DeliveryServiceType } from '@/typings/models';

const SERVICES: [DeliveryServiceType, string][] = [
  ['food', 'Food delivery'],
  ['grocery', 'Grocery delivery'],
];

/**
 * Lets one account hold both fleet roles (driver + delivery partner) and lets
 * a delivery partner pick the verticals they serve.
 */
export function FleetRolesCard() {
  const qc = useQueryClient();
  const role = useAuthStore((s) => s.role);
  const rolesQ = useQuery({ queryKey: ['fleet-roles'], queryFn: fleetRoleApi.roles });
  const vehicleTypesQ = useQuery({ queryKey: ['vehicle-types'], queryFn: () => vehicleApi.list() });

  const [services, setServices] = useState<DeliveryServiceType[] | null>(null);
  const [vehicleType, setVehicleType] = useState('bike');
  const [vehicleTypeId, setVehicleTypeId] = useState('');
  const [vehicleNumber, setVehicleNumber] = useState('');

  const partner = rolesQ.data?.delivery_partner ?? null;
  const driver = rolesQ.data?.driver ?? null;
  const currentServices = services ?? partner?.service_types ?? ['food'];

  const toggleService = (s: DeliveryServiceType, on: boolean) =>
    setServices(on ? Array.from(new Set([...currentServices, s])) : currentServices.filter((x) => x !== s));

  const servicesM = useMutation({
    mutationFn: () => fleetRoleApi.updateServiceTypes(currentServices),
    onSuccess: () => {
      toast('Services updated');
      setServices(null);
      void qc.invalidateQueries({ queryKey: ['fleet-roles'] });
      void qc.invalidateQueries({ queryKey: ['partner-profile'] });
    },
    onError: (e) => toast(e instanceof Error ? e.message : 'Could not update services', 'error'),
  });

  const addRoleM = useMutation({
    mutationFn: () =>
      fleetRoleApi.addRole(
        driver && !partner
          ? { role: 'delivery_partner', vehicle_type: vehicleType, service_types: currentServices, vehicle_number: vehicleNumber || undefined }
          : { role: 'driver', vehicle_type_id: vehicleTypeId ? Number(vehicleTypeId) : undefined, vehicle_number: vehicleNumber || undefined }
      ),
    onSuccess: (res) => {
      const user = useAuthStore.getState().user;
      if (user) useAuthStore.setState({ user: { ...user, roles: res.user.roles } });
      toast('Application submitted. You can switch roles from the menu once approved.');
      void qc.invalidateQueries({ queryKey: ['fleet-roles'] });
    },
    onError: (e) => toast(e instanceof Error ? e.message : 'Could not submit application', 'error'),
  });

  if (!rolesQ.data) return null;

  const missing = !driver ? 'driver' : !partner ? 'delivery_partner' : null;

  return (
    <Card>
      <CardHeader>
        <CardTitle>Roles & services</CardTitle>
      </CardHeader>
      <div className="space-y-3 text-sm">
        <div className="flex items-center justify-between">
          <span>Ride driver</span>
          {driver ? <StatusBadge status={driver.status} /> : <span className="text-xs text-neutral-400">Not registered</span>}
        </div>
        <div className="flex items-center justify-between">
          <span>Delivery partner</span>
          {partner ? <StatusBadge status={partner.status} /> : <span className="text-xs text-neutral-400">Not registered</span>}
        </div>

        {(role === 'delivery_partner' || missing === 'delivery_partner') && (
          <div className="rounded-lg border border-ink-100 p-3">
            <p className="mb-2 text-xs font-semibold text-neutral-600">Deliveries I accept</p>
            <div className="flex flex-wrap gap-4">
              {SERVICES.map(([value, label]) => (
                <Checkbox
                  key={value}
                  label={label}
                  checked={currentServices.includes(value)}
                  onChange={(e) => toggleService(value, e.target.checked)}
                />
              ))}
            </div>
            {partner && role === 'delivery_partner' && (
              <Button
                size="sm"
                className="mt-3"
                disabled={currentServices.length === 0 || services === null}
                loading={servicesM.isPending}
                onClick={() => servicesM.mutate()}
              >
                Save services
              </Button>
            )}
          </div>
        )}

        {missing && (
          <div className="space-y-2 rounded-lg border border-dashed border-ink-200 p-3">
            <p className="text-xs text-neutral-600">
              {missing === 'delivery_partner'
                ? 'Also deliver food or groceries with this account. Your KYC on file is reused.'
                : 'Also drive rides with this account. Your KYC on file is reused.'}
            </p>
            {missing === 'delivery_partner' ? (
              <Field label="Vehicle">
                <Select value={vehicleType} onChange={(e) => setVehicleType(e.target.value)}>
                  {['bike', 'scooter', 'bicycle', 'car'].map((v) => (
                    <option key={v} value={v}>
                      {v}
                    </option>
                  ))}
                </Select>
              </Field>
            ) : (
              <Field label="Vehicle type">
                <Select value={vehicleTypeId} onChange={(e) => setVehicleTypeId(e.target.value)}>
                  <option value="">Select…</option>
                  {(vehicleTypesQ.data ?? []).map((v) => (
                    <option key={v.id} value={v.id}>
                      {v.name}
                    </option>
                  ))}
                </Select>
              </Field>
            )}
            <Field label="Vehicle number (optional if same vehicle)">
              <Input value={vehicleNumber} onChange={(e) => setVehicleNumber(e.target.value.toUpperCase())} />
            </Field>
            <Button
              size="sm"
              loading={addRoleM.isPending}
              disabled={missing === 'driver' ? !vehicleTypeId : currentServices.length === 0}
              onClick={() => addRoleM.mutate()}
            >
              Register as {missing === 'driver' ? 'driver' : 'delivery partner'}
            </Button>
          </div>
        )}
      </div>
    </Card>
  );
}
