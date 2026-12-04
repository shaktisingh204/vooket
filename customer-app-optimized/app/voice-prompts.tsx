/**
 * R4-6 notification sounds picker for the customer app. Ported from
 * vendor-app/app/voice-prompts.tsx: lists every lifecycle event the admin
 * uploaded customer clips for and lets the user pick which clip plays on that
 * event. The pick is saved per-device via SecureStore (writePicks) and read
 * by the push handler when the next notification lands.
 */
import React, { useEffect, useMemo, useRef, useState } from 'react';
import { ActivityIndicator, FlatList, Pressable, StyleSheet, Text, View, Alert } from 'react-native';
import { Audio } from 'expo-av';
import { Ionicons } from '@expo/vector-icons';
import { Screen } from '@/shared/components/Screen';
import { colors } from '@/shared/theme';
import {
  listVoicePrompts,
  readPicks,
  savePick,
  type VoicePromptAudio,
} from '@/repositories/voicePrompts';

export default function VoicePromptsScreen() {
  const [loading, setLoading] = useState(true);
  const [audios, setAudios] = useState<VoicePromptAudio[]>([]);
  const [picks, setPicks] = useState<Record<string, number>>({});
  const [playingId, setPlayingId] = useState<number | null>(null);
  const soundRef = useRef<Audio.Sound | null>(null);

  useEffect(() => {
    let cancelled = false;
    (async () => {
      const [list, picked] = await Promise.all([listVoicePrompts('customer'), readPicks()]);
      if (cancelled) return;
      setAudios(list);
      setPicks(picked);
      setLoading(false);
    })();
    return () => {
      cancelled = true;
    };
  }, []);

  useEffect(
    () => () => {
      soundRef.current?.unloadAsync().catch(() => undefined);
      soundRef.current = null;
    },
    [],
  );

  const grouped = useMemo(() => {
    return audios.reduce<Record<string, VoicePromptAudio[]>>((acc, a) => {
      (acc[a.event] = acc[a.event] || []).push(a);
      return acc;
    }, {});
  }, [audios]);

  const preview = async (audio: VoicePromptAudio) => {
    try {
      if (soundRef.current) {
        await soundRef.current.unloadAsync().catch(() => undefined);
        soundRef.current = null;
      }
      const { sound } = await Audio.Sound.createAsync({ uri: audio.audio_url });
      soundRef.current = sound;
      setPlayingId(audio.id);
      sound.setOnPlaybackStatusUpdate((s) => {
        if ('didJustFinish' in s && s.didJustFinish) setPlayingId(null);
      });
      await sound.playAsync();
    } catch (err) {
      setPlayingId(null);
      Alert.alert('Could not play clip', String(err));
    }
  };

  const pick = async (event: string, audioId: number) => {
    await savePick(event, audioId);
    setPicks((prev) => ({ ...prev, [event]: audioId }));
  };

  if (loading) {
    return (
      <Screen>
        <View style={styles.centered}>
          <ActivityIndicator color={colors.brand[600]} />
        </View>
      </Screen>
    );
  }

  const events = Object.keys(grouped);

  if (events.length === 0) {
    return (
      <Screen>
        <View style={styles.centered}>
          <Text style={styles.emptyText}>
            Admin has not uploaded any notification clips yet.
          </Text>
        </View>
      </Screen>
    );
  }

  return (
    <Screen>
      <FlatList
        data={events}
        keyExtractor={(e) => e}
        contentContainerStyle={styles.list}
        renderItem={({ item: event }) => (
          <View style={styles.card}>
            <Text style={styles.cardTitle}>{event}</Text>
            {grouped[event].map((a) => {
              const selected = picks[event] === a.id;
              return (
                <View key={a.id} style={styles.row}>
                  <Pressable onPress={() => pick(event, a.id)} style={styles.rowPick}>
                    <Ionicons
                      name={selected ? 'radio-button-on' : 'radio-button-off'}
                      size={22}
                      color={selected ? colors.brand[600] : colors.ink[500]}
                    />
                    <Text style={styles.rowLabel}>{a.label}</Text>
                  </Pressable>
                  <Pressable onPress={() => preview(a)} hitSlop={12}>
                    <Ionicons
                      name={playingId === a.id ? 'volume-high' : 'play-circle-outline'}
                      size={26}
                      color={colors.brand[600]}
                    />
                  </Pressable>
                </View>
              );
            })}
          </View>
        )}
      />
    </Screen>
  );
}

const styles = StyleSheet.create({
  centered: { flex: 1, alignItems: 'center', justifyContent: 'center', padding: 24 },
  emptyText: { color: colors.ink[500], textAlign: 'center' },
  list: { padding: 16, gap: 12 },
  card: {
    backgroundColor: colors.white,
    borderRadius: 16,
    padding: 14,
    borderWidth: 1,
    borderColor: colors.ink[100],
  },
  cardTitle: { color: colors.ink[900], fontSize: 15, fontWeight: '600', marginBottom: 8 },
  row: {
    flexDirection: 'row',
    alignItems: 'center',
    paddingVertical: 8,
    borderTopWidth: 1,
    borderTopColor: colors.ink[100],
  },
  rowPick: { flex: 1, flexDirection: 'row', alignItems: 'center', gap: 8 },
  rowLabel: { color: colors.ink[900], fontSize: 14 },
});
