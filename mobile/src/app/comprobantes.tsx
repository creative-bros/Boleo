import { useRouter } from 'expo-router';
import { useCallback, useEffect, useState } from 'react';
import { ActivityIndicator, Pressable, RefreshControl, ScrollView, StyleSheet, Text, View } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { apiRequest } from '../api/client';
import { colors, fonts } from '../theme';
import type { Comprobante } from '../types';

const STATUS_LABELS: Record<Comprobante['status'], string> = {
  pendiente: 'Pendiente',
  aplicado: 'Aplicado',
  rechazado: 'Rechazado',
};

function statusStyle(status: Comprobante['status']) {
  if (status === 'aplicado') return styles.badgeSuccess;
  if (status === 'rechazado') return styles.badgeDanger;
  return styles.badgeWarning;
}

function formatDate(value: string | null): string | null {
  if (!value) return null;
  const date = new Date(value);
  return date.toLocaleString('es-MX', { dateStyle: 'short', timeStyle: 'short' });
}

export default function ComprobantesScreen() {
  const router = useRouter();
  const [comprobantes, setComprobantes] = useState<Comprobante[]>([]);
  const [loading, setLoading] = useState(true);
  const [refreshing, setRefreshing] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const load = useCallback(async () => {
    try {
      const data = await apiRequest<{ comprobantes: Comprobante[] }>('/comprobantes');
      setComprobantes(data.comprobantes);
      setError(null);
    } catch (err: any) {
      setError(err.message ?? 'No se pudieron cargar tus comprobantes.');
    } finally {
      setLoading(false);
      setRefreshing(false);
    }
  }, []);

  useEffect(() => {
    void (async () => {
      await load();
    })();
  }, [load]);

  return (
    <SafeAreaView style={styles.safe}>
      <ScrollView
        contentContainerStyle={styles.container}
        refreshControl={
          <RefreshControl
            refreshing={refreshing}
            onRefresh={() => {
              setRefreshing(true);
              load();
            }}
          />
        }
      >
        <Pressable onPress={() => router.back()}>
          <Text style={styles.back}>‹ Volver</Text>
        </Pressable>

        <Text style={styles.title}>Mis comprobantes</Text>
        <Text style={styles.subtitle}>Historial de lo que has subido y su resultado.</Text>

        {error ? <Text style={styles.error}>{error}</Text> : null}

        {loading ? (
          <ActivityIndicator color={colors.primary} style={{ marginTop: 20 }} />
        ) : (
          <>
            {comprobantes.map((item) => (
              <View key={item.id} style={styles.card}>
                <View style={styles.cardHeader}>
                  <Text style={styles.cardConcepto}>{item.concepto ?? 'Pago sin concepto especificado'}</Text>
                  <View style={[styles.badge, statusStyle(item.status)]}>
                    <Text style={styles.badgeText}>{STATUS_LABELS[item.status]}</Text>
                  </View>
                </View>

                <Text style={styles.cardMensaje}>{item.mensaje}</Text>

                {item.status === 'rechazado' && item.admin_notes ? (
                  <Text style={styles.cardMotivo}>Motivo: {item.admin_notes}</Text>
                ) : null}

                {item.status === 'aplicado' ? (
                  <>
                    {item.folio ? <Text style={styles.cardMeta}>Folio: {item.folio}</Text> : null}
                    {item.admin_notes ? <Text style={styles.cardMotivo}>Nota: {item.admin_notes}</Text> : null}
                  </>
                ) : null}

                <Text style={styles.cardMeta}>
                  Subido {formatDate(item.submitted_at) ?? '—'}
                  {item.applied_at ? ` · Revisado ${formatDate(item.applied_at)}` : ''}
                </Text>
              </View>
            ))}

            {comprobantes.length === 0 ? (
              <Text style={styles.emptyText}>Aún no has subido ningún comprobante.</Text>
            ) : null}
          </>
        )}
      </ScrollView>
    </SafeAreaView>
  );
}

const styles = StyleSheet.create({
  safe: { flex: 1, backgroundColor: colors.bg },
  container: { padding: 20 },
  back: { color: colors.primary, fontFamily: fonts.semiBold, marginBottom: 20 },
  title: { fontSize: 22, fontFamily: fonts.bold, color: colors.text, marginBottom: 6 },
  subtitle: { fontSize: 14, fontFamily: fonts.regular, color: colors.muted, marginBottom: 20 },
  error: { color: colors.danger, fontFamily: fonts.medium, marginBottom: 14 },
  card: {
    backgroundColor: colors.panel,
    borderRadius: 12,
    padding: 16,
    marginBottom: 12,
    borderWidth: 1,
    borderColor: colors.border,
  },
  cardHeader: { flexDirection: 'row', justifyContent: 'space-between', alignItems: 'center', marginBottom: 8 },
  cardConcepto: { fontSize: 15, fontFamily: fonts.semiBold, color: colors.text, flex: 1, marginRight: 10 },
  cardMensaje: { fontSize: 13, fontFamily: fonts.regular, color: colors.text, marginBottom: 4 },
  cardMotivo: { fontSize: 13, fontFamily: fonts.medium, color: colors.danger, marginBottom: 4 },
  cardMeta: { fontSize: 12, fontFamily: fonts.regular, color: colors.muted, marginTop: 4 },
  badge: { borderRadius: 999, paddingHorizontal: 10, paddingVertical: 4 },
  badgeText: { fontSize: 11, fontFamily: fonts.bold, color: colors.white },
  badgeWarning: { backgroundColor: colors.warning },
  badgeSuccess: { backgroundColor: colors.success },
  badgeDanger: { backgroundColor: colors.danger },
  emptyText: { color: colors.muted, fontFamily: fonts.regular, fontSize: 13, marginTop: 20, textAlign: 'center' },
});
