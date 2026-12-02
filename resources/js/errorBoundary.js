// Last-resort client error boundary. Framework-level errors are handled by
// Alpine components; this module prevents a blank page when an unexpected
// runtime error escapes them. It never displays exception internals or error
// text that could contain business data.

const SAFE_MESSAGE = 'Something went wrong. Please refresh the page or contact your administrator.';

function showFallback() {
    if (document.querySelector('[data-error-boundary]')) {
        return;
    }

    const banner = document.createElement('div');
    banner.setAttribute('data-error-boundary', '1');
    banner.setAttribute('role', 'alert');
    banner.textContent = SAFE_MESSAGE;
    banner.style.cssText = 'position:fixed;top:0;left:0;right:0;z-index:10000;background:#7f1d1d;color:#fff;padding:12px 16px;font-size:14px';
    document.body.appendChild(banner);
}

export function installErrorBoundary() {
    window.addEventListener('error', () => showFallback());
    window.addEventListener('unhandledrejection', () => showFallback());
}
