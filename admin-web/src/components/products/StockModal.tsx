import { useEffect, useState } from 'react';
import { useMutation } from '@tanstack/react-query';
import { Modal } from '@/components/ui/modal';
import { Field, Input } from '@/components/ui/input';
import { Button } from '@/components/ui/button';
import { toast } from '@/components/ui/toast';
import { ApiError } from '@/lib/api';
import { productStockApi } from '@/repositories/adminTools';
import type { AdminProduct } from '@/typings/models';

interface StockModalProps {
  product: AdminProduct | null;
  onOpenChange: (open: boolean) => void;
  onSaved: () => void;
  /** Custom save (e.g. the dark-store scoped endpoint); defaults to the generic product stock endpoint. */
  save?: (product: AdminProduct, body: { quantity: number; expected_quantity: number | null; low_stock_threshold: number }) => Promise<unknown>;
}

/**
 * Set a product's on-hand stock. The current quantity is sent as
 * `expected_quantity` so a concurrent sale or vendor edit is caught (409)
 * instead of being silently overwritten.
 */
export function StockModal({ product, onOpenChange, onSaved, save }: StockModalProps) {
  const [quantity, setQuantity] = useState('');
  const [threshold, setThreshold] = useState('');

  useEffect(() => {
    if (!product) return;
    setQuantity(String(product.inventory?.quantity ?? 0));
    setThreshold(String(product.inventory?.low_stock_threshold ?? 10));
  }, [product]);

  const mutation = useMutation({
    mutationFn: () => {
      if (!product) return Promise.resolve(null);
      const body = {
        quantity: Number(quantity),
        expected_quantity: product.inventory ? product.inventory.quantity : null,
        low_stock_threshold: Number(threshold),
      };
      return save ? save(product, body) : productStockApi.set(product.id, body);
    },
    onSuccess: () => {
      toast('Stock updated');
      onSaved();
      onOpenChange(false);
    },
    onError: (err) => {
      if (err instanceof ApiError && err.status === 409) {
        toast('Stock changed while you were editing. Reload and try again.', 'error');
        onSaved();
        return;
      }
      const first = err instanceof ApiError && err.errors ? Object.values(err.errors).flat()[0] : null;
      toast(first ?? (err instanceof Error ? err.message : 'Could not update stock'), 'error');
    },
  });

  const reserved = product?.inventory?.reserved_quantity ?? 0;

  return (
    <Modal open={Boolean(product)} onOpenChange={onOpenChange} title={`Stock · ${product?.name ?? ''}`} description="Set the units physically on the shelf.">
      <form
        className="space-y-4"
        onSubmit={(e) => {
          e.preventDefault();
          mutation.mutate();
        }}
      >
        <div className="grid grid-cols-2 gap-3">
          <Field label="On hand" required hint={reserved > 0 ? `${reserved} reserved by open orders` : undefined}>
            <Input type="number" min={reserved} step={1} value={quantity} onChange={(e) => setQuantity(e.target.value)} required />
          </Field>
          <Field label="Low-stock alert at" hint="Flagged when stock falls to this level">
            <Input type="number" min={0} step={1} value={threshold} onChange={(e) => setThreshold(e.target.value)} />
          </Field>
        </div>
        <div className="flex justify-end gap-2">
          <Button type="button" variant="outline" onClick={() => onOpenChange(false)}>
            Cancel
          </Button>
          <Button type="submit" disabled={mutation.isPending || quantity === ''}>
            {mutation.isPending ? 'Saving…' : 'Save stock'}
          </Button>
        </div>
      </form>
    </Modal>
  );
}
