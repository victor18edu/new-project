{{-- Reidrata o overlay antes da primeira pintura quando a navegação anterior ainda está pendente. --}}
<script>
    (() => {
        const key = 'app:loading-navigation';
        const showDelay = 400;

        try {
            const startedAt = Number(sessionStorage.getItem(key) || 0);
            const elapsed = Date.now() - startedAt;

            if (startedAt && elapsed < 15000 && elapsed >= showDelay) {
                document.documentElement.classList.add('app-is-loading');
            } else {
                sessionStorage.removeItem(key);
            }
        } catch (error) {
            // sessionStorage pode estar indisponível; o overlay segue os eventos da página normalmente.
        }
    })();
</script>
