import { useEffect, useMemo, useState, type FormEvent, type ReactNode } from 'react';
import { Link } from 'react-router-dom';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { Ruler } from 'lucide-react';
import { settingsApi } from '@/repositories/admin';
import { Card, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Button } from '@/components/ui/button';
import { Switch } from '@/components/ui/controls';
import { toast } from '@/components/ui/toast';
import type { AdminSetting } from '@/typings/models';

/** App settings group read by the backend DeliveryDistanceRuleService. A blank value means the rule is off. */
export const DISTANCE_RULES_GROUP = 'delivery_distance_rules';

export const DISTANCE_KEYS = {
  max: 'delivery_max_distance_km',
  extraAfter: 'delivery_extra_distance_after_km',
  extraFee: 'delivery_extra_distance_fee_per_km',
  cod: 'delivery_cod_max_distance_km',
} as const;

type FieldKey = keyof typeof DISTANCE_KEYS;
type RuleKey = 'max' | 'extra' | 'cod';

export type DistanceRulesDraft = {
  on: Record<RuleKey, boolean>;
  values: Record<FieldKey, string>;
};

const RULE_FIELDS: Record<RuleKey, FieldKey[]> = {
  max: ['max'],
  extra: ['extraAfter', 'extraFee'],
  cod: ['cod'],
};

const blank = (value: string | null | undefined) => (value ?? '').trim() === '';

/** Turn the stored settings into toggles + values. */
export function distanceDraftFromSettings(values: Partial<Record<FieldKey, string | null>>): DistanceRulesDraft {
  const v = (key: FieldKey) => (values[key] ?? '').trim();
  return {
    on: {
      max: !blank(values.max),
      extra: !blank(values.extraAfter) && !blank(values.extraFee) && Number(values.extraFee) > 0,
      cod: !blank(values.cod),
    },
    values: { max: v('max'), extraAfter: v('extraAfter'), extraFee: v('extraFee'), cod: v('cod') },
  };
}

/**
 * What each setting is saved as: a rule switched off is stored blank. A rule
 * that was already off keeps its stored values untouched (e.g. a base
 * distance kept while the per-km charge is 0).
 */
export function distanceSettingValues(draft: DistanceRulesDraft, saved?: DistanceRulesDraft): Record<FieldKey, string> {
  const out = { max: '', extraAfter: '', extraFee: '', cod: '' } as Record<FieldKey, string>;
  (Object.keys(RULE_FIELDS) as RuleKey[]).forEach((rule) => {
    for (const field of RULE_FIELDS[rule]) {
      if (draft.on[rule]) out[field] = draft.values[field].trim();
      else if (saved && !saved.on[rule]) out[field] = saved.values[field];
    }
  });
  return out;
}

/** Field errors for the rules that are switched on; empty when valid. */
export function validateDistanceDraft(draft: DistanceRulesDraft): Partial<Record<FieldKey, string>> {
  const errors: Partial<Record<FieldKey, string>> = {};
  const check = (field: FieldKey, min: number, inclusive: boolean, max: number | null, message: string) => {
    const raw = draft.values[field].trim();
    const n = Number(raw);
    if (raw === '' || !Number.isFinite(n) || (inclusive ? n < min : n <= min) || (max !== null && n > max)) errors[field] = message;
  };
  if (draft.on.max) check('max', 0, false, 200, 'Enter a distance above 0 and up to 200 km, or switch the rule off.');
  if (draft.on.extra) {
    check('extraAfter', 0, true, 200, 'Enter 0 to 200 km, or switch the rule off.');
    check('extraFee', 0, false, 10000, 'Enter a charge above ₹0, or switch the rule off.');
  }
  if (draft.on.cod) check('cod', 0, false, 200, 'Enter a distance above 0 and up to 200 km, or switch the rule off.');
  return errors;
}

/**
 * Settings → Delivery distance rules: each rule has a clear on/off switch.
 * Off is saved as a blank value, which the backend reads as "rule disabled".
 * A zone can still override any rule from Zone Delivery Configuration.
 */
export function DeliveryDistanceRulesCard({ settings }: { settings: AdminSetting[] }) {
  const qc = useQueryClient();
  const byField = useMemo(() => {
    const map = {} as Partial<Record<FieldKey, AdminSetting>>;
    (Object.keys(DISTANCE_KEYS) as FieldKey[]).forEach((field) => {
      const row = settings.find((s) => s.key === DISTANCE_KEYS[field]);
      if (row) map[field] = row;
    });
    return map;
  }, [settings]);

  // A stable string of the stored values, so a background refetch with the
  // same values never resets edits in progress.
  const savedKey = (Object.keys(DISTANCE_KEYS) as FieldKey[]).map((f) => byField[f]?.value ?? '').join('|');
  const saved = useMemo(() => {
    const [max, extraAfter, extraFee, cod] = savedKey.split('|');
    return distanceDraftFromSettings({ max, extraAfter, extraFee, cod });
  }, [savedKey]);
  const [draft, setDraft] = useState<DistanceRulesDraft>(saved);
  const [touched, setTouched] = useState(false);
  useEffect(() => {
    setDraft(saved);
    setTouched(false);
  }, [saved]);

  const errors = validateDistanceDraft(draft);
  const next = distanceSettingValues(draft, saved);
  const changes = (Object.keys(DISTANCE_KEYS) as FieldKey[])
    .filter((field) => byField[field] && next[field] !== (byField[field]!.value ?? '').trim())
    .map((field) => ({ id: byField[field]!.id, value: next[field] }));

  const dirty = changes.length > 0 || (Object.keys(draft.on) as RuleKey[]).some((rule) => draft.on[rule] !== saved.on[rule]);

  const save = useMutation({
    mutationFn: async (rows: { id: number; value: string }[]) => {
      for (const row of rows) await settingsApi.update(row.id, row.value);
    },
    onSuccess: () => {
      toast('Delivery distance rules saved');
      void qc.invalidateQueries({ queryKey: ['admin-settings'] });
    },
    onError: (err) => toast(err instanceof Error ? err.message : 'Could not save the distance rules', 'error'),
  });

  const onSubmit = (e: FormEvent) => {
    e.preventDefault();
    setTouched(true);
    if (Object.keys(errors).length > 0 || !dirty || changes.length === 0) return;
    save.mutate(changes);
  };

  const toggle = (rule: RuleKey, on: boolean) => setDraft((d) => ({ ...d, on: { ...d.on, [rule]: on } }));
  const setValue = (field: FieldKey, value: string) => setDraft((d) => ({ ...d, values: { ...d.values, [field]: value } }));

  const numberField = (field: FieldKey, label: string, suffix: string) => (
    <div className="max-w-[14rem]">
      <label htmlFor={`distance-${field}`} className="mb-1 block text-xs font-medium text-neutral-700">
        {label}
      </label>
      <div className="flex items-center gap-2">
        <Input
          id={`distance-${field}`}
          type="number"
          inputMode="decimal"
          min={0}
          step="0.1"
          value={draft.values[field]}
          disabled={save.isPending}
          aria-invalid={touched && errors[field] ? true : undefined}
          onChange={(e) => setValue(field, e.target.value)}
        />
        <span className="shrink-0 text-xs text-neutral-500">{suffix}</span>
      </div>
      {touched && errors[field] && (
        <p role="alert" className="mt-1 text-xs text-red-600">
          {errors[field]}
        </p>
      )}
    </div>
  );

  const rule = (key: RuleKey, title: string, onHelp: string, offHelp: string, body: ReactNode) => (
    <div className="rounded-xl border border-ink-200 p-3">
      <div className="flex items-start justify-between gap-4">
        <div>
          <p className="text-sm font-medium text-neutral-800">{title}</p>
          <p className="mt-0.5 text-xs text-neutral-500">{draft.on[key] ? onHelp : offHelp}</p>
        </div>
        <Switch ariaLabel={title} checked={draft.on[key]} onChange={(on) => toggle(key, on)} disabled={save.isPending} />
      </div>
      {draft.on[key] && <div className="mt-3 flex flex-wrap gap-4">{body}</div>}
    </div>
  );

  return (
    <Card className="lg:col-span-2">
      <form onSubmit={onSubmit} role="group" aria-label="Delivery distance rules" noValidate>
        <CardHeader className="flex-row items-start justify-between gap-3 px-0 pt-0">
          <div className="flex items-start gap-3">
            <span className="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-brand-50 text-brand-700">
              <Ruler className="h-5 w-5" />
            </span>
            <div>
              <CardTitle>Delivery distance rules</CardTitle>
              <CardDescription>
                Defaults for every zone. A zone can follow these, set its own value, or switch a rule off in{' '}
                <Link className="font-medium text-brand-700 underline" to="/zone-delivery-configurations">
                  Zone Delivery Configuration
                </Link>
                .
              </CardDescription>
            </div>
          </div>
          <Button type="submit" size="sm" disabled={!dirty || save.isPending}>
            {save.isPending ? 'Saving…' : 'Save'}
          </Button>
        </CardHeader>

        <div className="space-y-3">
          {rule(
            'max',
            'Maximum delivery distance',
            'Restaurants and stores farther than this from the delivery address cannot deliver there.',
            'Off: no distance limit. Any outlet in the zone can deliver.',
            numberField('max', 'Deliver within', 'km')
          )}
          {rule(
            'extra',
            'Extra charge per km after a distance',
            'Beyond the base distance, every extra km adds this charge as its own "Extra distance charge" bill line.',
            'Off: no extra distance charge on any bill.',
            <>
              {numberField('extraAfter', 'Charge after', 'km')}
              {numberField('extraFee', 'Charge per extra km', '₹ / km')}
            </>
          )}
          {rule(
            'cod',
            'Cash on delivery radius',
            'Beyond this distance only online payment is accepted.',
            'Off: cash on delivery is allowed at any distance.',
            numberField('cod', 'Cash on delivery within', 'km')
          )}
        </div>
      </form>
    </Card>
  );
}
