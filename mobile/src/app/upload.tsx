import * as DocumentPicker from 'expo-document-picker';
import { useRouter } from 'expo-router';
import { File, UploadType } from 'expo-file-system';
import * as ImagePicker from 'expo-image-picker';
import { useEffect, useState } from 'react';
import { ActivityIndicator, Pressable, ScrollView, StyleSheet, Text, View } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { API_BASE_URL, apiRequest, ApiError, getToken } from '../api/client';
import { colors, fonts } from '../theme';
import { ActionButton, PageHeader, EmptyState } from '../components/ui';
import type { Comprobante, Cuenta, HistorialRow } from '../types';

type PickedFile = {
  uri: string;
  name: string;
  mimeType: string;
};

const OTRO_CONCEPTO = 'Otro pago';

function money(value: number): string {
  return `$${value.toLocaleString('es-MX', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
}

export default function UploadScreen() {
  const router = useRouter();
  const [cuenta, setCuenta] = useState<Cuenta | null>(null);
  const [loadingCuenta, setLoadingCuenta] = useState(true);
  const [concepto, setConcepto] = useState<string | null>(null);
  const [tipo, setTipo] = useState<'ordinaria' | 'extraordinaria' | null>(null);
  const [file, setFile] = useState<PickedFile | null>(null);
  const [submitting, setSubmitting] = useState(false);
  const [result, setResult] = useState<Comprobante | null>(null);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    void (async () => {
      try {
        const data = await apiRequest<Cuenta>('/cuenta');
        setCuenta(data);
      } catch {
        // Si no se puede cargar la cuenta, igual se puede subir el comprobante sin concepto.
      } finally {
        setLoadingCuenta(false);
      }
    })();
  }, []);

  const pendientes: HistorialRow[] = cuenta?.vencidas ?? [];

  const takePhoto = async () => {
    const permission = await ImagePicker.requestCameraPermissionsAsync();
    if (!permission.granted) {
      setError('Necesitamos acceso a tu cámara para tomar la foto del comprobante.');
      return;
    }

    const photo = await ImagePicker.launchCameraAsync({ quality: 0.7 });
    if (!photo.canceled && photo.assets[0]) {
      const asset = photo.assets[0];
      setFile({ uri: asset.uri, name: 'comprobante.jpg', mimeType: 'image/jpeg' });
      setError(null);
    }
  };

  const pickFromLibrary = async () => {
    const permission = await ImagePicker.requestMediaLibraryPermissionsAsync();
    if (!permission.granted) {
      setError('Necesitamos acceso a tus fotos para adjuntar el comprobante.');
      return;
    }

    const photo = await ImagePicker.launchImageLibraryAsync({ quality: 0.7 });
    if (!photo.canceled && photo.assets[0]) {
      const asset = photo.assets[0];
      setFile({ uri: asset.uri, name: 'comprobante.jpg', mimeType: 'image/jpeg' });
      setError(null);
    }
  };

  const pickPdf = async () => {
    const picked = await DocumentPicker.getDocumentAsync({ type: 'application/pdf' });
    if (!picked.canceled && picked.assets[0]) {
      const asset = picked.assets[0];
      setFile({ uri: asset.uri, name: asset.name ?? 'comprobante.pdf', mimeType: 'application/pdf' });
      setError(null);
    }
  };

  const submit = async () => {
    if (!concepto) {
      setError('Primero elige de qué mes o pago extraordinario es el comprobante.');
      return;
    }

    if (!file) {
      setError('Primero toma una foto o adjunta un PDF del pago.');
      return;
    }

    setSubmitting(true);
    setError(null);

    try {
      const token = await getToken();
      const nativeFile = new File(file.uri);
      const result = await nativeFile.upload(`${API_BASE_URL}/comprobantes`, {
        uploadType: UploadType.MULTIPART,
        fieldName: 'file',
        mimeType: file.mimeType,
        parameters: {
          concepto: concepto === OTRO_CONCEPTO ? '' : concepto,
          ...(tipo ? { tipo } : {}),
        },
        headers: {
          Accept: 'application/json',
          ...(token ? { Authorization: `Bearer ${token}` } : {}),
        },
      });

      const data = result.body ? JSON.parse(result.body) : {};

      if (result.status < 200 || result.status >= 300) {
        const message =
          data.message || (data.errors ? Object.values(data.errors).flat().join('\n') : 'No se pudo subir el comprobante.');
        throw new ApiError(message, result.status, data.errors);
      }

      setResult(data.comprobante);
    } catch (err: any) {
      setError(err.message ?? 'No se pudo subir el comprobante.');
    } finally {
      setSubmitting(false);
    }
  };

  if (result) {
    return (
      <SafeAreaView style={styles.safe}>
        <View style={styles.confirmationBox}>
          <Text style={styles.confirmationTitle}>Comprobante recibido</Text>
          <Text style={styles.confirmationMessage}>{result.mensaje}</Text>
          <ActionButton title="Volver a mi cuenta" onPress={() => router.replace('/home')} />
        </View>
      </SafeAreaView>
    );
  }

  return (
    <SafeAreaView style={styles.safe}>
      <ScrollView contentContainerStyle={styles.container}>
        <PageHeader title={concepto ? 'Adjunta tu comprobante' : 'Registra tu pago'} subtitle={concepto ? 'Paso 2 de 2 · Adjuntar y enviar' : 'Paso 1 de 2 · Elige el concepto'} onBack={() => {
          if (concepto && !loadingCuenta) { setConcepto(null); setTipo(null); return; }
          router.back();
        }} />
        {!concepto ? (
          <>
            <Text style={styles.sectionLabel}>¿A qué corresponde tu pago?</Text>
            <Text style={styles.subtitle}>Elige el mes o el cargo extraordinario del comprobante que vas a subir.</Text>

            {loadingCuenta ? (
              <ActivityIndicator color={colors.primary} style={{ marginTop: 20 }} />
            ) : (
              <>
                {pendientes.map((row, index) => (
                  <Pressable
                    key={`${row.concepto}-${index}`}
                    accessibilityRole="button"
                    style={styles.conceptCard}
                    onPress={() => {
                      setConcepto(row.concepto);
                      setTipo(row.tipo);
                    }}
                  >
                    <View style={{ flex: 1 }}>
                      <Text style={styles.conceptLabel}>{row.concepto}</Text>
                      <Text style={styles.conceptMeta}>{row.tipo === 'extraordinaria' ? 'Cuota extraordinaria' : 'Cuota ordinaria'}</Text>
                    </View>
                    <Text style={styles.conceptAmount}>{money(row.adeudo)}</Text>
                  </Pressable>
                ))}
                {pendientes.length === 0 ? (
                  <EmptyState title="Sin cuotas vencidas" message="Si realizaste un pago que todavía no aparece, elige Otro pago." />
                ) : null}

                <Pressable
                  style={styles.conceptCardOther}
                  onPress={() => {
                    setConcepto(OTRO_CONCEPTO);
                    setTipo(null);
                  }}
                >
                  <Text style={styles.conceptLabel}>Otro pago</Text>
                  <Text style={styles.conceptMeta}>Si tu pago no aparece en la lista.</Text>
                </Pressable>
              </>
            )}

            {error ? <Text style={styles.error}>{error}</Text> : null}
          </>
        ) : (
          <>
            <View style={styles.selectedConcept}><Text style={styles.conceptMeta}>CONCEPTO SELECCIONADO</Text><Text style={styles.conceptLabel}>{concepto}</Text></View>
            <Text style={styles.subtitle}>Toma una foto de tu ficha o transferencia, o adjunta el PDF.</Text>

            <Pressable accessibilityRole="button" style={styles.optionButton} onPress={takePhoto}>
              <Text style={styles.optionButtonText}>Tomar foto</Text>
            </Pressable>
            <Pressable accessibilityRole="button" style={styles.optionButton} onPress={pickFromLibrary}>
              <Text style={styles.optionButtonText}>Elegir foto de la galería</Text>
            </Pressable>
            <Pressable accessibilityRole="button" style={styles.optionButton} onPress={pickPdf}>
              <Text style={styles.optionButtonText}>Adjuntar archivo PDF</Text>
            </Pressable>

            {file ? <Text style={styles.selectedFile}>Seleccionado: {file.name}</Text> : null}
            {error ? <Text style={styles.error}>{error}</Text> : null}

            <ActionButton title="Enviar comprobante" onPress={submit} loading={submitting} disabled={!file} />
            <Text style={styles.privacyNote}>Tu administración revisará el comprobante y confirmará la aplicación del pago.</Text>
          </>
        )}
      </ScrollView>
    </SafeAreaView>
  );
}

const styles = StyleSheet.create({
  sectionLabel: { fontFamily: fonts.semiBold, fontSize: 17, color: colors.text, marginBottom: 8 },
  selectedConcept: { padding: 18, borderRadius: 14, backgroundColor: colors.primarySoft, gap: 7, marginBottom: 22 },
  privacyNote: { fontFamily: fonts.regular, fontSize: 12, lineHeight: 20, color: colors.muted, textAlign: 'center', marginTop: 16 },
  safe: { flex: 1, backgroundColor: colors.bg },
  container: { flexGrow: 1, padding: 22, paddingBottom: 40, maxWidth: 640, width: '100%', alignSelf: 'center' },
  back: { color: colors.primary, fontFamily: fonts.semiBold, marginBottom: 20 },
  title: { fontSize: 22, fontFamily: fonts.bold, color: colors.text, marginBottom: 6 },
  subtitle: { fontSize: 14, fontFamily: fonts.regular, color: colors.muted, marginBottom: 24 },
  optionButton: {
    backgroundColor: colors.panel,
    borderRadius: 14,
    minHeight: 58,
    paddingVertical: 16,
    alignItems: 'center',
    marginBottom: 12,
    borderWidth: 1,
    borderColor: colors.border,
  },
  optionButtonText: { color: colors.primary, fontFamily: fonts.semiBold, fontSize: 15 },
  selectedFile: { marginTop: 10, color: colors.success, fontFamily: fonts.semiBold },
  error: { color: colors.danger, fontFamily: fonts.medium, marginTop: 14 },
  confirmationBox: { flex: 1, justifyContent: 'center', padding: 28 },
  confirmationTitle: { fontSize: 22, fontFamily: fonts.bold, color: colors.primary, marginBottom: 12, textAlign: 'center' },
  confirmationMessage: { fontSize: 16, fontFamily: fonts.regular, color: colors.text, textAlign: 'center', lineHeight: 22 },
  conceptCard: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'center',
    backgroundColor: colors.panel,
    borderWidth: 1,
    borderColor: colors.border,
    borderRadius: 12,
    padding: 16,
    marginBottom: 10,
  },
  conceptCardOther: {
    backgroundColor: colors.panel,
    borderRadius: 12,
    padding: 16,
    marginTop: 8,
    borderWidth: 1,
    borderColor: colors.border,
  },
  conceptLabel: { fontSize: 15, fontFamily: fonts.semiBold, color: colors.text },
  conceptMeta: { fontSize: 12, fontFamily: fonts.regular, color: colors.muted, marginTop: 2 },
  conceptAmount: { fontSize: 15, fontFamily: fonts.bold, color: colors.text },
  emptyText: { color: colors.muted, fontFamily: fonts.regular, fontSize: 13, marginTop: 8 },
});
