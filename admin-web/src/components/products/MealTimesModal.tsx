import { useEffect, useState } from 'react';
import { useMutation } from '@tanstack/react-query';
import { Modal } from '@/components/ui/modal';
import { Button } from '@/components/ui/button';
import { toast } from '@/components/ui/toast';
import { ApiError } from '@/lib/api';
import { MEAL_TIME_OPTIONS, normalizeMealTimes, toggleMealTime, type MealTime } from '@/lib/mealTimes';
import { productsApi } from '@/repositories/admin';
import type { AdminProduct } from '@/typings/models';

interface MealTimesModalProps {
  product: AdminProduct | null;
  onOpenChange: (open: boolean) => void;
  onSaved: () => void;
}

/**
 * Set the meals a food dish fits on the customer Food home's time-of-day
 * rail. Saving with no chip selected hands the dish back to automatic tagging
 * from its name.
 */
export function MealTimesModal({ product, onOpenChange, onSaved }: MealTimesModalProps) {
  const [meals, setMeals] = useState<MealTime[]>([]);

  useEffect(() => {
    if (product) setMeals(normalizeMealTimes(product.meal_times));
  }, [product]);

  const mutation = useMutation({
    mutationFn: () => (product ? productsApi.setMealTimes(product.id, meals) : Promise.resolve(null)),
    onSuccess: () => {
      toast(meals.length ? 'Meal times saved' : 'Meal times will be picked from the dish name');
      onSaved();
      onOpenChange(false);
    },
    onError: (err) => {
      const first = err instanceof ApiError && err.errors ? Object.values(err.errors).flat()[0] : null;
      toast(first ?? (err instanceof Error ? err.message : 'Could not save meal times'), 'error');
    },
  });

  return (
    <Modal
      open={Boolean(product)}
      onOpenChange={onOpenChange}
      title={`Meal times · ${product?.name ?? ''}`}
      description="When customers see this dish in “Picked for you” on the Food home."
    >
      <form
        className="space-y-4"
        onSubmit={(e) => {
          e.preventDefault();
          mutation.mutate();
        }}
      >
        <div className="flex flex-wrap gap-2" role="group" aria-label="Meal times">
          {MEAL_TIME_OPTIONS.map((option) => {
            const on = meals.includes(option.value);
            return (
              <button
                key={option.value}
                type="button"
                aria-pressed={on}
                onClick={() => setMeals((current) => toggleMealTime(current, option.value))}
                className={`rounded-full border px-3 py-1.5 text-xs font-semibold transition-colors ${
                  on ? 'border-brand-600 bg-brand-600 text-white' : 'border-ink-200 bg-white text-neutral-700 hover:border-brand-300'
                }`}
              >
                {option.label}
              </button>
            );
          })}
        </div>
        <p className="text-xs text-neutral-500">
          {product?.meal_times_inferred
            ? 'Currently picked automatically from the dish name.'
            : 'Leave all unselected to pick them automatically from the dish name.'}
        </p>
        <div className="flex justify-end gap-2">
          <Button type="button" variant="outline" onClick={() => onOpenChange(false)}>
            Cancel
          </Button>
          <Button type="submit" disabled={mutation.isPending}>
            {mutation.isPending ? 'Saving…' : 'Save'}
          </Button>
        </div>
      </form>
    </Modal>
  );
}
