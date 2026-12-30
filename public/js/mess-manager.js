// Minimal progressive enhancements for Mess-Manager (zero dependencies)
document.addEventListener('DOMContentLoaded', function () {
    // Allow explicit confirmation only after HTML5 form validation succeeds (used by F12 reversal)
    document.querySelectorAll('form[data-mm-confirm]').forEach(function (form) {
        form.addEventListener('submit', function (event) {
            if (!form.checkValidity()) {
                return;
            }
            var message = form.getAttribute('data-mm-confirm');
            if (message && !window.confirm(message)) {
                event.preventDefault();
            }
        });
    });
});
