<script>
    document.addEventListener('DOMContentLoaded', () => {
        document.querySelectorAll('[data-receipt-payment-form]').forEach(form => {
            const amount = form.querySelector('[data-payment-amount]');
            const type = form.querySelector('[data-payment-type]');
            const partialField = form.querySelector('[data-partial-amount-field]');
            const partial = partialField.querySelector('input');
            const button = form.querySelector('[data-payment-submit]');
            const dates = form.querySelectorAll('[data-payment-date]');
            const sync = () => {
                const isPartial = type.value === 'parcial';
                partialField.hidden = !isPartial;
                partial.disabled = !isPartial;
                partial.required = isPartial;
                amount.setCustomValidity(amount.value && Math.abs(Number(amount.value) - Number(amount.max)) >= 0.005
                    ? 'Captura el saldo pendiente exacto. Para abonar menos, selecciona Parcial.' : '');
                dates.forEach(input => {
                    const day = input.value ? new Date(input.value + 'T12:00:00').getDay() : -1;
                    input.setCustomValidity(day === 0 || day === 6 ? 'Selecciona un día hábil de lunes a viernes.' : '');
                });
                button.disabled = !form.checkValidity();
            };
            form.addEventListener('input', sync);
            form.addEventListener('change', sync);
            form.addEventListener('submit', event => {
                sync();
                if (!form.reportValidity()) event.preventDefault();
            });
            sync();
        });
    });
</script>
