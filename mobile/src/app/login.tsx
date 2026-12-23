import { useRouter } from 'expo-router';
import { useEffect, useState } from 'react';
import {
  Image,
  KeyboardAvoidingView,
  Modal,
  Platform,
  Pressable,
  ScrollView,
  StyleSheet,
  Text,
  TextInput,
  View,
} from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { apiRequest } from '../api/client';
import { useAuth } from '../context/AuthContext';
import { colors, fonts } from '../theme';
import { ActionButton } from '../components/ui';
import type { Condominio, UnitInfo } from '../types';

export default function LoginScreen() {
  const router = useRouter();
  const { login } = useAuth();

  const [condominios, setCondominios] = useState<Condominio[]>([]);
  const [condominioId, setCondominioId] = useState<number | null>(null);
  const [pickerOpen, setPickerOpen] = useState(false);
  const [condominiumSearch, setCondominiumSearch] = useState('');
  const [unitNumber, setUnitNumber] = useState('');
  const [phone, setPhone] = useState('');
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    apiRequest<{ condominios: Condominio[] }>('/condominios', { auth: false })
      .then((data) => setCondominios(data.condominios))
      .catch(() => setError('No se pudo cargar la lista de condominios. Revisa tu conexión.'));
  }, []);

  const selectedCondominio = condominios.find((item) => item.id === condominioId);
  const visibleCondominios = condominios.filter((item) => item.name.toLocaleLowerCase().includes(condominiumSearch.toLocaleLowerCase().trim()));

  const handleSubmit = async () => {
    if (!condominioId || !unitNumber.trim()) {
      setError('Completa el condominio y el número de departamento (o tu nombre).');
      return;
    }

    setError(null);
    setLoading(true);

    try {
      const data = await apiRequest<{ token: string; unit: UnitInfo }>('/login', {
        method: 'POST',
        auth: false,
        body: {
          condominium_profile_id: condominioId,
          unit_number: unitNumber.trim(),
          phone: phone.trim(),
        },
      });

      await login(data.token, data.unit);
      router.replace('/home');
    } catch (err: any) {
      setError(err.message ?? 'No se pudo iniciar sesión.');
    } finally {
      setLoading(false);
    }
  };

  return (
    <SafeAreaView style={styles.safe}>
      <KeyboardAvoidingView style={{ flex: 1 }} behavior={Platform.OS === 'ios' ? 'padding' : undefined}>
        <ScrollView contentContainerStyle={styles.scroll} keyboardShouldPersistTaps="handled">
          <View style={styles.brandSection}>
            <Image
              source={require('../../assets/brand/logo-positive.png')}
              style={styles.logo}
              resizeMode="contain"
            />
            <Text style={styles.tagline}>TU ESPACIO EN BOLEO</Text>
            <Text style={styles.welcome}>Tu comunidad,
siempre contigo.</Text>
          </View>

          <View style={styles.card}>
            <Text style={styles.cardTitle}>Accede a tu cuenta</Text>
            <Text style={styles.cardSubtitle}>Consulta tus cuotas y comparte tus comprobantes.</Text>

            <Text style={styles.label}>Condominio</Text>
            <Pressable accessibilityRole="button" accessibilityLabel="Seleccionar condominio" style={styles.selectField} onPress={() => setPickerOpen(true)}>
              <Text style={selectedCondominio ? styles.selectValue : styles.selectPlaceholder}>
                {selectedCondominio ? selectedCondominio.name : 'Selecciona tu condominio'}
              </Text>
            </Pressable>

            <Text style={styles.label}>Departamento o nombre</Text>
            <TextInput
              style={styles.input}
              accessibilityLabel="Departamento o nombre"
              value={unitNumber}
              onChangeText={setUnitNumber}
              placeholder="Ej. 103 o Juan Pérez"
              placeholderTextColor={colors.muted}
              autoCapitalize="words"
            />

            <Text style={styles.label}>Teléfono (opcional)</Text>
            <TextInput
              style={styles.input}
              accessibilityLabel="Teléfono opcional"
              value={phone}
              onChangeText={setPhone}
              placeholder="Tu número registrado"
              placeholderTextColor={colors.muted}
              keyboardType="phone-pad"
            />

            {error ? <Text style={styles.error}>{error}</Text> : null}

            <ActionButton title="Entrar a mi cuenta" onPress={handleSubmit} loading={loading} />
            <Text style={styles.help}>Usa los datos registrados con tu administración.</Text>
          </View>
        </ScrollView>
      </KeyboardAvoidingView>

      <Modal visible={pickerOpen} animationType="slide" transparent onRequestClose={() => setPickerOpen(false)}>
        <View style={styles.modalBackdrop}>
          <View style={styles.modalSheet}>
            <Text style={styles.modalTitle}>Selecciona tu condominio</Text>
            <TextInput style={styles.input} accessibilityLabel="Buscar condominio" placeholder="Buscar condominio…" placeholderTextColor={colors.muted} value={condominiumSearch} onChangeText={setCondominiumSearch} />
            <ScrollView keyboardShouldPersistTaps="handled">
              {visibleCondominios.map((item) => (
                <Pressable
                  key={item.id}
                  style={styles.modalOption}
                  onPress={() => {
                    setCondominioId(item.id);
                    setPickerOpen(false);
                  }}
                >
                  <Text style={styles.modalOptionText}>{item.name}</Text>
                </Pressable>
              ))}
              {visibleCondominios.length === 0 ? (
                <Text style={styles.modalEmpty}>{condominiumSearch ? 'No encontramos ese condominio. Intenta con otro nombre.' : 'No hay condominios disponibles todavía.'}</Text>
              ) : null}
            </ScrollView>
            <Pressable style={styles.modalClose} onPress={() => setPickerOpen(false)}>
              <Text style={styles.modalCloseText}>Cerrar</Text>
            </Pressable>
          </View>
        </View>
      </Modal>
    </SafeAreaView>
  );
}

const styles = StyleSheet.create({
  welcome: { color: colors.text, fontSize: 30, lineHeight: 39, letterSpacing: -0.8, fontFamily: fonts.semiBold, marginTop: 10 },
  help: { color: colors.muted, fontFamily: fonts.regular, fontSize: 11, textAlign: 'center', lineHeight: 18, marginTop: 18 },
  safe: { flex: 1, backgroundColor: colors.bg },
  scroll: { flexGrow: 1, justifyContent: 'center', maxWidth: 560, width: '100%', alignSelf: 'center' },
  brandSection: { alignItems: 'flex-start', paddingTop: 32, paddingBottom: 26, paddingHorizontal: 28 },
  logo: { width: 128, height: 60, marginBottom: 26 },
  tagline: {
    color: colors.muted,
    fontFamily: fonts.medium,
    fontSize: 13,
    letterSpacing: 1,
    textTransform: 'uppercase',
    marginTop: 10,
  },
  card: {
    backgroundColor: colors.white,
    borderRadius: 22,
    marginHorizontal: 20,
    marginBottom: 28,
    padding: 24,
    borderWidth: 1,
    borderColor: colors.border,
  },
  cardTitle: { fontFamily: fonts.bold, fontSize: 22, color: colors.text },
  cardSubtitle: { fontFamily: fonts.regular, fontSize: 13, color: colors.muted, marginTop: 4, marginBottom: 8 },
  label: { fontFamily: fonts.medium, color: colors.text, fontSize: 13, marginBottom: 6, marginTop: 14 },
  input: {
    backgroundColor: colors.bg,
    borderRadius: 12,
    paddingHorizontal: 14,
    paddingVertical: 14,
    minHeight: 52,
    fontSize: 15,
    fontFamily: fonts.regular,
    color: colors.text,
    borderWidth: 1,
    borderColor: colors.border,
  },
  selectField: {
    backgroundColor: colors.bg,
    borderRadius: 12,
    paddingHorizontal: 14,
    paddingVertical: 14,
    borderWidth: 1,
    borderColor: colors.border,
  },
  selectValue: { fontSize: 15, fontFamily: fonts.medium, color: colors.text },
  selectPlaceholder: { fontSize: 15, fontFamily: fonts.regular, color: colors.muted },
  error: { color: colors.danger, marginTop: 14, fontFamily: fonts.medium, fontSize: 13 },
  modalBackdrop: { flex: 1, backgroundColor: 'rgba(11,63,58,0.45)', justifyContent: 'flex-end' },
  modalSheet: { backgroundColor: colors.white, borderTopLeftRadius: 22, borderTopRightRadius: 22, padding: 20, maxHeight: '70%' },
  modalTitle: { fontFamily: fonts.bold, fontSize: 16, color: colors.primary, marginBottom: 12 },
  modalOption: { paddingVertical: 14, borderBottomWidth: 1, borderBottomColor: colors.border },
  modalOptionText: { fontFamily: fonts.regular, fontSize: 15, color: colors.text },
  modalEmpty: { fontFamily: fonts.regular, color: colors.muted, paddingVertical: 20, textAlign: 'center' },
  modalClose: { paddingVertical: 14, alignItems: 'center' },
  modalCloseText: { color: colors.primary, fontFamily: fonts.semiBold },
});
