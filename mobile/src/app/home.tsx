import { useRouter } from 'expo-router';
import { useCallback, useEffect, useState } from 'react';
import {
  ActivityIndicator,
  Modal,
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
  const [menuOpen, setMenuOpen] = useState(false);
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

            <Pressable style={styles.secondaryButton} onPress={() => router.push('/comprobantes')}>
              <Text style={styles.secondaryButtonText}>Ver mis comprobantes</Text>
            </Pressable>

            <Pressable style={styles.menuBar} onPress={() => setMenuOpen(true)}>
              <Text style={styles.menuIcon}>☰</Text>
              <Text style={styles.menuLabel}>{activeTabLabel}</Text>
            </Pressable>

            <Modal
              visible={menuOpen}
              transparent
              animationType="fade"
              onRequestClose={() => setMenuOpen(false)}
            >
              <Pressable style={styles.menuOverlay} onPress={() => setMenuOpen(false)}>
                <View style={styles.menuSheet}>
                  {TABS.map((tab) => (
                    <Pressable
                      key={tab.key}
                      style={[styles.menuOption, activeTab === tab.key ? styles.menuOptionActive : null]}
                      onPress={() => {
                        setActiveTab(tab.key);
                        setMenuOpen(false);
                      }}
                    >
                      <Text style={activeTab === tab.key ? styles.menuOptionTextActive : styles.menuOptionText}>
                        {tab.label}
                      </Text>
                    </Pressable>
                  ))}
                </View>
              </Pressable>
            </Modal>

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
                <Text style={styles.emptyText}>No hay movimientos en esta categoría.</Text>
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
  secondaryButton: {
    backgroundColor: colors.panel,
    borderRadius: 12,
    paddingVertical: 14,
    alignItems: 'center',
    marginTop: 10,
    borderWidth: 1,
    borderColor: colors.border,
  },
  secondaryButtonText: { color: colors.primary, fontFamily: fonts.semiBold, fontSize: 14 },
  menuBar: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 10,
    backgroundColor: colors.panel,
    borderRadius: 12,
    paddingVertical: 12,
    paddingHorizontal: 14,
    marginTop: 24,
  },
  menuIcon: { fontSize: 18, color: colors.primary },
  menuLabel: { fontSize: 15, fontFamily: fonts.bold, color: colors.text },
  menuOverlay: { flex: 1, backgroundColor: 'rgba(0,0,0,0.4)', justifyContent: 'center', padding: 24 },
  menuSheet: { backgroundColor: colors.white, borderRadius: 16, overflow: 'hidden' },
  menuOption: { paddingVertical: 16, paddingHorizontal: 20, borderBottomWidth: 1, borderBottomColor: colors.border },
  menuOptionActive: { backgroundColor: colors.primarySoft },
  menuOptionText: { fontSize: 15, fontFamily: fonts.medium, color: colors.text },
  menuOptionTextActive: { fontSize: 15, fontFamily: fonts.bold, color: colors.primary },
  section: { marginTop: 18 },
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
