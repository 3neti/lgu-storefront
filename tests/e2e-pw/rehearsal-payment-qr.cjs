async function waitForPaymentQr(page, { reveal = false } = {}) {
    await page.waitForFunction(reveal => {
        // Vue replaces the server-rendered markup when Bagisto mounts.
        const image = document.querySelector('#app[data-v-app] img[alt="QR Ph payment instructions"]');
        if (!image?.complete || image.naturalWidth === 0) return false;
        const bounds = image.getBoundingClientRect();
        if (!bounds.width || !bounds.height) return false;
        if (!reveal) return true;
        if (bounds.top >= 0 && bounds.bottom <= window.innerHeight) return true;
        image.scrollIntoView({ block: 'center', behavior: 'instant' });
        return false;
    }, reveal);
}

module.exports = waitForPaymentQr;
