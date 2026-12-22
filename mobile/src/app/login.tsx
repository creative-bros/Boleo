import { useRouter } from 'expo-router';
import { useEffect, useState } from 'react';
import {
  ActivityIndicator,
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
import { colors, fonts, radius } from '../theme';
import type { Condominio, UnitInfo } from '../types';

export default function LoginScreen() {
  const router = useRouter();
  const { login } = useAuth();

  const [condominios, setCondominios] = useState<Condominio[]>([]);
  const [condominioId, setCondominioId] = useState<number | null>(null);
  const [pickerOpen, setPickerOpen] = useState(false);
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

  const handleSubmit = async () => {
    if (!condominioId || !unitNumber.trim() || !phone.trim()) {
      setError('Completa el condominio, el número de departamento (o tu nombre) y tu teléfono.');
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
              source={require('../../assets/brand/logo-white-transparent.png')}
              style={styles.logo}
              resizeMode="contain"
            />
            <Text style={styles.tagline}>Portal de residentes</Text>
          </View>

          <View style={styles.card}>
            <Text style={styles.cardTitle}>Accede a tu cuenta</Text>
            <Text style={styles.cardSubtitle}>Usa los datos de tu departamento</Text>

            <Text style={styles.label}>Condominio</Text>
            <Pressable style={styles.selectField} onPress={() => setPickerOpen(true)}>
              <Text style={selectedCondominio ? styles.selectValue : styles.selectPlaceholder}>
                {selectedCondominio ? selectedCondominio.name : 'Selecciona tu condominio'}
              </Text>
            </Pressable>

            <Text style={styles.label}>Número de departamento o tu nombre</Text>
            <TextInput
              style={styles.input}
              value={unitNumber}
              onChangeText={setUnitNumber}
              placeholder="Ej. 103 o Juan Pérez"
              placeholderTextColor={colors.muted}
              autoCapitalize="words"
            />

            <Text style={styles.label}>Número de teléfono</Text>
            <TextInput
              style={styles.input}
              value={phone}
              onChangeText={setPhone}
              placeholder="Tu número registrado"
              placeholderTextColor={colors.muted}
              keyboardType="phone-pad"
            />

            {error ? <Text style={styles.error}>{error}</Text> : null}

            <Pressable style={styles.button} onPress={handleSubmit} disabled={loading}>
              {loading ? <ActivityIndicator color={colors.white} /> : <Text style={styles.buttonText}>Entrar</Text>}
            </Pressable>
          </View>
        </ScrollView>
      </KeyboardAvoidingView>

      <Modal visible={pickerOpen} animationType="slide" transparent>
        <View style={styles.modalBackdrop}>
          <View style={styles.modalSheet}>
            <Text style={styles.modalTitle}>Selecciona tu condominio</Text>
            <ScrollView>
              {condominios.map((item) => (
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
              {condominios.length === 0 ? (
                <Text style={styles.modalEmpty}>No hay condominios disponibles todavía.</Text>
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
  safe: { flex: 1, backgroundColor: colors.primaryStrong },
  scroll: { flexGrow: 1, justifyContent: 'center' },
  brandSection: { alignItems: 'center', paddingTop: 36, paddingBottom: 28 },
  logo: { width: 180, height: 72 },
  tagline: {
    color: 'rgba(255,255,255,0.82)',
    fontFamily: fonts.medium,
    fontSize: 13,
    letterSpacing: 1,
    textTransform: 'uppercase',
    marginTop: 10,
  },
  card: {
    backgroundColor: colors.white,
    borderRadius: radius + 8,
    marginHorizontal: 20,
    marginBottom: 28,
    padding: 26,
  },
  cardTitle: { fontFamily: fonts.bold, fontSize: 20, color: colors.primary },
  cardSubtitle: { fontFamily: fonts.regular, fontSize: 13, color: colors.muted, marginTop: 4, marginBottom: 18 },
  label: { fontFamily: fonts.medium, color: colors.text, fontSize: 13, marginBottom: 6, marginTop: 14 },
  input: {
    backgroundColor: colors.bg,
    borderRadius: 12,
    paddingHorizontal: 14,
    paddingVertical: 12,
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
  button: {
    borderRadius: 12,
    paddingVertical: 15,
    marginTop: 26,
    alignItems: 'center',
    backgroundColor: colors.primary,
  },
  buttonText: { color: colors.white, fontSize: 15, fontFamily: fonts.bold },
  modalBackdrop: { flex: 1, backgroundColor: 'rgba(11,63,58,0.45)', justifyContent: 'flex-end' },
  modalSheet: { backgroundColor: colors.white, borderTopLeftRadius: 22, borderTopRightRadius: 22, padding: 20, maxHeight: '70%' },
  modalTitle: { fontFamily: fonts.bold, fontSize: 16, color: colors.primary, marginBottom: 12 },
  modalOption: { paddingVertical: 14, borderBottomWidth: 1, borderBottomColor: colors.border },
  modalOptionText: { fontFamily: fonts.regular, fontSize: 15, color: colors.text },
  modalEmpty: { fontFamily: fonts.regular, color: colors.muted, paddingVertical: 20, textAlign: 'center' },
  modalClose: { paddingVertical: 14, alignItems: 'center' },
  modalCloseText: { color: colors.primary, fontFamily: fonts.semiBold },
});
