(() => {
    const config = window.publicPaymentConfig, $ = selector => document.querySelector(selector);
    const form = $('#public-payment-form'), message = $('#message'), amount = $('#amount'), pay = $('#pay-button');
    const storageKey = (config.admin ? 'landpay-admin-general-payment' : 'mohavedeals-public-payment') + (config.reservation ? ':' + config.reservation.property_id + ':' + config.reservation.purchase_option : '');
    let token = config.token, card, cardLoading, quote, busy = false, submitted = false;
    const money = cents => (cents / 100).toFixed(2);
    const tell = text => {
        const actions = submitted ? $('#payment-result .actions') : pay?.closest('.actions');
        if (actions) actions.after(message);
        message.textContent = text; message.hidden = !text;
        if (text) message.scrollIntoView({block:'nearest'});
    };
    const remember = value => { try { value ? sessionStorage.setItem(storageKey, value) : sessionStorage.removeItem(storageKey); } catch {} };
    const api = async (path, data) => {
        const controller = new AbortController(), timer = setTimeout(() => controller.abort(), 45000);
        try {
            const response = await fetch((config.basePath || '/pay/') + path, { method: 'POST', credentials: config.admin ? 'same-origin' : 'omit',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', ...(config.admin ? {'X-CSRF-TOKEN':config.csrf} : {}) },
                body: JSON.stringify(data), signal: controller.signal });
            const body = await response.json();
            if (!response.ok) {
                const error = new Error(Object.values(body.errors || {}).flat()[0] || body.message || 'Please try again.');
                error.rejected = response.status >= 400 && response.status < 500;
                throw error;
            }
            return body;
        } finally { clearTimeout(timer); }
    };
    function summary(element, data) {
        element.replaceChildren();
        for (const [label, cents] of [['Payment amount',data.base],['Processing fee',data.fee],['Total',data.total]]) {
            const row = document.createElement('div'), name = document.createElement('span'), value = document.createElement('strong');
            name.textContent = label; value.textContent = '$' + money(cents); row.append(name,value); element.append(row);
        }
    }
    function result(data) {
        if (data.status === 'new') return;
        submitted = true;
        if (form) form.hidden = true;
        $('#payment-result').hidden = false;
        $('#result-heading').textContent = data.status === 'refund_pending' ? 'Refund in progress' : data.status === 'refund_failed' ? 'Refund needs attention' : data.status === 'refunded' ? 'Payment refunded' : data.status === 'canceled' ? 'Authorization canceled' : data.status === 'received' ? 'Payment received' : data.status === 'failed' ? 'Payment unsuccessful' : 'Checking your payment';
        $('#result-message').textContent = data.message;
        $('#reference').textContent = 'Reference: ' + data.reference;
        summary($('#result-summary'),data);
        $('#new-payment').hidden = false;
        $('#check-status').hidden = ['received','failed','refund_pending','refund_failed','refunded','canceled'].includes(data.status);
        tell('');
        $('#result-message').scrollIntoView({block:'nearest'});
    }
    async function check() {
        const button = $('#check-status');
        button.disabled = true;
        try { result(await api('status',{token})); }
        catch { tell("We couldn't check your payment. Please check your card charges before trying again."); }
        finally { button.disabled = false; }
    }
    $('#check-status').addEventListener('click',check);
    $('#new-payment').addEventListener('click',() => { remember(null); location.assign((config.basePath || '/pay/') + (config.reservation ? '?' + new URLSearchParams(config.reservation) : '')); });
    function reset() {
        if (submitted) return;
        quote = null;
        if (pay) {
            pay.textContent = 'Review payment';
            $('#review').hidden = true; $('#change-payment').hidden = true; $('#card-container').hidden = false;
            form.querySelectorAll('input,textarea').forEach(input => input.readOnly = input.hasAttribute('data-reservation-locked'));
            card?.recalculateSize();
        }
    }
    async function loadCard() {
        if (card) { card.recalculateSize(); return; }
        if (cardLoading) return cardLoading;
        cardLoading = (async () => {
            try {
                const payments = window.Square.payments(config.square.application_id,config.square.location_id);
                card = await payments.card(); await card.attach('#card-container');
            } catch {
                card = null; tell("We couldn't load secure card entry. Refresh the page and try again.");
            } finally { cardLoading = null; }
        })();
        return cardLoading;
    }
    form?.addEventListener('submit',event => event.preventDefault());
    form?.querySelectorAll('[data-method]').forEach(tab => tab.addEventListener('click',async () => {
        if (busy) return;
        reset(); tell('');
        form.querySelectorAll('[data-method]').forEach(t => t.setAttribute('aria-selected',String(t === tab)));
        form.querySelectorAll('[data-panel]').forEach(p => p.hidden = p.dataset.panel !== tab.dataset.method);
        if (tab.dataset.method === 'card') await loadCard();
    }));
    form?.querySelectorAll('[data-method]').forEach(tab => tab.addEventListener('keydown',event => {
        const tabs = [...form.querySelectorAll('[data-method]')], index = tabs.indexOf(tab);
        if (!['ArrowLeft','ArrowRight','Home','End'].includes(event.key)) return;
        event.preventDefault();
        const next = event.key === 'Home' ? tabs[0] : event.key === 'End' ? tabs.at(-1) : tabs[(index + (event.key === 'ArrowRight' ? 1 : -1) + tabs.length) % tabs.length];
        next.focus(); next.click();
    }));
    amount?.addEventListener('input',() => {
        reset();
        document.querySelectorAll('[data-amount]').forEach(el => el.textContent = money(Math.round((Number(amount.value) || 0) * 100)));
    });
    $('#waive-processing-fee')?.addEventListener('change',reset);
    $('#change-payment')?.addEventListener('click',reset);
    document.querySelectorAll('[data-copy]').forEach(button => {
        let resetTimer;
        const feedback = button.nextElementSibling;
        button.addEventListener('click',async () => {
            clearTimeout(resetTimer);
            button.disabled = true;
            feedback.textContent = '';
            try {
                await navigator.clipboard.writeText(button.dataset.copy);
                button.textContent = '\u2713 Copied';
                feedback.textContent = 'Copied to clipboard.';
                resetTimer = setTimeout(() => { button.textContent = 'Copy'; feedback.textContent = ''; },2000);
            } catch {
                button.textContent = 'Copy';
                feedback.textContent = 'Please select and copy the recipient above.';
            } finally { button.disabled = false; }
        });
    });
    pay?.addEventListener('click',async () => {
        if (busy || submitted) return;
        if (!card) { tell('Secure card entry is still loading. Please try again in a moment.'); return; }
        if (!/^\d+(\.\d{1,2})?$/.test(amount.value) || Number(amount.value) <= 0) { tell('Enter a payment amount greater than $0.00.'); amount.focus(); return; }
        for (const selector of ['#payer-name','#payer-email','#purpose']) {
            const input = $(selector);
            if (!input.value.trim() || !input.checkValidity()) { tell('Please enter your name, email, and payment purpose.'); input.focus(); return; }
        }
        busy = true; pay.disabled = true; if ($('#waive-processing-fee')) $('#waive-processing-fee').disabled = true; tell('');
        let charging = false;
        try {
            if (!quote) {
                const details = await card.tokenize();
                if (details.status !== 'OK') { tell(details.errors?.[0]?.message || 'Check your card details.'); return; }
                const type = details.details?.card?.cardType || 'UNKNOWN';
                quote = await api('quote',{token, amount:amount.value, payer_name:$('#payer-name').value, payer_email:$('#payer-email').value,
                    purpose:$('#purpose').value, website:$('#website').value, card_type:type, waive_processing_fee:!!$('#waive-processing-fee')?.checked});
                quote.cardType = type;
                summary($('#review'),quote); $('#review').hidden = false; $('#change-payment').hidden = false; $('#card-container').hidden = true;
                form.querySelectorAll('input,textarea').forEach(input => input.readOnly = true);
                pay.textContent = 'Pay $' + money(quote.total);
                return;
            }
            const source = await card.tokenize({ amount:money(quote.total), currencyCode:'USD', intent:'CHARGE',
                billingContact:{givenName:$('#payer-name').value,email:$('#payer-email').value}, customerInitiated:!config.admin, sellerKeyedIn:!!config.admin });
            if (source.status !== 'OK') { tell(source.errors?.[0]?.message || 'Check your card details.'); reset(); return; }
            if ((source.details?.card?.cardType || 'UNKNOWN') !== quote.cardType) { reset(); tell('Please review your card and payment total again.'); return; }
            remember(token); charging = true;
            result(await api('charge',{token,quote:quote.quote,source_id:source.token}));
        } catch (error) {
            if (charging && !error.rejected) {
                submitted = true; if (form) form.hidden = true;
                $('#payment-result').hidden = false;
                $('#new-payment').hidden = false;
                $('#result-message').textContent = "We couldn't confirm your payment. Your card may have been charged - please check your card charges before trying again.";
                $('#result-message').scrollIntoView({block:'nearest'});
            } else {
                tell(error.rejected ? error.message : "We couldn't connect to prepare your card payment. Nothing was submitted yet - please try again.");
                reset();
            }
        } finally { busy = false; pay.disabled = submitted; if ($('#waive-processing-fee')) $('#waive-processing-fee').disabled = submitted; }
    });
    // Retain the same checkout identity across reloads; checking status never charges a card.
    (async () => {
        let saved;
        try { saved = sessionStorage.getItem(storageKey); } catch {}
        if (saved) {
            token = saved;
            if (form) form.hidden = true;
            try {
                const data = await api('status',{token});
                if (data.status === 'new') { if (form) form.hidden = false; }
                else result(data);
            } catch {
                submitted = true; $('#payment-result').hidden = false;
                $('#new-payment').hidden = false;
                $('#result-message').textContent = 'Please check your card charges before trying again. Contact MohaveDeals if you need help.';
                $('#result-message').scrollIntoView({block:'nearest'});
            }
        }
        if (!submitted) form?.querySelector('[data-method]')?.click();
    })();
    if (window.parent !== window) {
        const resize = () => window.parent.postMessage({type:'mohavedeals-payment-height',height:document.documentElement.scrollHeight},config.origin);
        new ResizeObserver(resize).observe(document.body); resize();
    }
})();
