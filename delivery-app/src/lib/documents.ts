/**
 * Opening uploaded KYC documents. Files are private: they are streamed only to
 * their owner through the authenticated `/kyc-documents/...` route, so the app
 * downloads them with the bearer token into its cache, then previews images
 * in-app and hands PDFs to the system viewer / share sheet.
 */
import { Directory, File, Paths } from 'expo-file-system';
import * as Sharing from 'expo-sharing';
import { refreshToken } from '@/api/client';
import { getCachedToken, loadToken } from '@/api/token';
import type { UploadedDocument } from '@/api/types';
import { API_BASE_URL } from '@/config';

export const DOCUMENT_LABELS: Record<string, string> = {
  license: 'Driving licence',
  rc: 'Vehicle RC',
  insurance: 'Insurance',
  aadhar: 'Aadhaar',
  profile_photo: 'Profile photo',
};

export function documentLabel(type: string): string {
  return DOCUMENT_LABELS[type] ?? type.replace(/_/g, ' ').replace(/\b\w/g, (c) => c.toUpperCase());
}

function extensionFor(doc: UploadedDocument): string {
  const fromName = doc.filename?.split('.').pop()?.toLowerCase();
  if (fromName && ['jpg', 'jpeg', 'png', 'pdf'].includes(fromName)) return fromName;
  return doc.file_kind === 'pdf' ? 'pdf' : doc.file_kind === 'image' ? 'jpg' : 'bin';
}

async function download(doc: UploadedDocument, token: string | null): Promise<string> {
  const dir = new Directory(Paths.cache, 'kyc-documents');
  if (!dir.exists) dir.create({ intermediates: true, idempotent: true });
  const target = new File(dir, `${doc.type}-${doc.key}.${extensionFor(doc)}`);
  const file = await File.downloadFileAsync(`${API_BASE_URL}${doc.download_path}`, target, {
    headers: { Accept: '*/*', ...(token ? { Authorization: `Bearer ${token}` } : {}) },
    idempotent: true,
  });
  return file.uri;
}

/** Downloads the document to the app cache and returns its local file URI. */
export async function fetchDocument(doc: UploadedDocument): Promise<string> {
  const token = getCachedToken() ?? (await loadToken());
  try {
    return await download(doc, token);
  } catch (err) {
    // An expired token (HTTP 401) is refreshed once, like the API client does.
    const unauthorized = err instanceof Error && /\b401\b/.test(err.message);
    if (unauthorized && (await refreshToken())) return download(doc, getCachedToken());
    throw err instanceof Error ? new Error(`Could not open the document. ${err.message}`) : err;
  }
}

/** Opens a PDF (or any non-image file) in the system viewer / share sheet. */
export async function openDocumentExternally(doc: UploadedDocument): Promise<void> {
  const uri = await fetchDocument(doc);
  if (!(await Sharing.isAvailableAsync())) throw new Error('No app on this phone can open this document.');
  await Sharing.shareAsync(uri, {
    mimeType: doc.file_kind === 'pdf' ? 'application/pdf' : doc.file_kind === 'image' ? 'image/jpeg' : undefined,
    UTI: doc.file_kind === 'pdf' ? 'com.adobe.pdf' : undefined,
    dialogTitle: documentLabel(doc.type),
  });
}
