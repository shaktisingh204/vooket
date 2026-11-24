import { useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { ExternalLink, FileUp } from 'lucide-react';
import { Card } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Select } from '@/components/ui/input';
import { Badge } from '@/components/ui/badge';
import { toast } from '@/components/ui/toast';
import { ApiError } from '@/lib/api';
import { formatDate } from '@/lib/utils';
import { kycDocumentsApi } from '@/repositories/operations';

const LABELS: Record<string, string> = {
  gst_certificate: 'GST certificate',
  pan_card: 'PAN card',
  fssai_license: 'FSSAI licence',
  trade_license: 'Trade licence',
  cancelled_cheque: 'Cancelled cheque',
  id_proof: 'ID proof',
  address_proof: 'Address proof',
  other: 'Other',
};

const label = (type: string) => LABELS[type] ?? type.replace(/_/g, ' ');

/** Upload KYC documents (JPG / PNG / PDF, max 5 MB). Files are stored privately. */
export function KycDocuments({ compact = false }: { compact?: boolean }) {
  const queryClient = useQueryClient();
  const docsQ = useQuery({ queryKey: ['vendor-kyc-documents'], queryFn: kycDocumentsApi.list });
  const [type, setType] = useState('gst_certificate');
  const [file, setFile] = useState<File | null>(null);

  const uploadM = useMutation({
    mutationFn: () => kycDocumentsApi.upload(type, file as File),
    onSuccess: () => {
      setFile(null);
      void queryClient.invalidateQueries({ queryKey: ['vendor-kyc-documents'] });
      toast('Document uploaded for review');
    },
    onError: (e) => {
      const detail = e instanceof ApiError ? Object.values(e.errors ?? {})[0]?.[0] ?? e.message : 'Upload failed';
      toast(detail, 'error');
    },
  });

  const types = docsQ.data?.types ?? Object.keys(LABELS);
  const documents = docsQ.data?.documents ?? [];

  return (
    <Card className={compact ? 'p-4 text-left' : undefined}>
      <h2 className="font-bold text-neutral-900">KYC documents</h2>
      <p className="mb-3 text-xs text-neutral-500">JPG, PNG or PDF up to 5 MB. Only you and our verification team can see them.</p>
      <div className="flex flex-col gap-2 sm:flex-row sm:items-center">
        <Select value={type} onChange={(e) => setType(e.target.value)} aria-label="Document type">
          {types.map((t) => (
            <option key={t} value={t}>
              {label(t)}
            </option>
          ))}
        </Select>
        <input
          type="file"
          accept=".jpg,.jpeg,.png,.pdf,image/jpeg,image/png,application/pdf"
          className="text-xs"
          onChange={(e) => setFile(e.target.files?.[0] ?? null)}
          aria-label="Document file"
        />
        <Button size="sm" disabled={!file} loading={uploadM.isPending} onClick={() => uploadM.mutate()}>
          <FileUp className="h-4 w-4" /> Upload
        </Button>
      </div>
      {documents.length > 0 && (
        <ul className="mt-4 divide-y divide-ink-100">
          {documents.map((d) => (
            <li key={d.id} className="flex items-center justify-between gap-2 py-2 text-sm">
              <span className="min-w-0 truncate">
                <span className="font-medium text-neutral-800">{label(d.type)}</span>
                <span className="ml-2 text-xs text-neutral-400">{d.filename} · {formatDate(d.created_at)}</span>
              </span>
              <span className="flex shrink-0 items-center gap-2">
                <Badge tone={d.status === 'approved' ? 'success' : d.status === 'rejected' ? 'danger' : 'warning'}>{d.status}</Badge>
                {d.download_path && (
                  <Button
                    size="sm"
                    variant="outline"
                    aria-label={`View ${label(d.type)}`}
                    onClick={() =>
                      void kycDocumentsApi
                        .open(d.download_path)
                        .catch((e: unknown) => toast(e instanceof Error ? e.message : 'Could not open the document', 'error'))
                    }
                  >
                    View <ExternalLink className="h-3 w-3" />
                  </Button>
                )}
              </span>
            </li>
          ))}
        </ul>
      )}
    </Card>
  );
}
