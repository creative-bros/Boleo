import { useRouter } from 'expo-router';
import { useCallback, useEffect, useState } from 'react';
import {
  ActivityIndicator,
  Pressable,
  RefreshControl,
  ScrollView,
  StyleSheet,
  Text,
  View,
} from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { apiRequest } from '../api/client';
import { useAuth } from '../context/AuthContext';
import { colors, fonts } from '../theme';
import type { Cuenta } from '../types';

function money(value: number): string {
  return `$${value.toLocaleString('es-MX', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
}

export default function HomeScreen() {
  const router = useRouter();
  const { unit, logout } = useAuth();
  const [cuenta, setCuenta] = useState<Cuenta | null>(null);
  const [loading, setLoading] = useState(true);
  const [refreshing, setRefreshing] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const load = useCallback(async () => {
    try {
      const data = await apiRequest<Cuenta>('/cuenta');
      setCuenta(data);
      setError(null);
    } catch (err: any) {
      if (err.status === 401) {
        await logout();
        router.replace('/login');
        return;
      }
      setError(err.message ?? 'No se pudo cargar tu cuenta.');
    } finally {
      setLoading(false);
      setRefreshing(false);
    }
  }, [logout, router]);

  useEffect(() => {
    void (async () => {
      await load();
    })();
  }, [load]);

  const handleLogout = async () => {
    await logout();
    router.replace('/login');
  };

  if (!unit || loading) {
    return (
      <SafeAreaView style={styles.safeCenter}>
        <ActivityIndicator size="large" color={colors.primary} />
      </SafeAreaView>
    );
  }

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
        <View style={styles.header}>
          <View>
            <Text style={styles.greeting}>Depto. {unit.unit_number}</Text>
            <Text style={styles.subGreeting}>{unit.condominium?.name ?? unit.condominio ?? ''}</Text>
          </View>
          <Pressable onPress={handleLogout}>
            <Text style={styles.logout}>Salir</Text>
          </Pressable>
        </View>

        {error ? <Text style={styles.error}>{error}</Text> : null}

        {cuenta ? (
          <>
            <View style={styles.summaryRow}>
              <View style={[styles.summaryCard, styles.summaryCardDanger]}>
                <Text style={styles.summaryLabel}>Adeudo</Text>
                <Text style={styles.summaryValue}>{money(cuenta.resumen.adeudo)}</Text>
              </View>
              <View style={styles.summaryCard}>
                <Text style={styles.summaryLabel}>Resta por pagar</Text>
                <Text style={styles.summaryValue}>{money(cuenta.resumen.resta)}</Text>
              </View>
            </View>
            <Text style={styles.summaryNote}>
              Monto total: {money(cuenta.resumen.monto_total)} · Pagado: {money(cuenta.resumen.pagado_total)}
            </Text>

            <Pressable style={styles.uploadButton} onPress={() => router.push('/upload')}>
              <Text style={styles.uploadButtonText}>Subir comprobante de pago</Text>
            </Pressable>

            {cuenta.vencidas.length > 0 ? (
              <View style={styles.section}>
                <Text style={styles.sectionTitle}>Cuotas vencidas</Text>
                {cuenta.vencidas.map((row, index) => (
                  <View key={`${row.concepto}-${index}`} style={styles.rowCardVencida}>
                    <Text style={styles.rowConcept}>{row.concepto}</Text>
                    <Text style={styles.rowAmountDanger}>{money(row.adeudo)}</Text>
                  </View>
                ))}
              </View>
            ) : null}

            <View style={styles.section}>
              <Text style={styles.sectionTitle}>Historial</Text>
              {cuenta.historial.map((row, index) => (
                <View key={`${row.concepto}-h-${index}`} style={styles.rowCard}>
                  <View style={{ flex: 1 }}>
                    <Text style={styles.rowConcept}>{row.concepto}</Text>
                    <Text style={styles.rowStatus}>{row.estatus}</Text>
                  </View>
                  <Text style={row.vencido ? styles.rowAmountDanger : styles.rowAmount}>
                    {row.adeudo > 0 ? money(row.adeudo) : 'Pagado'}
                  </Text>
                </View>
              ))}
              {cuenta.historial.length === 0 ? (
                <Text style={styles.emptyText}>Aún no hay movimientos registrados.</Text>
              ) : null}
            </View>
          </>
        ) : null}
      </ScrollView>
    </SafeAreaView>
  );
}

const styles = StyleSheet.create({
  safe: { flex: 1, backgroundColor: colors.bg },
  safeCenter: { flex: 1, backgroundColor: colors.bg, justifyContent: 'center', alignItems: 'center' },
  container: { padding: 20 },
  header: { flexDirection: 'row', justifyContent: 'space-between', alignItems: 'center', marginBottom: 20 },
  greeting: { fontSize: 22, fontFamily: fonts.bold, color: colors.primary },
  subGreeting: { fontSize: 14, fontFamily: fonts.regular, color: colors.muted },
  logout: { color: colors.danger, fontFamily: fonts.semiBold },
  error: { color: colors.danger, fontFamily: fonts.medium, marginBottom: 12 },
  summaryRow: { flexDirection: 'row', gap: 12 },
  summaryCard: { flex: 1, backgroundColor: colors.panel, borderRadius: 14, padding: 16, elevation: 1 },
  summaryCardDanger: { backgroundColor: colors.dangerSoft },
  summaryLabel: { fontSize: 13, fontFamily: fonts.medium, color: colors.muted },
  summaryValue: { fontSize: 22, fontFamily: fonts.bold, color: colors.primary, marginTop: 4 },
  summaryNote: { fontSize: 12, fontFamily: fonts.regular, color: colors.muted, marginTop: 10 },
  uploadButton: { backgroundColor: colors.primary, borderRadius: 12, paddingVertical: 14, alignItems: 'center', marginTop: 20 },
  uploadButtonText: { color: colors.white, fontFamily: fonts.bold, fontSize: 15 },
  section: { marginTop: 26 },
  sectionTitle: { fontSize: 16, fontFamily: fonts.bold, color: colors.text, marginBottom: 10 },
  rowCard: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'center',
    backgroundColor: colors.panel,
    borderRadius: 10,
    padding: 14,
    marginBottom: 8,
  },
  rowCardVencida: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'center',
    backgroundColor: colors.dangerSoft,
    borderRadius: 10,
    padding: 14,
    marginBottom: 8,
  },
  rowConcept: { fontSize: 14, fontFamily: fonts.semiBold, color: colors.text },
  rowStatus: { fontSize: 12, fontFamily: fonts.regular, color: colors.muted, marginTop: 2 },
  rowAmount: { fontSize: 14, fontFamily: fonts.bold, color: colors.success },
  rowAmountDanger: { fontSize: 14, fontFamily: fonts.bold, color: colors.danger },
  emptyText: { color: colors.muted, fontFamily: fonts.regular, fontSize: 13 },
});
