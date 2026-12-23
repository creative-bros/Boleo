import { ActivityIndicator, Pressable, StyleSheet, Text, View } from 'react-native';
import { colors, fonts } from '../theme';

type ActionProps = {
  title: string;
  onPress: () => void;
  secondary?: boolean;
  loading?: boolean;
  disabled?: boolean;
};

export function ActionButton({ title, onPress, secondary, loading, disabled }: ActionProps) {
  return (
    <Pressable
      accessibilityRole="button"
      accessibilityState={{ disabled: disabled || loading, busy: loading }}
      disabled={disabled || loading}
      onPress={onPress}
      style={({ pressed }) => [styles.button, secondary && styles.secondary, pressed && styles.pressed, (disabled || loading) && styles.disabled]}
    >
      {loading ? <ActivityIndicator color={secondary ? colors.primary : colors.white} /> : (
        <Text style={[styles.buttonText, secondary && styles.secondaryText]}>{title}</Text>
      )}
    </Pressable>
  );
}

export function PageHeader({ title, subtitle, onBack }: { title: string; subtitle?: string; onBack?: () => void }) {
  return (
    <View style={styles.header}>
      {onBack ? <Pressable accessibilityRole="button" accessibilityLabel="Volver" hitSlop={8} onPress={onBack} style={styles.back}><Text style={styles.backText}>‹  Volver</Text></Pressable> : null}
      <Text accessibilityRole="header" style={styles.title}>{title}</Text>
      {subtitle ? <Text style={styles.subtitle}>{subtitle}</Text> : null}
    </View>
  );
}

export function EmptyState({ title, message }: { title: string; message: string }) {
  return <View style={styles.empty}><View style={styles.emptyMark}><Text style={styles.emptyMarkText}>—</Text></View><Text style={styles.emptyTitle}>{title}</Text><Text style={styles.emptyMessage}>{message}</Text></View>;
}

const styles = StyleSheet.create({
  button: { minHeight: 54, backgroundColor: colors.primary, borderRadius: 12, paddingVertical: 15, paddingHorizontal: 18, alignItems: 'center', justifyContent: 'center', marginTop: 12 },
  secondary: { backgroundColor: colors.panel, borderWidth: 1, borderColor: colors.border },
  buttonText: { color: colors.white, fontFamily: fonts.semiBold, fontSize: 14, textAlign: 'center' },
  secondaryText: { color: colors.primary },
  pressed: { opacity: 0.8, transform: [{ scale: 0.99 }] },
  disabled: { opacity: 0.55 },
  header: { marginBottom: 24 },
  back: { alignSelf: 'flex-start', minHeight: 44, justifyContent: 'center', marginBottom: 14 },
  backText: { color: colors.primary, fontFamily: fonts.medium, fontSize: 14 },
  title: { fontSize: 28, lineHeight: 36, letterSpacing: -0.8, fontFamily: fonts.semiBold, color: colors.text },
  subtitle: { fontSize: 14, lineHeight: 22, color: colors.muted, fontFamily: fonts.regular, marginTop: 8 },
  empty: { alignItems: 'center', paddingVertical: 28, paddingHorizontal: 20, borderRadius: 16, backgroundColor: colors.panel, borderWidth: 1, borderColor: colors.border },
  emptyMark: { width: 44, height: 44, borderRadius: 14, backgroundColor: colors.primarySoft, alignItems: 'center', justifyContent: 'center', marginBottom: 14 },
  emptyMarkText: { fontSize: 24, color: colors.primary },
  emptyTitle: { fontFamily: fonts.semiBold, fontSize: 15, color: colors.text, textAlign: 'center' },
  emptyMessage: { fontFamily: fonts.regular, fontSize: 13, lineHeight: 21, color: colors.muted, textAlign: 'center', marginTop: 6 },
});
