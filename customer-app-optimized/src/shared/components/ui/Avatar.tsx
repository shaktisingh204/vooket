import { Image, Text, View } from 'react-native';
import { colors } from '@/shared/theme';
import { assetUrl } from '@/shared/utils/assetUrl';
import { themedStyles } from '@/shared/theme/adapt';

/**
 * Round avatar: the photo when `uri` is given (relative storage paths are
 * resolved against the API origin), otherwise the name's initials.
 */
export function Avatar({ name, size = 'sm', uri }: { name: string; size?: 'sm' | 'md' | 'lg'; uri?: string | null }) {
  const dim = size === 'lg' ? 56 : size === 'sm' ? 28 : 40;
  const initials = (name || 'G')
    .split(' ')
    .map((p) => p[0])
    .slice(0, 2)
    .join('')
    .toUpperCase();
  if (uri) {
    return (
      <Image
        source={{ uri: assetUrl(uri) }}
        style={[styles.avatar, { width: dim, height: dim, borderRadius: dim / 2 }]}
        accessibilityLabel={`${name} profile photo`}
      />
    );
  }
  return (
    <View style={[styles.avatar, { width: dim, height: dim, borderRadius: dim / 2 }]}>
      <Text style={[styles.initials, { fontSize: size === 'lg' ? 18 : size === 'sm' ? 12 : 15 }]}>{initials}</Text>
    </View>
  );
}

const styles = themedStyles({
  avatar: {
    backgroundColor: colors.brand[600],
    alignItems: 'center',
    justifyContent: 'center',
  },
  initials: {
    color: '#fff',
    fontWeight: '800',
  },
});
