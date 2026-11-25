import { useState } from 'react';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { useRouter } from 'expo-router';
import { ActivityIndicator, Pressable, ScrollView, Text, TextInput, View } from 'react-native';
import * as ImagePicker from 'expo-image-picker';
import { ImageManipulator, SaveFormat } from 'expo-image-manipulator';
import { Camera } from 'lucide-react-native';
import { repositories } from '@/shared/repositories';
import { useAuthStore } from '@/features/auth/store/authStore';
import { toast } from '@/shared/stores/toastStore';
import { Screen } from '@/shared/components/Screen';
import { AppHeader } from '@/shared/components/AppHeader';
import { Avatar } from '@/shared/components/ui/Avatar';
import { BottomSheet } from '@/shared/components/ui/BottomSheet';
import { colors } from '@/shared/theme';
import {
  avatarSource,
  confirmPhoneChange,
  sendPhoneChangeOtp,
  uploadAvatar,
  verifyEmailChange,
} from '@/features/profile/services/accountApi';
import { fg, themedStyles } from '@/shared/theme/adapt';

const AVATAR_SIZE = 512;

function errorMessage(error: unknown, fallback: string): string {
  return error instanceof Error && error.message ? error.message : fallback;
}

/** Change the mobile number: new number -> OTP to that number -> verify. */
function ChangePhoneSheet({ visible, onClose }: { visible: boolean; onClose: () => void }) {
  const setUser = useAuthStore((s) => s.setUser);
  const [phone, setPhone] = useState('');
  const [countryCode, setCountryCode] = useState('+91');
  const [otp, setOtp] = useState('');
  const [token, setToken] = useState<string | null>(null);
  const [pending, setPending] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const reset = () => {
    setPhone('');
    setOtp('');
    setToken(null);
    setError(null);
    setPending(false);
  };

  const close = () => {
    reset();
    onClose();
  };

  const digits = phone.replace(/\D/g, '');

  const send = async () => {
    if (digits.length < 7 || digits.length > 15) {
      setError('Enter a valid mobile number.');
      return;
    }
    setPending(true);
    setError(null);
    try {
      const result = await sendPhoneChangeOtp(digits, countryCode);
      setToken(result.token);
      toast('OTP sent');
    } catch (e) {
      setError(errorMessage(e, "Couldn't send the OTP."));
    } finally {
      setPending(false);
    }
  };

  const verify = async () => {
    if (!token) return;
    if (!/^\d{6}$/.test(otp)) {
      setError('Enter the 6-digit OTP.');
      return;
    }
    setPending(true);
    setError(null);
    try {
      const updated = await confirmPhoneChange({ phone: digits, country_code: countryCode, otp, token });
      if (updated && typeof updated === 'object' && 'id' in updated) setUser(updated);
      toast('Mobile number updated');
      close();
    } catch (e) {
      setPending(false);
      setError(errorMessage(e, "Couldn't verify the OTP."));
    }
  };

  return (
    <BottomSheet title="Change mobile number" visible={visible} onClose={close}>
      <Text style={styles.sheetDesc}>
        {token ? `Enter the 6-digit code sent to ${countryCode} ${digits}.` : "We'll send a one-time code to your new number."}
      </Text>
      {!token ? (
        <View style={[styles.phoneRow, { marginTop: 14 }]}>
          <TextInput value={countryCode} onChangeText={setCountryCode} style={[styles.input, styles.codeInput]} keyboardType="phone-pad" />
          <TextInput
            value={phone}
            onChangeText={setPhone}
            placeholder="New mobile number"
            placeholderTextColor={fg(colors.neutral[400])}
            style={[styles.input, styles.phoneInput]}
            keyboardType="phone-pad"
            autoFocus
          />
        </View>
      ) : (
        <TextInput
          value={otp}
          onChangeText={(v) => setOtp(v.replace(/\D/g, '').slice(0, 6))}
          placeholder="••••••"
          placeholderTextColor={fg(colors.neutral[400])}
          style={[styles.input, styles.otpInput]}
          keyboardType="number-pad"
          textContentType="oneTimeCode"
          autoComplete="sms-otp"
          maxLength={6}
          autoFocus
        />
      )}
      {error ? <Text style={styles.error}>{error}</Text> : null}
      <Pressable style={[styles.saveBtn, pending && { opacity: 0.6 }]} onPress={token ? verify : send} disabled={pending}>
        {pending ? <ActivityIndicator color={fg('#fff')} size="small" /> : <Text style={styles.saveText}>{token ? 'Verify & update' : 'Send OTP'}</Text>}
      </Pressable>
      {token ? (
        <Pressable onPress={() => { setToken(null); setOtp(''); setError(null); }} style={styles.linkBtn}>
          <Text style={styles.linkText}>Use a different number</Text>
        </Pressable>
      ) : null}
    </BottomSheet>
  );
}

/** Confirms a pending email change with the 6-digit code emailed to it. */
function VerifyEmailSheet({ email, visible, onClose, onDone }: {
  email: string;
  visible: boolean;
  onClose: () => void;
  onDone: () => void;
}) {
  const setUser = useAuthStore((s) => s.setUser);
  const [code, setCode] = useState('');
  const [pending, setPending] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const verify = async () => {
    if (!/^\d{6}$/.test(code)) {
      setError('Enter the 6-digit code.');
      return;
    }
    setPending(true);
    setError(null);
    try {
      const updated = await verifyEmailChange(code);
      if (updated && typeof updated === 'object' && 'id' in updated) setUser(updated);
      toast('Email updated');
      setCode('');
      onDone();
    } catch (e) {
      setError(errorMessage(e, "Couldn't verify the code."));
    } finally {
      setPending(false);
    }
  };

  return (
    <BottomSheet title="Confirm your new email" visible={visible} onClose={onClose}>
      <Text style={styles.sheetDesc}>Enter the 6-digit code we sent to {email}.</Text>
      <TextInput
        value={code}
        onChangeText={(v) => setCode(v.replace(/\D/g, '').slice(0, 6))}
        placeholder="••••••"
        placeholderTextColor={fg(colors.neutral[400])}
        style={[styles.input, styles.otpInput]}
        keyboardType="number-pad"
        textContentType="oneTimeCode"
        maxLength={6}
        autoFocus
      />
      {error ? <Text style={styles.error}>{error}</Text> : null}
      <Pressable style={[styles.saveBtn, pending && { opacity: 0.6 }]} onPress={verify} disabled={pending}>
        {pending ? <ActivityIndicator color={fg('#fff')} size="small" /> : <Text style={styles.saveText}>Confirm email</Text>}
      </Pressable>
    </BottomSheet>
  );
}

export default function EditProfileScreen() {
  const router = useRouter();
  const queryClient = useQueryClient();
  const user = useAuthStore((s) => s.user);
  const setUser = useAuthStore((s) => s.setUser);

  const [name, setName] = useState(user?.name ?? '');
  const [email, setEmail] = useState(user?.email ?? '');
  const [phoneOpen, setPhoneOpen] = useState(false);
  const [localAvatar, setLocalAvatar] = useState<string | null>(null);
  const [pendingEmail, setPendingEmail] = useState<string | null>(null);

  const update = useMutation({
    // The profile endpoint only accepts name/email; the mobile number changes
    // through the OTP-verified flow below.
    mutationFn: () =>
      repositories.user.updateProfile({
        name: name.trim() || undefined,
        email: email.trim() || undefined,
      }),
    onSuccess: (updated) => {
      const result = updated;
      setUser(updated);
      queryClient.invalidateQueries({ queryKey: ['auth-profile'] });
      // A changed email stays pending until the emailed code is confirmed.
      if (result.email_verification_required) {
        setPendingEmail(result.pending_email ?? email.trim());
        toast('Enter the code sent to your new email');
        return;
      }
      // The code could not be emailed (mail provider unavailable): the other
      // changes saved, the email did not change. Stay on the form so the
      // customer can retry later.
      if (result.email_delivery_failed) {
        setEmail(updated.email ?? '');
        toast("Profile saved, but we couldn't send a code to that email. Your email was not changed — try again later.", 'error');
        return;
      }
      toast('Profile updated');
      router.back();
    },
    onError: (error) => toast(errorMessage(error, "Couldn't update profile"), 'error'),
  });

  const avatar = useMutation({
    mutationFn: async () => {
      const picked = await ImagePicker.launchImageLibraryAsync({
        mediaTypes: ['images'],
        allowsEditing: true,
        aspect: [1, 1],
        quality: 1,
      });
      if (picked.canceled || !picked.assets?.[0]) return null;
      const asset = picked.assets[0];
      // Square-crop already applied by the picker; downscale + JPEG keeps the
      // upload under the backend's 2 MB limit.
      const context = ImageManipulator.manipulate(asset.uri);
      if ((asset.width ?? 0) > AVATAR_SIZE) context.resize({ width: AVATAR_SIZE });
      const rendered = await context.renderAsync();
      const saved = await rendered.saveAsync({ compress: 0.8, format: SaveFormat.JPEG });
      setLocalAvatar(saved.uri);
      return uploadAvatar({ uri: saved.uri, name: `avatar-${Date.now()}.jpg`, type: 'image/jpeg' });
    },
    onSuccess: (result) => {
      if (!result) return;
      if (user) setUser({ ...user, avatar: result.avatar ?? null });
      // Show the stored photo from now on; keep the local preview only when
      // the server did not echo a path back.
      if (result.avatar) setLocalAvatar(null);
      queryClient.invalidateQueries({ queryKey: ['auth-profile'] });
      toast('Profile photo updated');
    },
    onError: (error) => {
      setLocalAvatar(null);
      toast(errorMessage(error, "Couldn't upload photo"), 'error');
    },
  });

  const shownAvatar = localAvatar ?? avatarSource(user?.avatar);

  return (
    <Screen header={<AppHeader variant="dark" title="Edit profile" />} bottomNav={false}>
      <ScrollView contentContainerStyle={styles.content} keyboardShouldPersistTaps="handled" showsVerticalScrollIndicator={false}>
        <Pressable
          style={styles.avatarWrap}
          onPress={() => avatar.mutate()}
          disabled={avatar.isPending}
          accessibilityRole="button"
          accessibilityLabel="Change profile photo"
        >
          <View>
            <Avatar name={name || 'User'} size="lg" uri={shownAvatar} />
            <View style={styles.cameraBadge}>
              {avatar.isPending ? <ActivityIndicator color={fg('#fff')} size="small" /> : <Camera size={12} color={fg('#fff')} />}
            </View>
          </View>
          <Text style={styles.avatarHint}>{avatar.isPending ? 'Uploading…' : 'Change photo'}</Text>
        </Pressable>

        <View style={styles.card}>
          <Text style={styles.label}>Full name</Text>
          <TextInput value={name} onChangeText={setName} placeholder="Your name" placeholderTextColor={fg(colors.neutral[400])} style={styles.input} />

          <Text style={styles.label}>Email</Text>
          <TextInput value={email} onChangeText={setEmail} placeholder="you@example.com" placeholderTextColor={fg(colors.neutral[400])} style={styles.input} keyboardType="email-address" autoCapitalize="none" autoCorrect={false} />

          <Text style={styles.label}>Mobile number</Text>
          <View style={styles.phoneRow}>
            <View style={[styles.input, styles.phoneInput, styles.readOnly]}>
              <Text style={styles.readOnlyText}>
                {user?.phone ? `${user.country_code ? `+${String(user.country_code).replace(/\D/g, '')} ` : ''}${user.phone}` : 'Not added'}
              </Text>
            </View>
            <Pressable style={styles.changeBtn} onPress={() => setPhoneOpen(true)}>
              <Text style={styles.changeText}>{user?.phone ? 'Change' : 'Add'}</Text>
            </Pressable>
          </View>

          <Pressable style={[styles.saveBtn, update.isPending && { opacity: 0.6 }]} onPress={() => update.mutate()} disabled={update.isPending}>
            {update.isPending ? (
              <ActivityIndicator color={fg('#fff')} size="small" />
            ) : (
              <Text style={styles.saveText}>Save Changes</Text>
            )}
          </Pressable>
        </View>

        <Text style={styles.hint}>Your mobile number is verified with a one-time code before it changes.</Text>
      </ScrollView>

      <ChangePhoneSheet visible={phoneOpen} onClose={() => setPhoneOpen(false)} />
      <VerifyEmailSheet
        email={pendingEmail ?? ''}
        visible={pendingEmail !== null}
        onClose={() => setPendingEmail(null)}
        onDone={() => {
          setPendingEmail(null);
          router.back();
        }}
      />
    </Screen>
  );
}

const styles = themedStyles({
  content: {
    padding: 16,
    paddingBottom: 40,
  },
  avatarWrap: {
    alignItems: 'center',
    gap: 6,
    marginBottom: 18,
  },
  cameraBadge: {
    position: 'absolute',
    right: -2,
    bottom: -2,
    width: 24,
    height: 24,
    borderRadius: 12,
    borderWidth: 2,
    borderColor: '#fff',
    backgroundColor: colors.ink[900],
    alignItems: 'center',
    justifyContent: 'center',
  },
  avatarHint: {
    fontSize: 12,
    fontWeight: '700',
    color: colors.ink[800],
  },
  card: {
    backgroundColor: '#fff',
    borderRadius: 20,
    borderWidth: 1,
    borderColor: colors.neutral[100],
    padding: 16,
    gap: 6,
  },
  label: {
    fontSize: 13,
    fontWeight: '600',
    color: colors.ink[800],
    marginTop: 8,
  },
  input: {
    height: 46,
    borderRadius: 14,
    borderWidth: 1,
    borderColor: colors.neutral[200],
    paddingHorizontal: 14,
    fontSize: 14,
    color: colors.ink[900],
  },
  readOnly: {
    justifyContent: 'center',
    backgroundColor: colors.neutral[100],
  },
  readOnlyText: {
    fontSize: 14,
    color: colors.ink[800],
  },
  phoneRow: {
    flexDirection: 'row',
    gap: 10,
  },
  codeInput: {
    width: 76,
  },
  phoneInput: {
    flex: 1,
  },
  otpInput: {
    marginTop: 14,
    textAlign: 'center',
    letterSpacing: 8,
    fontSize: 20,
    fontWeight: '800',
  },
  changeBtn: {
    height: 46,
    paddingHorizontal: 16,
    borderRadius: 14,
    borderWidth: 1,
    borderColor: colors.ink[900],
    alignItems: 'center',
    justifyContent: 'center',
  },
  changeText: {
    fontSize: 14,
    fontWeight: '800',
    color: colors.ink[900],
  },
  saveBtn: {
    marginTop: 18,
    height: 48,
    borderRadius: 999,
    backgroundColor: colors.ink[900],
    alignItems: 'center',
    justifyContent: 'center',
  },
  saveText: {
    fontSize: 15,
    fontWeight: '800',
    color: '#fff',
  },
  hint: {
    marginTop: 14,
    textAlign: 'center',
    fontSize: 12,
    color: colors.neutral[400],
  },
  sheetDesc: {
    fontSize: 14,
    lineHeight: 21,
    color: colors.neutral[500],
  },
  error: {
    marginTop: 10,
    fontSize: 13,
    color: colors.danger,
  },
  linkBtn: {
    alignItems: 'center',
    paddingVertical: 12,
  },
  linkText: {
    fontSize: 13,
    fontWeight: '700',
    color: colors.ink[800],
  },
});
