@php
    use App\Models\PaymentProof;

    $statusLabels = [
        PaymentProof::STATUS_PENDIENTE => 'Pendiente',
        PaymentProof::STATUS_APLICADO => 'Aplicado',
        PaymentProof::STATUS_RECHAZADO => 'Rechazado',
    ];

    $statusBadges = [
        PaymentProof::STATUS_PENDIENTE => 'badge--warning',
        PaymentProof::STATUS_APLICADO => 'badge--success',
        PaymentProof::STATUS_RECHAZADO => 'badge--danger',
    ];
@endphp

<section class="section-stack">
    <div class="section-intro">
        <div>
            <p class="section-intro__eyebrow">App de residentes</p>
            <h3 class="section-intro__title">Comprobantes de pago recibidos</h3>
        </div>
        <p class="section-intro__note">Cada comprobante que un residente sube desde la app aparece aquí para revisión antes de aplicarse en Finanzas.</p>
    </div>

    <section class="stats-grid stats-grid--three">
        @foreach ($summary as $item)
            <article class="stat-card stat-card--{{ $item['tone'] }}">
                <span>{{ $item['label'] }}</span>
                <strong>{{ $item['value'] }}</strong>
                <small>{{ $item['meta'] }}</small>
            </article>
        @endforeach
    </section>
</section>

<section class="section-stack">
    <div class="section-intro">
        <div>
            <p class="section-intro__eyebrow">Filtro</p>
            <h3 class="section-intro__title">Estatus de los comprobantes</h3>
        </div>
    </div>

    <section class="panel">
        <form class="form-grid" method="GET" action="{{ route('accept-payments') }}">
            <label class="field">
                <span>Estatus</span>
                <select name="status" class="select-field">
                    <option value="pendiente" @selected($statusFilter === 'pendiente')>Pendientes</option>
                    <option value="aplicado" @selected($statusFilter === 'aplicado')>Aplicados</option>
                    <option value="rechazado" @selected($statusFilter === 'rechazado')>Rechazados</option>
                    <option value="all" @selected($statusFilter === 'all')>Todos</option>
                </select>
            </label>
            <div class="form-actions">
                <button class="button button--primary" type="submit">Aplicar filtro</button>
            </div>
        </form>
    </section>
</section>

<section class="section-stack">
    <div class="section-intro">
        <div>
            <p class="section-intro__eyebrow">Comprobantes</p>
            <h3 class="section-intro__title">Detalle</h3>
        </div>
        <p class="section-intro__note">{{ $proofs->count() }} resultado(s) en la vista actual.</p>
    </div>

    @if ($proofs->isEmpty())
        <section class="panel">
            <div class="empty-state empty-state--large">
                <strong>No hay comprobantes para mostrar</strong>
                <p>Cuando un residente suba un pago desde la app, aparecerá aquí para que lo revises y lo apliques en Finanzas.</p>
            </div>
        </section>
    @else
        <section class="quote-request-list">
            @foreach ($proofs as $proof)
                @php
                    $statusLabel = $statusLabels[$proof->status] ?? $proof->status;
                    $statusBadge = $statusBadges[$proof->status] ?? 'badge--neutral';
                    $unitLabel = trim(($proof->unit?->tower ?: '').' '.$proof->unit?->unit_number);
                @endphp

                <article class="quote-request-card">
                    <div class="quote-request-card__header">
                        <div>
                            <p class="section-intro__eyebrow">{{ $proof->condominiumProfile?->commercial_name ?: 'Condominio sin nombre' }}</p>
                            <h3>Depto. {{ $unitLabel ?: 'Sin número' }}</h3>
                            <span>{{ $proof->unit?->owner_name ?: 'Residente sin nombre' }}</span>
                        </div>
                        <div class="quote-request-card__actions">
                            <span class="badge {{ $statusBadge }}">{{ $statusLabel }}</span>
                            <a
                                class="button button--ghost button--small"
                                href="{{ route('accept-payments.file', $proof) }}"
                                target="_blank"
                                rel="noopener"
                            >Ver comprobante</a>
                        </div>
                    </div>

                    <div class="quote-request-meta">
                        @if ($proof->concepto)
                            <div>
                                <span>Concepto</span>
                                <strong>{{ $proof->concepto }}</strong>
                                @if ($proof->tipo)
                                    <small>{{ $proof->tipo === 'extraordinaria' ? 'Cuota extraordinaria' : 'Cuota ordinaria' }}</small>
                                @endif
                            </div>
                        @endif
                        <div>
                            <span>Tipo de archivo</span>
                            <strong>{{ strtoupper($proof->file_type) }}</strong>
                            <small>Recibido {{ optional($proof->submitted_at)->format('d/m/Y H:i') }}</small>
                        </div>
                        @if ($proof->resident_notes)
                            <div>
                                <span>Nota del residente</span>
                                <strong>{{ $proof->resident_notes }}</strong>
                            </div>
                        @endif
                        @if ($proof->status === PaymentProof::STATUS_APLICADO)
                            <div>
                                <span>Folio aplicado</span>
                                <strong>{{ $proof->folio }}</strong>
                                <small>
                                    Por {{ $proof->appliedBy?->name ?? 'usuario no disponible' }}
                                    el {{ optional($proof->applied_at)->format('d/m/Y H:i') }}
                                </small>
                            </div>
                            @if ($proof->admin_notes)
                                <div>
                                    <span>Motivo de aceptación</span>
                                    <strong>{{ $proof->admin_notes }}</strong>
                                </div>
                            @endif
                        @endif
                        @if ($proof->status === PaymentProof::STATUS_RECHAZADO)
                            <div>
                                <span>Motivo de rechazo</span>
                                <strong>{{ $proof->admin_notes }}</strong>
                                <small>
                                    Por {{ $proof->appliedBy?->name ?? 'usuario no disponible' }}
                                    el {{ optional($proof->applied_at)->format('d/m/Y H:i') }}
                                </small>
                            </div>
                        @endif
                    </div>

                    <div class="quote-request-preview">
                        @if ($proof->file_type === 'photo')
                            <a href="{{ route('accept-payments.file', $proof) }}" target="_blank" rel="noopener">
                                <img
                                    src="{{ route('accept-payments.file', $proof) }}"
                                    alt="Comprobante de {{ $proof->unit?->owner_name ?: 'residente' }}"
                                    style="max-width: 260px; max-height: 260px; border-radius: 8px; border: 1px solid #e2e8f0; object-fit: cover;"
                                >
                            </a>
                        @else
                            <iframe
                                src="{{ route('accept-payments.file', $proof) }}"
                                style="width: 100%; max-width: 420px; height: 320px; border: 1px solid #e2e8f0; border-radius: 8px;"
                            ></iframe>
                        @endif
                    </div>

                    @if ($canManage && $proof->status === PaymentProof::STATUS_PENDIENTE)
                        <form class="quote-decision-form" method="POST" action="{{ route('accept-payments.apply', $proof) }}">
                            @csrf
                            @method('PATCH')
                            <label class="field">
                                <span>Folio</span>
                                <input type="text" name="folio" maxlength="100" placeholder="Folio del pago" required>
                            </label>
                            <label class="field">
                                <span>Notas (opcional)</span>
                                <textarea name="admin_notes" rows="2" maxlength="2000" placeholder="Opcional"></textarea>
                            </label>
                            <button class="button button--success" type="submit">
                                Aplicar pago
                            </button>
                        </form>

                        <form id="payment-proof-reject-{{ $proof->id }}" class="quote-decision-form" method="POST" action="{{ route('accept-payments.reject', $proof) }}">
                            @csrf
                            @method('PATCH')
                            <label class="field">
                                <span>Motivo del rechazo</span>
                                <textarea name="admin_notes" rows="2" maxlength="2000" placeholder="Por qué se rechaza este comprobante" required></textarea>
                            </label>
                            <button
                                class="button button--danger"
                                type="button"
                                data-confirm-submit="payment-proof-reject-{{ $proof->id }}"
                                data-confirm-title="¿Rechazar este comprobante?"
                                data-confirm-text="El residente verá el motivo en la app."
                                data-confirm-button-text="Sí, rechazar"
                            >Rechazar comprobante</button>
                        </form>
                    @endif

                    @if ($canManage && $proof->status === PaymentProof::STATUS_APLICADO)
                        <form id="payment-proof-unapply-{{ $proof->id }}" class="inline-form" method="POST" action="{{ route('accept-payments.unapply', $proof) }}">
                            @csrf
                            @method('PATCH')
                        </form>
                        <button
                            class="button button--danger"
                            type="button"
                            data-confirm-submit="payment-proof-unapply-{{ $proof->id }}"
                            data-confirm-title="¿Desaplicar este comprobante?"
                            data-confirm-text="Pasará a pendiente y tendrás que revertir el abono correspondiente en Finanzas."
                            data-confirm-button-text="Sí, desaplicar"
                        >Desaplicar pago</button>
                    @endif
                </article>
            @endforeach
        </section>
    @endif
</section>
