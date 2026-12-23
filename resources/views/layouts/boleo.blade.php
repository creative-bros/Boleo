<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title ?? 'Boleo' }}</title>
    @php
        $assetUrl = static function (string $path): string {
            $fullPath = public_path($path);

            if (! file_exists($fullPath)) {
                return asset($path);
            }

            return asset($path).'?v='.filemtime($fullPath);
        };
    @endphp
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="{{ $assetUrl('css/boleo.css') }}">
    <link rel="stylesheet" href="{{ $assetUrl('css/boleo-refined.css') }}">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
</head>
<body class="{{ $bodyClass ?? '' }}">
    @yield('content')

    <script>
        document.addEventListener('DOMContentLoaded', () => {
            const syncBulkFormSelection = (button, form) => {
                const groupName = button.dataset.bulkActionButton;
                const fieldName = button.dataset.bulkSelectionField;

                if (!groupName || !fieldName) {
                    return;
                }

                form.querySelectorAll('[data-synced-bulk-input]').forEach((input) => input.remove());

                document.querySelectorAll(`[data-select-group="${groupName}"]`).forEach((checkbox) => {
                    if (!checkbox.checked || checkbox.disabled) {
                        return;
                    }

                    const input = document.createElement('input');
                    input.type = 'hidden';
                    input.name = `${fieldName}[]`;
                    input.value = checkbox.value;
                    input.setAttribute('data-synced-bulk-input', 'true');
                    form.appendChild(input);
                });
            };

            document.querySelectorAll('[data-confirm-submit]').forEach((button) => {
                button.addEventListener('click', (event) => {
                    event.preventDefault();

                    const form = document.getElementById(button.getAttribute('data-confirm-submit'));

                    if (!form) {
                        return;
                    }

                    if (!form.reportValidity()) {
                        return;
                    }

                    syncBulkFormSelection(button, form);

                    Swal.fire({
                        title: button.dataset.confirmTitle || '¿Estás seguro?',
                        text: button.dataset.confirmText || 'No podrás revertir esta acción.',
                        icon: 'warning',
                        showCancelButton: true,
                        confirmButtonColor: '#1f5c4f',
                        cancelButtonColor: '#d33',
                        confirmButtonText: button.dataset.confirmButtonText || 'Sí, continuar',
                        cancelButtonText: 'Cancelar',
                    }).then((result) => {
                        if (result.isConfirmed) {
                            form.submit();
                        }
                    });
                });
            });

            const bulkSelectionOrder = {};
            const currencyFormatter = new Intl.NumberFormat('es-MX', {
                style: 'currency',
                currency: 'MXN',
            });

            document.querySelectorAll('[data-condominium-receipt-form]').forEach((form) => {
                const section = form.closest('#recibos-condominio');
                const openButton = section?.querySelector('[data-condominium-receipt-open]');
                const closeButton = form.querySelector('[data-condominium-receipt-close]');
                const deleteForm = section?.querySelector('[data-condominium-receipt-delete-form]');
                const modeSelect = form.querySelector('[data-condominium-receipt-mode]');
                const singleFields = Array.from(form.querySelectorAll('[data-condominium-receipt-single]'));
                const rangeFields = Array.from(form.querySelectorAll('[data-condominium-receipt-range]'));
                const syncPeriodMode = () => {
                    const mode = modeSelect?.value || 'single';

                    singleFields.forEach((field) => {
                        const disabled = mode !== 'single';
                        field.classList.toggle('is-collapsed', disabled);
                        field.querySelectorAll('input, select, textarea').forEach((input) => {
                            input.disabled = disabled;
                        });
                    });

                    rangeFields.forEach((field) => {
                        const disabled = mode !== 'range';
                        field.classList.toggle('is-collapsed', disabled);
                        field.querySelectorAll('input, select, textarea').forEach((input) => {
                            input.disabled = disabled;
                        });
                    });
                };

                openButton?.addEventListener('click', () => {
                    form.hidden = false;
                    if (deleteForm) {
                        deleteForm.hidden = true;
                    }
                    syncPeriodMode();
                    form.querySelector('select, input')?.focus();
                });

                modeSelect?.addEventListener('change', syncPeriodMode);
                syncPeriodMode();

                closeButton?.addEventListener('click', () => {
                    form.hidden = true;
                });
            });

            document.querySelectorAll('[data-condominium-receipt-delete-form]').forEach((form) => {
                const section = form.closest('#recibos-condominio');
                const openButton = section?.querySelector('[data-condominium-receipt-delete-open]');
                const closeButton = form.querySelector('[data-condominium-receipt-delete-close]');
                const createForm = section?.querySelector('[data-condominium-receipt-form]');
                const modeSelect = form.querySelector('[data-condominium-receipt-delete-mode]');
                const singleFields = Array.from(form.querySelectorAll('[data-condominium-receipt-delete-single]'));
                const rangeFields = Array.from(form.querySelectorAll('[data-condominium-receipt-delete-range]'));
                const syncDeleteMode = () => {
                    const mode = modeSelect?.value || 'single';

                    singleFields.forEach((field) => {
                        const disabled = mode !== 'single';
                        field.classList.toggle('is-collapsed', disabled);
                        field.querySelectorAll('input, select, textarea').forEach((input) => {
                            input.disabled = disabled;
                        });
                    });

                    rangeFields.forEach((field) => {
                        const disabled = mode !== 'range';
                        field.classList.toggle('is-collapsed', disabled);
                        field.querySelectorAll('input, select, textarea').forEach((input) => {
                            input.disabled = disabled;
                        });
                    });
                };

                openButton?.addEventListener('click', () => {
                    form.hidden = false;
                    if (createForm) {
                        createForm.hidden = true;
                    }
                    syncDeleteMode();
                    form.querySelector('select, input')?.focus();
                });

                closeButton?.addEventListener('click', () => {
                    form.hidden = true;
                });

                modeSelect?.addEventListener('change', syncDeleteMode);
                syncDeleteMode();
            });

            document.querySelectorAll('[data-condominium-extra-form]').forEach((form) => {
                const section = form.closest('#recibos-extraordinarios-condominio');
                const openButton = section?.querySelector('[data-condominium-extra-open]');
                const closeButton = form.querySelector('[data-condominium-extra-close]');
                const deleteForm = section?.querySelector('[data-condominium-extra-delete-form]');

                openButton?.addEventListener('click', () => {
                    form.hidden = false;
                    if (deleteForm) {
                        deleteForm.hidden = true;
                    }
                    form.querySelector('select, input')?.focus();
                });

                closeButton?.addEventListener('click', () => {
                    form.hidden = true;
                });
            });

            document.querySelectorAll('[data-condominium-extra-delete-form]').forEach((form) => {
                const section = form.closest('#recibos-extraordinarios-condominio');
                const openButton = section?.querySelector('[data-condominium-extra-delete-open]');
                const closeButton = form.querySelector('[data-condominium-extra-delete-close]');
                const createForm = section?.querySelector('[data-condominium-extra-form]');

                openButton?.addEventListener('click', () => {
                    form.hidden = false;
                    if (createForm) {
                        createForm.hidden = true;
                    }
                    form.querySelector('select, input')?.focus();
                });

                closeButton?.addEventListener('click', () => {
                    form.hidden = true;
                });
            });

            const unitSelectionUnitsCache = {};
            const unitSelectionUnitsUrlTemplate = '{{ route('billing.receipts.condominium.units', ['profile' => '__ID__']) }}';

            document.querySelectorAll('[data-unit-selection-field]').forEach((field) => {
                const form = field.closest('form');
                const condoSelect = form?.querySelector('[data-unit-selection-condo]');
                const modeSelect = field.querySelector('[data-unit-selection-mode]');
                const list = field.querySelector('[data-unit-selection-list]');
                const items = field.querySelector('[data-unit-selection-items]');
                const search = field.querySelector('[data-unit-selection-search]');
                const selectAll = field.querySelector('[data-unit-selection-all]');
                const selectAllLabel = field.querySelector('[data-unit-selection-all-label]');
                const clear = field.querySelector('[data-unit-selection-clear]');
                const count = field.querySelector('[data-unit-selection-count]');
                const results = field.querySelector('[data-unit-selection-results]');
                const restoredIds = new Set(@json(array_map('strval', (array) old('unit_ids', []))));
                const normalize = (value) => value.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLocaleLowerCase('es');
                let requestToken = 0;
                let loadedCondoId = null;
                let rows = [];
                const empty = document.createElement('p');
                empty.className = 'unit-checklist__empty';

                const syncSelection = () => {
                    const visible = rows.filter((row) => !row.label.hidden);
                    const selected = rows.filter((row) => row.checkbox.checked).length;
                    const selectedVisible = visible.filter((row) => row.checkbox.checked).length;
                    count.textContent = `${selected} de ${rows.length} seleccionados`;
                    clear.disabled = selected === 0;
                    selectAll.disabled = visible.length === 0;
                    selectAll.checked = visible.length > 0 && selectedVisible === visible.length;
                    selectAll.indeterminate = selectedVisible > 0 && selectedVisible < visible.length;
                    rows.forEach((row) => {
                        row.checkbox.disabled = modeSelect.value !== 'select';
                    });
                };

                const filterUnits = () => {
                    const query = normalize(search.value.trim());
                    rows.forEach((row) => {
                        row.label.hidden = !row.searchText.includes(query);
                    });
                    const visible = rows.filter((row) => !row.label.hidden).length;
                    empty.textContent = rows.length ? 'No hay departamentos que coincidan con tu búsqueda.' : 'Este condominio no tiene departamentos registrados.';
                    empty.hidden = visible > 0;
                    results.textContent = `${visible} departamento${visible === 1 ? '' : 's'} disponible${visible === 1 ? '' : 's'}${query ? ' en esta búsqueda' : ''}`;
                    selectAllLabel.textContent = query ? 'Seleccionar resultados' : 'Seleccionar todos';
                    syncSelection();
                };

                const showMessage = (message, loading = false) => {
                    rows = [];
                    items.replaceChildren(empty);
                    empty.hidden = false;
                    empty.textContent = message;
                    search.disabled = true;
                    items.setAttribute('aria-busy', String(loading));
                    results.textContent = message;
                    syncSelection();
                };

                const renderUnits = (units, restore = false) => {
                    items.replaceChildren();
                    const fragment = document.createDocumentFragment();
                    rows = units.map((unit) => {
                        const label = document.createElement('label');
                        label.className = 'unit-checklist__item';
                        const checkbox = document.createElement('input');
                        checkbox.type = 'checkbox';
                        checkbox.name = 'unit_ids[]';
                        checkbox.value = unit.id;
                        checkbox.checked = restore && restoredIds.has(String(unit.id));
                        const text = document.createElement('span');
                        text.className = 'unit-checklist__identity';
                        const [number, ...owner] = unit.label.split(' · ');
                        const title = document.createElement('strong');
                        title.textContent = number;
                        const resident = document.createElement('span');
                        resident.textContent = owner.join(' · ') || 'Sin residente registrado';
                        text.append(title, resident);
                        label.append(checkbox, text);
                        fragment.appendChild(label);
                        checkbox.addEventListener('change', syncSelection);
                        return { label, checkbox, searchText: normalize(unit.label) };
                    });
                    fragment.appendChild(empty);
                    items.appendChild(fragment);
                    items.setAttribute('aria-busy', 'false');
                    search.disabled = units.length === 0;
                    filterUnits();
                };

                const loadUnits = () => {
                    const condoId = condoSelect?.value ?? '';
                    const token = ++requestToken;
                    const restore = loadedCondoId === null;
                    loadedCondoId = condoId;
                    search.value = '';

                    if (!condoId) {
                        showMessage('Elige un condominio para ver sus departamentos.');
                        return;
                    }

                    if (unitSelectionUnitsCache[condoId]) {
                        renderUnits(unitSelectionUnitsCache[condoId], restore);
                        return;
                    }

                    showMessage('Cargando departamentos…', true);
                    fetch(unitSelectionUnitsUrlTemplate.replace('__ID__', condoId), {
                        headers: { Accept: 'application/json' },
                    })
                        .then((response) => (response.ok ? response.json() : Promise.reject()))
                        .then((data) => {
                            if (token !== requestToken) return;
                            unitSelectionUnitsCache[condoId] = data.units || [];
                            renderUnits(unitSelectionUnitsCache[condoId], restore);
                        })
                        .catch(() => {
                            if (token !== requestToken) return;
                            loadedCondoId = null;
                            showMessage('No se pudieron cargar los departamentos. Vuelve a seleccionar el condominio para reintentar.');
                        });
                };

                const syncMode = () => {
                    const isSelect = modeSelect?.value === 'select';
                    list.hidden = !isSelect;
                    syncSelection();
                    if (isSelect && loadedCondoId !== (condoSelect?.value ?? '')) loadUnits();
                };

                search.addEventListener('input', filterUnits);
                selectAll.addEventListener('change', () => {
                    rows.filter((row) => !row.label.hidden).forEach((row) => {
                        row.checkbox.checked = selectAll.checked;
                    });
                    syncSelection();
                });
                clear.addEventListener('click', () => {
                    rows.forEach((row) => { row.checkbox.checked = false; });
                    syncSelection();
                });
                condoSelect?.addEventListener('change', () => {
                    if (modeSelect?.value === 'select') {
                        loadUnits();
                    } else {
                        ++requestToken;
                        loadedCondoId = null;
                        showMessage('Elige un condominio para ver sus departamentos.');
                    }
                });
                modeSelect?.addEventListener('change', syncMode);
                syncMode();
            });

            const syncBulkAction = (groupName, checkboxes) => {
                const buttons = Array.from(document.querySelectorAll(`[data-bulk-action-button="${groupName}"]`));

                if (buttons.length === 0) {
                    return;
                }

                const selected = checkboxes.filter((checkbox) => checkbox.checked && !checkbox.disabled);
                const selectedValues = new Set(selected.map((checkbox) => checkbox.value));
                bulkSelectionOrder[groupName] = (bulkSelectionOrder[groupName] || []).filter((value) => selectedValues.has(value));

                selected.forEach((checkbox) => {
                    if (!bulkSelectionOrder[groupName].includes(checkbox.value)) {
                        bulkSelectionOrder[groupName].push(checkbox.value);
                    }
                });

                const lastValue = bulkSelectionOrder[groupName][bulkSelectionOrder[groupName].length - 1];
                const lastCheckbox = selected.find((checkbox) => checkbox.value === lastValue) || selected[selected.length - 1];
                const slot = lastCheckbox?.closest('tr')?.querySelector(`[data-bulk-action-slot="${groupName}"]`);

                buttons.forEach((button) => {
                    const actionType = button.dataset.bulkActionType || 'apply';
                    const amountDatasetKey = actionType === 'unapply' ? 'selectUnapplyAmount' : 'selectApplyAmount';
                    const total = selected.reduce((sum, checkbox) => sum + Number(checkbox.dataset[amountDatasetKey] || 0), 0);

                    if (!slot || total <= 0) {
                        button.hidden = true;
                        return;
                    }

                    const totalLabel = button.querySelector('[data-bulk-action-total]');

                    if (totalLabel) {
                        totalLabel.textContent = currencyFormatter.format(total);
                    }

                    slot.appendChild(button);
                    button.hidden = false;
                });
            };

            document.querySelectorAll('[data-select-all]').forEach((toggle) => {
                const groupName = toggle.getAttribute('data-select-all');
                const checkboxes = Array.from(document.querySelectorAll(`[data-select-group="${groupName}"]`));
                const syncToggleState = () => {
                    const selectable = checkboxes.filter((checkbox) => !checkbox.disabled);
                    const selected = selectable.filter((checkbox) => checkbox.checked);

                    toggle.checked = selectable.length > 0 && selected.length === selectable.length;
                    toggle.indeterminate = selected.length > 0 && selected.length < selectable.length;
                    toggle.disabled = selectable.length === 0;
                    syncBulkAction(groupName, checkboxes);
                };

                toggle.addEventListener('change', () => {
                    bulkSelectionOrder[groupName] = [];

                    checkboxes.forEach((checkbox) => {
                        if (!checkbox.disabled) {
                            checkbox.checked = toggle.checked;

                            if (toggle.checked) {
                                bulkSelectionOrder[groupName].push(checkbox.value);
                            }
                        }
                    });

                    syncToggleState();
                });

                checkboxes.forEach((checkbox) => checkbox.addEventListener('change', () => {
                    bulkSelectionOrder[groupName] = (bulkSelectionOrder[groupName] || []).filter((value) => value !== checkbox.value);

                    if (checkbox.checked) {
                        bulkSelectionOrder[groupName].push(checkbox.value);
                    }

                    syncToggleState();
                }));
                document.querySelector(`[data-select-pending="${groupName}"]`)?.addEventListener('click', () => {
                    bulkSelectionOrder[groupName] = [];
                    checkboxes.forEach((checkbox) => {
                        checkbox.checked = !checkbox.disabled && Number(checkbox.dataset.selectApplyAmount) > 0;
                        if (checkbox.checked) bulkSelectionOrder[groupName].push(checkbox.value);
                    });
                    syncToggleState();
                });
                syncToggleState();
            });

            const logoutForm = document.querySelector('[data-logout-form]');

            if (logoutForm) {
                const INACTIVITY_LIMIT_MS = 15 * 60 * 1000;
                const WARNING_BEFORE_MS = 60 * 1000;
                let warningTimer = null;
                let warningOpen = false;

                const doLogout = () => {
                    logoutForm.submit();
                };

                const showInactivityWarning = () => {
                    warningOpen = true;
                    Swal.fire({
                        title: 'Tu sesión está por cerrar',
                        text: 'Por inactividad, tu sesión se cerrará en 1 minuto.',
                        icon: 'warning',
                        confirmButtonText: 'Seguir conectado',
                        confirmButtonColor: '#1f5c4f',
                        showCancelButton: false,
                        allowOutsideClick: false,
                        allowEscapeKey: false,
                        timer: WARNING_BEFORE_MS,
                        timerProgressBar: true,
                    }).then((result) => {
                        warningOpen = false;

                        if (result.isConfirmed) {
                            scheduleInactivityWarning();
                        } else {
                            doLogout();
                        }
                    });
                };

                const scheduleInactivityWarning = () => {
                    clearTimeout(warningTimer);
                    warningTimer = setTimeout(showInactivityWarning, INACTIVITY_LIMIT_MS - WARNING_BEFORE_MS);
                };

                ['mousemove', 'mousedown', 'keydown', 'scroll', 'touchstart'].forEach((eventName) => {
                    document.addEventListener(eventName, () => {
                        if (!warningOpen) {
                            scheduleInactivityWarning();
                        }
                    }, { passive: true });
                });

                scheduleInactivityWarning();
            }
        });
    </script>
</body>
</html>
