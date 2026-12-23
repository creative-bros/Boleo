export type Condominio = {
  id: number;
  name: string;
};

export type UnitInfo = {
  id: number;
  unit_number: string;
  tower: string | null;
  owner_name: string | null;
  condominium?: { id: number | null; name: string | null };
  condominio?: string | null;
};

export type HistorialRow = {
  concepto: string;
  tipo: 'ordinaria' | 'extraordinaria';
  estatus: string;
  exigible: number;
  pagado: number;
  adeudo: number;
  vencido: boolean;
};

export type CuentaResumen = {
  monto_total: number;
  pagado_total: number;
  adeudo: number;
  resta: number;
  al_corriente: boolean;
};

export type Cuenta = {
  unit: UnitInfo;
  resumen: CuentaResumen;
  vencidas: HistorialRow[];
  ordinarias: HistorialRow[];
  extraordinarias: HistorialRow[];
  historial: HistorialRow[];
};

export type Comprobante = {
  id: number;
  status: 'pendiente' | 'aplicado' | 'rechazado';
  concepto: string | null;
  tipo: 'ordinaria' | 'extraordinaria' | null;
  file_type: 'photo' | 'pdf';
  folio: string | null;
  admin_notes: string | null;
  submitted_at: string | null;
  applied_at: string | null;
  mensaje: string;
};
