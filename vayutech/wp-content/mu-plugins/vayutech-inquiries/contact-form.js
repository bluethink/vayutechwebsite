(() => {
    'use strict';
    const setup = () => {
        document.querySelectorAll('.hts-contacts form').forEach((form) => {
            if (form.dataset.vtsInquiry) return;
            form.dataset.vtsInquiry = 'true';
            const status = form.querySelector('.validate-message');
            const submit = form.querySelector('[type="submit"]');
            const name = form.querySelector('[name="name"]');
            const email = form.querySelector('[name="email"]');
            const message = form.querySelector('[name="message"]');
            if (!status || !submit || !name || !email || !message) return;
            status.setAttribute('role', 'status');
            status.setAttribute('aria-live', 'polite');
            name.maxLength = 200;
            email.maxLength = 254;
            message.maxLength = 10000;
            const trap = document.createElement('input');
            trap.type = 'text';
            trap.name = 'website';
            trap.tabIndex = -1;
            trap.autocomplete = 'off';
            trap.setAttribute('aria-hidden', 'true');
            trap.style.cssText = 'position:absolute;left:-10000px;width:1px;height:1px;overflow:hidden';
            form.append(trap);
            let requestId;
            let previousPayload;
            form.addEventListener('submit', async (event) => {
                event.preventDefault();
                event.stopImmediatePropagation();
                if (submit.disabled || !form.reportValidity()) return;
                const data = new FormData(form);
                const payload = JSON.stringify([name.value, email.value, message.value]);
                if (payload !== previousPayload) {
                    requestId = crypto.randomUUID ? crypto.randomUUID() : Date.now().toString(36) + Math.random().toString(36).slice(2) + Math.random().toString(36).slice(2);
                    previousPayload = payload;
                }
                data.set('action', 'vts_submit_inquiry');
                data.set('nonce', vtsInquiries.nonce);
                data.set('request_id', requestId);
                status.textContent = 'Sending your inquiry…';
                status.style.color = '#473e39';
                submit.disabled = true;
                form.setAttribute('aria-busy', 'true');
                try {
                    const response = await fetch(vtsInquiries.url, {method: 'POST', body: data, credentials: 'same-origin'});
                    const result = await response.json();
                    status.textContent = result.data?.message || 'Unable to submit. Please try again.';
                    status.style.color = result.success ? '#226b35' : '#a12818';
                    if (result.success) {
                        form.reset();
                        previousPayload = undefined;
                    }
                } catch {
                    status.textContent = 'Could not confirm submission. Please try again; your details are still here.';
                    status.style.color = '#a12818';
                } finally {
                    submit.disabled = false;
                    form.removeAttribute('aria-busy');
                }
            }, true);
        });
    };
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', setup);
    else setup();
})();
