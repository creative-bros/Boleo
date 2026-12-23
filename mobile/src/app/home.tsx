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
import { ActionButton, EmptyState } from '../components/ui';
import type { Cuenta, HistorialRow } from '../types';

function money(value: number): string {
  return `$${value.toLocaleString('es-MX', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
}

type TabKey = 'vencidas' | 'ordinarias' | 'extraordinarias' | 'historial';

const TABS: { key: TabKey; label: string }[] = [
  { key: 'vencidas', label: 'Vencidas' },
  { key: 'ordinarias', label: 'Ordinarias' },
  { key: 'extraordinarias', label: 'Extraordinarias' },
  { key: 'historial', label: 'Historial' },
];

export default function HomeScreen() {
  const router = useRouter();
  const { unit, logout } = useAuth();
  const [cuenta, setCuenta] = useState<Cuenta | null>(null);
  const [loading, setLoading] = useState(true);
  const [refreshing, setRefreshing] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [activeTab, setActiveTab] = useState<TabKey>('vencidas');
  const activeTabLabel = TABS.find((tab) => tab.key === activeTab)?.label ?? '';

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
          <View style={styles.headerIdentity}>
            <Text style={styles.eyebrow}>MI COMUNIDAD</Text>
            <Text style={styles.greeting}>Depto. {unit.unit_number}</Text>
            <Text style={styles.subGreeting}>{unit.condominium?.name ?? unit.condominio ?? ''}</Text>
          </View>
          <Pressable accessibilityRole="button" accessibilityLabel="Cerrar sesión" style={styles.logoutButton} onPress={handleLogout}>
            <Text style={styles.logout}>Salir</Text>
          </Pressable>
        </View>

        {error ? <View style={styles.errorBox}><Text accessibilityRole="alert" style={styles.error}>{error}</Text><ActionButton title="Volver a intentar" secondary onPress={() => { void load(); }} /></View> : null}

        {cuenta ? (
          <>
            <View style={styles.balancePanel}>
              <View style={styles.balanceHeading}>
                <Text style={styles.balanceLabel}>Resta por pagar</Text>
                <View style={styles.balanceBadge}><Text style={styles.balanceBadgeText}>{cuenta.resumen.al_corriente ? 'Al corriente' : 'Por pagar'}</Text></View>
              </View>
              <Text style={styles.balanceValue} adjustsFontSizeToFit numberOfLines={1}>{money(cuenta.resumen.resta)}</Text>
              <Text style={styles.balanceHint}>Consulta tus cuotas y lleva el seguimiento de tus pagos.</Text>
              <View style={styles.balanceDetails}>
                <View style={styles.balanceDetail}><Text style={styles.detailLabel}>Adeudo</Text><Text style={styles.detailValue}>{money(cuenta.resumen.adeudo)}</Text></View>
                <View style={styles.balanceDetail}><Text style={styles.detailLabel}>Pagado</Text><Text style={styles.detailValue}>{money(cuenta.resumen.pagado_total)}</Text></View>
              </View>
            </View>
            <Text style={styles.summaryNote}>Monto total registrado: {money(cuenta.resumen.monto_total)}</Text>
            <ActionButton title="Subir comprobante de pago" onPress={() => router.push('/upload')} />
            <ActionButton title="Ver mis comprobantes" secondary onPress={() => router.push('/comprobantes')} />

            <View style={styles.sectionHeading}><Text style={styles.sectionTitle}>Mis movimientos</Text><Text style={styles.sectionCount}>{cuenta[activeTab].length}</Text></View>
            <ScrollView horizontal showsHorizontalScrollIndicator={false} contentContainerStyle={styles.tabs}>
              {TABS.map((tab) => (
                <Pressable key={tab.key} accessibilityRole="tab" accessibilityState={{ selected: activeTab === tab.key }} onPress={() => setActiveTab(tab.key)} style={[styles.tab, activeTab === tab.key && styles.tabActive]}>
                  <Text style={[styles.tabText, activeTab === tab.key && styles.tabTextActive]}>{tab.label}</Text>
                </Pressable>
              ))}
            </ScrollView>

            <View style={styles.section}>
              {cuenta[activeTab].map((row: HistorialRow, index: number) => (
                <View
                  key={`${row.concepto}-${activeTab}-${index}`}
                  style={row.vencido ? styles.rowCardVencida : styles.rowCard}
                >
                  <View style={{ flex: 1 }}>
                    <Text style={styles.rowConcept}>{row.concepto}</Text>
                    <Text style={styles.rowStatus}>{row.estatus}</Text>
                  </View>
                  <Text style={row.vencido ? styles.rowAmountDanger : styles.rowAmount}>
                    {row.adeudo > 0 ? money(row.adeudo) : 'Pagado'}
                  </Text>
                </View>
              ))}
              {cuenta[activeTab].length === 0 ? (
                <EmptyState title={`Sin cuotas ${activeTab === 'historial' ? 'en el historial' : activeTabLabel.toLowerCase()}`} message="Aquí aparecerán los movimientos registrados por tu administración." />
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
  container: { padding: 22, paddingBottom: 40, width: '100%', maxWidth: 640, alignSelf: 'center' },
  header: { flexDirection: 'row', justifyContent: 'space-between', alignItems: 'center', gap: 12, marginBottom: 26 },
  headerIdentity: { flex: 1 },
  eyebrow: { fontSize: 10, letterSpacing: 1.6, fontFamily: fonts.semiBold, color: colors.muted, marginBottom: 6 },
  greeting: { fontSize: 26, letterSpacing: -0.8, fontFamily: fonts.semiBold, color: colors.text },
  subGreeting: { fontSize: 12, fontFamily: fonts.regular, color: colors.muted, marginTop: 4 },
  logoutButton: { minHeight: 44, paddingHorizontal: 14, justifyContent: 'center', borderWidth: 1, borderColor: colors.border, borderRadius: 10 },
  logout: { color: colors.muted, fontSize: 12, fontFamily: fonts.medium },
  errorBox: { marginBottom: 20 },
  error: { color: colors.danger, fontFamily: fonts.medium, fontSize: 13 },
  balancePanel: { backgroundColor: colors.primaryStrong, padding: 24, borderRadius: 22 },
  balanceHeading: { flexDirection: 'row', flexWrap: 'wrap', alignItems: 'center', justifyContent: 'space-between', gap: 10 },
  balanceLabel: { color: '#d0e6df', fontFamily: fonts.medium, fontSize: 13 },
  balanceBadge: { backgroundColor: '#285a50', borderRadius: 7, paddingHorizontal: 9, paddingVertical: 5 },
  balanceBadgeText: { color: '#edf8f2', fontFamily: fonts.medium, fontSize: 10 },
  balanceValue: { fontSize: 38, letterSpacing: -1.4, fontFamily: fonts.semiBold, color: colors.white, marginTop: 16, fontVariant: ['tabular-nums'] },
  balanceHint: { color: '#d0e6df', fontFamily: fonts.regular, fontSize: 12, lineHeight: 19, marginTop: 4 },
  balanceDetails: { flexDirection: 'row', flexWrap: 'wrap', gap: 20, borderTopWidth: 1, borderColor: '#37665c', paddingTop: 18, marginTop: 22 },
  balanceDetail: { flexGrow: 1, flexBasis: 100 },
  detailLabel: { color: '#d0e6df', fontFamily: fonts.regular, fontSize: 11 },
  detailValue: { color: colors.white, fontFamily: fonts.medium, fontSize: 16, marginTop: 4, fontVariant: ['tabular-nums'] },
  summaryNote: { fontSize: 11, lineHeight: 18, fontFamily: fonts.regular, color: colors.muted, marginTop: 12, marginBottom: 10 },
  sectionHeading: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', marginTop: 30, marginBottom: 14 },
  sectionTitle: { fontSize: 18, fontFamily: fonts.semiBold, color: colors.text },
  sectionCount: { fontFamily: fonts.medium, color: colors.muted, fontSize: 13 },
  tabs: { gap: 8, paddingBottom: 4 },
  tab: { paddingVertical: 12, paddingHorizontal: 15, borderRadius: 10, backgroundColor: colors.panel, borderWidth: 1, borderColor: colors.border, minHeight: 44 },
  tabActive: { backgroundColor: colors.primarySoft, borderColor: colors.primary },
  tabText: { fontFamily: fonts.medium, fontSize: 12, color: colors.muted },
  tabTextActive: { color: colors.primaryStrong },
  section: { marginTop: 14 },
  rowCard: { flexDirection: 'row', flexWrap: 'wrap', alignItems: 'center', gap: 12, backgroundColor: colors.panel, borderRadius: 12, padding: 16, marginBottom: 8, borderWidth: 1, borderColor: colors.border },
  rowCardVencida: { flexDirection: 'row', flexWrap: 'wrap', alignItems: 'center', gap: 12, backgroundColor: colors.panel, borderRadius: 12, padding: 16, marginBottom: 8, borderWidth: 1, borderColor: colors.border, borderLeftWidth: 3, borderLeftColor: colors.danger },
  rowConcept: { fontSize: 13, fontFamily: fonts.semiBold, color: colors.text },
  rowStatus: { fontSize: 11, fontFamily: fonts.regular, color: colors.muted, marginTop: 4 },
  rowAmount: { fontSize: 13, fontFamily: fonts.semiBold, color: colors.success, fontVariant: ['tabular-nums'] },
  rowAmountDanger: { fontSize: 13, fontFamily: fonts.semiBold, color: colors.danger, fontVariant: ['tabular-nums'] },
});
