import * as DocumentPicker from 'expo-document-picker';
import { useRouter } from 'expo-router';
import { File, UploadType } from 'expo-file-system';
import * as ImagePicker from 'expo-image-picker';
import { useState } from 'react';
import { ActivityIndicator, Pressable, StyleSheet, Text, View } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { API_BASE_URL, ApiError, getToken } from '../api/client';
import { colors, fonts } from '../theme';
import type { Comprobante } from '../types';

type PickedFile = {
  uri: string;
  name: string;
  mimeType: string;
};

export default function UploadScreen() {
  const router = useRouter();
  const [file, setFile] = useState<PickedFile | null>(null);
  const [submitting, setSubmitting] = useState(false);
  const [result, setResult] = useState<Comprobante | null>(null);
  const [error, setError] = useState<string | null>(null);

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
          <Text style={styles.confirmationTitle}>¡Comprobante recibido!</Text>
          <Text style={styles.confirmationMessage}>{result.mensaje}</Text>
          <Pressable style={styles.primaryButton} onPress={() => router.replace('/home')}>
            <Text style={styles.primaryButtonText}>Volver a mi cuenta</Text>
          </Pressable>
        </View>
      </SafeAreaView>
    );
  }

  return (
    <SafeAreaView style={styles.safe}>
      <View style={styles.container}>
        <Pressable onPress={() => router.back()}>
          <Text style={styles.back}>‹ Volver</Text>
        </Pressable>

        <Text style={styles.title}>Subir comprobante de pago</Text>
        <Text style={styles.subtitle}>Toma una foto de tu ficha o transferencia, o adjunta el PDF.</Text>

        <Pressable style={styles.optionButton} onPress={takePhoto}>
          <Text style={styles.optionButtonText}>Tomar foto</Text>
        </Pressable>
        <Pressable style={styles.optionButton} onPress={pickFromLibrary}>
          <Text style={styles.optionButtonText}>Elegir foto de la galería</Text>
        </Pressable>
        <Pressable style={styles.optionButton} onPress={pickPdf}>
          <Text style={styles.optionButtonText}>Adjuntar archivo PDF</Text>
        </Pressable>

        {file ? <Text style={styles.selectedFile}>Seleccionado: {file.name}</Text> : null}
        {error ? <Text style={styles.error}>{error}</Text> : null}

        <Pressable style={styles.primaryButton} onPress={submit} disabled={submitting}>
          {submitting ? <ActivityIndicator color="#fff" /> : <Text style={styles.primaryButtonText}>Enviar comprobante</Text>}
        </Pressable>
      </View>
    </SafeAreaView>
  );
}

const styles = StyleSheet.create({
  safe: { flex: 1, backgroundColor: colors.bg },
  container: { flex: 1, padding: 20, justifyContent: 'center' },
  back: { color: colors.primary, fontFamily: fonts.semiBold, marginBottom: 20 },
  title: { fontSize: 22, fontFamily: fonts.bold, color: colors.text, marginBottom: 6 },
  subtitle: { fontSize: 14, fontFamily: fonts.regular, color: colors.muted, marginBottom: 24 },
  optionButton: {
    backgroundColor: colors.panel,
    borderRadius: 12,
    paddingVertical: 16,
    alignItems: 'center',
    marginBottom: 12,
    borderWidth: 1,
    borderColor: colors.border,
  },
  optionButtonText: { color: colors.primary, fontFamily: fonts.semiBold, fontSize: 15 },
  selectedFile: { marginTop: 10, color: colors.success, fontFamily: fonts.semiBold },
  error: { color: colors.danger, fontFamily: fonts.medium, marginTop: 14 },
  primaryButton: { backgroundColor: colors.primary, borderRadius: 12, paddingVertical: 16, alignItems: 'center', marginTop: 24 },
  primaryButtonText: { color: colors.white, fontFamily: fonts.bold, fontSize: 15 },
  confirmationBox: { flex: 1, justifyContent: 'center', padding: 28 },
  confirmationTitle: { fontSize: 22, fontFamily: fonts.bold, color: colors.primary, marginBottom: 12, textAlign: 'center' },
  confirmationMessage: { fontSize: 16, fontFamily: fonts.regular, color: colors.text, textAlign: 'center', lineHeight: 22 },
});
