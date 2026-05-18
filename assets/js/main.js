/**
 * onDOMLoaded routines
 */
document.addEventListener('DOMContentLoaded', () => {
    const attribute = (typeof wcbvData !== 'undefined' && wcbvData.attribute)
        ? wcbvData.attribute
        : '';

    if (!attribute) return;

    const selector = document.getElementById('pa_' + attribute);

    if (selector) {
        let wcbvCookie = document.cookie;
        wcbvCookie = wcbvCookie.replace(/(?:(?:^|.*;\s*)wcbv\s*=\s*([^;]*).*$)|^.*$/, '$1');

        if (wcbvCookie) {
            selector.value = wcbvCookie;
        }
    }
});
