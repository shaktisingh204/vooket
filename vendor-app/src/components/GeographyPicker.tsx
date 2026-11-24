import React, { useEffect, useState } from 'react';
import { ActivityIndicator, Pressable, Text, View } from 'react-native';
import { Ionicons } from '@expo/vector-icons';
import { useQuery } from '@tanstack/react-query';
import { colors, styles } from '@/components/ui';
import { pickDistrict, pickState, pickZone, type GeographyValue } from '@/lib/geography';
import { geoApi } from '@/repositories/geography';

type Level = 'state' | 'district' | 'zone';

interface Option {
  id: number;
  name: string;
}

function SelectRow({
  label,
  placeholder,
  selected,
  options,
  open,
  loading,
  disabled,
  onToggle,
  onPick,
}: {
  label: string;
  placeholder: string;
  selected: Option | undefined;
  options: Option[];
  open: boolean;
  loading: boolean;
  disabled: boolean;
  onToggle: () => void;
  onPick: (id: number) => void;
}) {
  return (
    <View style={{ marginBottom: 12 }}>
      <Text style={styles.label}>{label}</Text>
      <Pressable
        accessibilityRole="button"
        accessibilityLabel={label}
        accessibilityState={{ disabled, expanded: open }}
        disabled={disabled}
        onPress={onToggle}
        style={[
          styles.input,
          { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', opacity: disabled ? 0.5 : 1 },
        ]}
      >
        <Text style={{ color: selected ? colors.text : '#9ca3af', flex: 1 }} numberOfLines={1}>
          {selected?.name ?? placeholder}
        </Text>
        {loading ? <ActivityIndicator size="small" color={colors.muted} /> : <Ionicons name={open ? 'chevron-up' : 'chevron-down'} size={16} color={colors.muted} />}
      </Pressable>
      {open ? (
        <View style={{ borderWidth: 1, borderColor: colors.border, borderRadius: 10, marginTop: 4, backgroundColor: '#fff' }}>
          {options.length === 0 ? (
            <Text style={[styles.muted, { padding: 12 }]}>{loading ? 'Loading…' : 'Nothing to choose here yet.'}</Text>
          ) : (
            options.map((o) => (
              <Pressable
                key={o.id}
                accessibilityRole="button"
                accessibilityLabel={`${label}: ${o.name}`}
                onPress={() => onPick(o.id)}
                style={{ paddingVertical: 10, paddingHorizontal: 12, backgroundColor: o.id === selected?.id ? '#fdf2f4' : '#fff' }}
              >
                <Text style={{ color: colors.text, fontWeight: o.id === selected?.id ? '700' : '400' }}>{o.name}</Text>
              </Pressable>
            ))
          )}
        </View>
      ) : null}
    </View>
  );
}

/**
 * Cascading State -> District -> Zone pickers fed by the public /geo lists.
 * Only zones that run the store's service are listed. Dark stores are never
 * offered: they are created by Vooket admins only.
 */
export function GeographyPicker({
  value,
  onChange,
  service,
  error,
  disabled = false,
}: {
  value: GeographyValue;
  onChange: (value: GeographyValue) => void;
  service: 'food' | 'grocery';
  error?: string | null;
  /** Read-only: shows the current pick but cannot be changed. */
  disabled?: boolean;
}) {
  const [open, setOpen] = useState<Level | null>(null);

  const states = useQuery({ queryKey: ['geo-states'], queryFn: geoApi.states, staleTime: 5 * 60 * 1000 });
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

  // Safety net: a zone that is not offered for this service (e.g. kept from
  // before the business type changed) must not stay hidden yet submitted.
  const zoneMissing =
    !disabled && value.zone_id !== null && zones.isSuccess && !zones.isFetching && !zones.data.some((z) => z.id === value.zone_id);
  useEffect(() => {
    if (zoneMissing) onChange({ ...value, zone_id: null });
  }, [zoneMissing]); // eslint-disable-line react-hooks/exhaustive-deps

  const toggle = (level: Level) => setOpen((current) => (current === level ? null : level));
  const loadFailed = states.isError || districts.isError || zones.isError;

  return (
    <View>
      <SelectRow
        label="State"
        placeholder="Select state"
        selected={states.data?.find((s) => s.id === value.state_id)}
        options={states.data ?? []}
        open={open === 'state'}
        loading={states.isLoading}
        disabled={disabled}
        onToggle={() => toggle('state')}
        onPick={(id) => {
          onChange(pickState(value, id));
          setOpen('district');
        }}
      />
      <SelectRow
        label="District"
        placeholder={value.state_id === null ? 'Pick a state first' : 'Select district'}
        selected={districts.data?.find((d) => d.id === value.district_id)}
        options={districts.data ?? []}
        open={open === 'district'}
        loading={districts.isFetching}
        disabled={disabled || value.state_id === null}
        onToggle={() => toggle('district')}
        onPick={(id) => {
          onChange(pickDistrict(value, id));
          setOpen('zone');
        }}
      />
      <SelectRow
        label="Zone"
        placeholder={value.district_id === null ? 'Pick a district first' : 'Select zone'}
        selected={zones.data?.find((z) => z.id === value.zone_id)}
        options={zones.data ?? []}
        open={open === 'zone'}
        loading={zones.isFetching}
        disabled={disabled || value.district_id === null}
        onToggle={() => toggle('zone')}
        onPick={(id) => {
          const zone = zones.data?.find((z) => z.id === id);
          if (zone) onChange(pickZone(value, zone));
          setOpen(null);
        }}
      />
      {loadFailed ? <Text style={[styles.error, { marginTop: -4 }]}>Could not load locations. Check your connection and try again.</Text> : null}
      {error ? <Text style={[styles.error, { marginTop: -4 }]}>{error}</Text> : null}
    </View>
  );
}
