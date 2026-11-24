import React, { useState } from 'react';
import { ActivityIndicator, Alert, Linking, Platform, Pressable, Text, View } from 'react-native';
import * as DocumentPicker from 'expo-document-picker';
import * as ImagePicker from 'expo-image-picker';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { Badge, Card, colors, styles } from '@/components/ui';
import { errorMessage } from '@/lib/api';
import {
  KYC_MAX_BYTES,
  KYC_MIME_TYPES,
  kycLabel,
  kycMimeType,
  latestByType,
  recommendedKycTypes,
  type KycDocument,
  type VendorKind,
} from '@/lib/onboarding';
import { onboardingApi } from '@/repositories/onboarding';

/** `file` is the browser File on web, where a {uri} descriptor cannot be posted. */
type Picked = { uri: string; name: string; mimeType: string; file?: Blob };

const statusColor = (status: string): string =>
  status === 'approved' ? colors.success : status === 'rejected' ? colors.primary : colors.warn;

const STATUS_LABEL: Record<string, string> = { pending: 'Under review', approved: 'Verified', rejected: 'Rejected' };

/** Ask for a document: photo (camera or gallery) or a PDF / image file. Null when cancelled or unusable. */
async function pickDocument(source: 'camera' | 'gallery' | 'file'): Promise<Picked | null> {
  if (source === 'file') {
    const res = await DocumentPicker.getDocumentAsync({ type: KYC_MIME_TYPES, copyToCacheDirectory: true, multiple: false });
    const asset = res.canceled ? null : res.assets?.[0];
    if (!asset) return null;
    return checked(asset.uri, asset.name, asset.mimeType, asset.size, asset.file);
  }
  const perm = source === 'camera' ? await ImagePicker.requestCameraPermissionsAsync() : await ImagePicker.requestMediaLibraryPermissionsAsync();
  if (!perm.granted) {
    Alert.alert('Permission needed', source === 'camera' ? 'Allow camera access to photograph the document.' : 'Allow photo access to choose the document.');
    return null;
  }
  const opts: ImagePicker.ImagePickerOptions = { mediaTypes: ['images'], quality: 0.8 };
  const res = source === 'camera' ? await ImagePicker.launchCameraAsync(opts) : await ImagePicker.launchImageLibraryAsync(opts);
  const asset = res.canceled ? null : res.assets?.[0];
  if (!asset) return null;
  return checked(asset.uri, asset.fileName ?? `document-${Date.now()}.jpg`, asset.mimeType ?? 'image/jpeg', asset.fileSize, asset.file);
}

function checked(uri: string, name: string, mime: string | null | undefined, size: number | null | undefined, file?: Blob): Picked | null {
  const mimeType = kycMimeType(mime, name);
  if (!mimeType) {
    Alert.alert('Unsupported file', 'Upload a JPG, PNG or PDF file.');
    return null;
  }
  if (size && size > KYC_MAX_BYTES) {
    Alert.alert('File too large', 'Upload a file under 5 MB.');
    return null;
  }
  return { uri, name, mimeType, ...(file ? { file } : {}) };
}

/**
 * KYC documents for the store owner: what has been uploaded, its review
 * status and the reason for a rejection, with upload / replace per type.
 */
export function KycDocuments({ vendorType, canUpload }: { vendorType?: VendorKind; canUpload: boolean }) {
  const qc = useQueryClient();
  const q = useQuery({ queryKey: ['kyc-documents'], queryFn: () => onboardingApi.documents() });
  const [uploading, setUploading] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [opening, setOpening] = useState<number | null>(null);

  /** Files are private: fetch a short-lived signed link and open it in the phone's viewer. */
  const view = async (doc: KycDocument) => {
    if (!doc.download_path) return;
    setError(null);
    setOpening(doc.id);
    try {
      const { url } = await onboardingApi.documentLink(doc.download_path);
      await Linking.openURL(url);
    } catch (e) {
      setError(errorMessage(e));
    } finally {
      setOpening(null);
    }
  };

  const upload = async (type: string, source: 'camera' | 'gallery' | 'file') => {
    setError(null);
    let picked: Picked | null;
    try {
      picked = await pickDocument(source);
    } catch (e) {
      setError(errorMessage(e));
      return;
    }
    if (!picked) return;
    setUploading(type);
    try {
      await onboardingApi.uploadDocument(type, picked);
      await qc.invalidateQueries({ queryKey: ['kyc-documents'] });
    } catch (e) {
      setError(errorMessage(e));
    } finally {
      setUploading(null);
    }
  };

  const choose = (type: string) =>
    Platform.OS === 'web'
      ? void upload(type, 'file')
      : Alert.alert(kycLabel(type), 'JPG, PNG or PDF, up to 5 MB.', [
          { text: 'Take photo', onPress: () => void upload(type, 'camera') },
          { text: 'Choose photo', onPress: () => void upload(type, 'gallery') },
          { text: 'Choose PDF or file', onPress: () => void upload(type, 'file') },
          { text: 'Cancel', style: 'cancel' },
        ]);

  if (q.isLoading) {
    return (
      <Card>
        <Text style={styles.h2}>KYC documents</Text>
        <ActivityIndicator color={colors.primary} style={{ marginTop: 12 }} />
      </Card>
    );
  }
  if (q.isError || !q.data) {
    return (
      <Card>
        <Text style={styles.h2}>KYC documents</Text>
        <Text style={styles.error}>{errorMessage(q.error)}</Text>
        <Pressable accessibilityRole="button" onPress={() => void q.refetch()}>
          <Text style={{ color: colors.primary, fontWeight: '700' }}>Retry</Text>
        </Pressable>
      </Card>
    );
  }

  const latest = latestByType(q.data.documents);
  const recommended = recommendedKycTypes(vendorType).filter((t) => q.data.types.includes(t));
  const ordered = [...recommended, ...q.data.types.filter((t) => !recommended.includes(t))];

  return (
    <Card>
      <Text style={styles.h2}>KYC documents</Text>
      <Text style={[styles.muted, { marginBottom: 8, fontSize: 12 }]}>
        Upload clear photos or PDFs. Recommended for your business: {recommended.map(kycLabel).join(', ') || 'ID proof'}.
      </Text>
      {error ? <Text style={styles.error}>{error}</Text> : null}
      {ordered.map((type) => {
        const doc: KycDocument | undefined = latest[type];
        const busy = uploading === type;
        const showButton = canUpload && doc?.status !== 'approved';
        return (
          <View key={type} style={{ paddingVertical: 10, borderTopWidth: 1, borderTopColor: colors.border }}>
            <View style={{ flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between' }}>
              <View style={{ flex: 1, paddingRight: 8 }}>
                <Text style={styles.bold}>
                  {kycLabel(type)}
                  {recommended.includes(type) ? <Text style={{ color: colors.primary }}> *</Text> : null}
                </Text>
                {doc?.filename ? (
                  <Text style={[styles.muted, { fontSize: 12 }]} numberOfLines={1}>
                    {doc.filename}
                  </Text>
                ) : (
                  <Text style={[styles.muted, { fontSize: 12 }]}>Not uploaded</Text>
                )}
              </View>
              {doc ? <Badge text={STATUS_LABEL[doc.status] ?? doc.status} color={statusColor(doc.status)} /> : null}
              {canUpload && doc?.download_path ? (
                <Pressable
                  accessibilityRole="button"
                  accessibilityLabel={`View ${kycLabel(type)}`}
                  disabled={opening !== null}
                  onPress={() => void view(doc)}
                  style={{ marginLeft: 8, paddingHorizontal: 10, paddingVertical: 6 }}
                >
                  {opening === doc.id ? <ActivityIndicator size="small" color={colors.primary} /> : <Text style={{ color: colors.primary, fontWeight: '700' }}>View</Text>}
                </Pressable>
              ) : null}
              {showButton ? (
                <Pressable
                  accessibilityRole="button"
                  accessibilityLabel={`${doc ? 'Replace' : 'Upload'} ${kycLabel(type)}`}
                  disabled={uploading !== null}
                  onPress={() => choose(type)}
                  style={{ marginLeft: 8, paddingHorizontal: 12, paddingVertical: 6, borderRadius: 8, borderWidth: 1, borderColor: colors.primary, opacity: uploading && !busy ? 0.5 : 1 }}
                >
                  {busy ? <ActivityIndicator size="small" color={colors.primary} /> : <Text style={{ color: colors.primary, fontWeight: '700' }}>{doc ? 'Replace' : 'Upload'}</Text>}
                </Pressable>
              ) : null}
            </View>
            {doc?.status === 'rejected' && doc.rejection_reason ? (
              <Text style={[styles.error, { marginTop: 4, marginBottom: 0 }]}>Reason: {doc.rejection_reason}</Text>
            ) : null}
          </View>
        );
      })}
    </Card>
  );
}
