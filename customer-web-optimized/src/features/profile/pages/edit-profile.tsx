import { useEffect, useRef, useState } from 'react';
import { useMutation } from '@tanstack/react-query';
import { Link } from 'react-router-dom';
import { ArrowLeft, Camera, Loader2, MapPin } from 'lucide-react';
import { repositories } from '@/shared/repositories';
import { useAuthStore } from '@/features/auth/store/authStore';
import { Card } from '@/shared/components/ui/card';
import { Button } from '@/shared/components/ui/button';
import { Input } from '@/shared/components/ui/input';
import { Avatar } from '@/shared/components/ui/avatar';
import { toast } from '@/shared/components/ui/toast';
import { useLiveLocationStore } from '@/shared/stores/liveLocationStore';
import { cn } from '@/shared/utils/utils';

const AVATAR_TYPES = ['image/jpeg', 'image/png', 'image/webp'];
const AVATAR_MAX_BYTES = 2 * 1024 * 1024;

/**
 * "Share live location during deliveries": the account-level answer to the
 * consent sheet on the order / ride tracking pages. Hidden while the feature
 * is switched off on the server.
 */
function LiveLocationSetting({ userId }: { userId: number }) {
  const loaded = useLiveLocationStore((s) => s.loaded && s.userId === userId);
  const consent = useLiveLocationStore((s) => s.consent);
  const enabled = useLiveLocationStore((s) => s.enabled);
  const [saving, setSaving] = useState(false);

  useEffect(() => {
    void useLiveLocationStore.getState().load(userId);
  }, [userId]);

  if (!loaded || !enabled) return null;

  const on = consent === true;
  const toggle = async () => {
    setSaving(true);
    try {
      await useLiveLocationStore.getState().setConsent(!on);
      toast(!on ? 'Live location sharing on' : 'Live location sharing off');
    } catch {
      toast('Could not save. Please try again.', 'error');
    } finally {
      setSaving(false);
    }
  };

  return (
    <Card className="p-5">
      <h2 className="mb-3 text-sm font-bold uppercase tracking-wide text-neutral-500">Privacy</h2>
      <div className="flex items-start gap-3">
        <MapPin className="mt-0.5 h-5 w-5 shrink-0 text-neutral-500" aria-hidden />
        <div className="min-w-0 flex-1">
          <p id="live-location-setting" className="text-sm font-semibold text-neutral-900">
            Share live location during deliveries
          </p>
          <p className="mt-0.5 text-xs text-neutral-500">
            Your delivery partner or driver can find you while an order or ride is active. Stops when it ends.
          </p>
        </div>
        <button
          type="button"
          role="switch"
          aria-checked={on}
          aria-labelledby="live-location-setting"
          disabled={saving}
          onClick={() => void toggle()}
          className={cn(
            'relative inline-flex h-7 w-12 shrink-0 items-center rounded-full transition-colors focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-600 disabled:opacity-60',
            on ? 'bg-brand-600' : 'bg-neutral-300'
          )}
        >
          <span
            className={cn(
              'inline-block h-5 w-5 rounded-full bg-white shadow transition-transform',
              on ? 'translate-x-6' : 'translate-x-1'
            )}
          />
        </button>
      </div>
    </Card>
  );
}

export function EditProfilePage() {
  const { user, setUser } = useAuthStore();
  const [name, setName] = useState(user?.name ?? '');
  const [email, setEmail] = useState(user?.email ?? '');
  const [phone, setPhone] = useState(user?.phone ?? '');

  const save = useMutation({
    mutationFn: () =>
      repositories.user.updateProfile({
        name: name || undefined,
        email: email || undefined,
        phone: phone || undefined,
      }),
    onSuccess: (updated) => {
      setUser(updated);
      toast('Profile updated');
    },
    onError: () => toast('Could not update profile', 'error'),
  });

  // POST /profile/avatar: the photo is stored on the account, so it also shows
  // on the customer's record in the admin panel.
  const fileInput = useRef<HTMLInputElement>(null);
  const avatar = useMutation({
    mutationFn: (file: File) => repositories.user.uploadAvatar(file),
    onSuccess: (result) => {
      if (user) setUser({ ...user, avatar: result.avatar ?? null });
      toast('Profile photo updated');
    },
    onError: (err) => toast(err instanceof Error ? err.message : 'Could not upload photo', 'error'),
  });

  const onPickPhoto = (event: React.ChangeEvent<HTMLInputElement>) => {
    const file = event.target.files?.[0];
    event.target.value = '';
    if (!file) return;
    if (!AVATAR_TYPES.includes(file.type)) {
      toast('Choose a JPG, PNG or WebP photo', 'error');
      return;
    }
    if (file.size > AVATAR_MAX_BYTES) {
      toast('Photo must be 2 MB or smaller', 'error');
      return;
    }
    avatar.mutate(file);
  };

  return (
    <div className="mx-auto max-w-md space-y-5">
      <div>
        <Link to="/profile" className="mb-1 inline-flex items-center gap-1 text-sm font-semibold text-brand-600">
          <ArrowLeft className="h-4 w-4" /> Profile
        </Link>
        <h1 className="text-xl font-extrabold text-neutral-900">Edit profile</h1>
      </div>

      <Card className="flex items-center gap-4 p-5">
        <button
          type="button"
          onClick={() => fileInput.current?.click()}
          disabled={avatar.isPending}
          aria-label="Change profile photo"
          className="relative shrink-0 rounded-full focus:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 focus-visible:ring-offset-2"
        >
          <Avatar src={user?.avatar} name={name || 'User'} size="lg" />
          <span className="absolute -bottom-0.5 -right-0.5 flex h-6 w-6 items-center justify-center rounded-full border-2 border-white bg-brand-600 text-white">
            {avatar.isPending ? <Loader2 className="h-3 w-3 animate-spin" /> : <Camera className="h-3 w-3" />}
          </span>
        </button>
        <input
          ref={fileInput}
          type="file"
          accept={AVATAR_TYPES.join(',')}
          className="hidden"
          onChange={onPickPhoto}
        />
        <div>
          <p className="text-sm font-bold text-neutral-900">{name || 'Your name'}</p>
          <button
            type="button"
            onClick={() => fileInput.current?.click()}
            disabled={avatar.isPending}
            className="text-xs font-semibold text-brand-600 disabled:text-neutral-400"
          >
            {avatar.isPending ? 'Uploading…' : user?.avatar ? 'Change photo' : 'Add photo'}
          </button>
        </div>
      </Card>

      <Card className="space-y-4 p-5">
        <Input label="Full name" value={name} onChange={(e) => setName(e.target.value)} />
        <Input label="Email" type="email" value={email} onChange={(e) => setEmail(e.target.value)} />
        <Input label="Phone" value={phone} onChange={(e) => setPhone(e.target.value)} />
        <Button className="w-full" onClick={() => save.mutate()} disabled={save.isPending}>
          {save.isPending && <Loader2 className="h-4 w-4 animate-spin" />}
          Save changes
        </Button>
      </Card>

      {user?.id ? <LiveLocationSetting userId={user.id} /> : null}
    </div>
  );
}