// Hearth & Co. storefront: talks to sCommerce's JSON routes (/scommerce/*), no framework.
(() => {
    const token = document.querySelector('meta[name="csrf-token"]')?.content || '';
    const toastEl = document.querySelector('[data-toast]');

    const toast = (text) => {
        if (!toastEl) return;
        toastEl.textContent = text;
        toastEl.hidden = false;
        clearTimeout(toast.timer);
        toast.timer = setTimeout(() => { toastEl.hidden = true; }, 3500);
    };

    const post = async (url, data) => {
        const response = await fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': token },
            body: JSON.stringify(data),
        });
        let body = {};
        try { body = await response.json(); } catch (e) { body = { success: false, message: `HTTP ${response.status}` }; }
        return { status: response.status, body };
    };

    const updateCount = (miniCart) => {
        const count = (miniCart?.items || []).reduce((n, item) => n + Number(item.quantity || 0), 0);
        document.querySelectorAll('[data-cart-count]').forEach((el) => { el.textContent = String(count); });
    };

    // Nested form names (user[address][city]) into an object, as sCommerce's validation expects.
    const formObject = (form) => {
        const out = {};
        for (const [name, value] of new FormData(form).entries()) {
            const keys = name.replace(/\]/g, '').split('[');
            let node = out;
            keys.forEach((key, i) => {
                if (i === keys.length - 1) node[key] = value;
                else node = node[key] = node[key] || {};
            });
        }
        return out;
    };

    const firstMessage = (body) => {
        if (body.messages) return Object.values(body.messages).flat().join(' ');
        return body.message || 'Something went wrong.';
    };

    // Product page: add to cart (towel colour = optionId).
    document.querySelectorAll('[data-add]').forEach((form) => {
        form.addEventListener('submit', async (event) => {
            event.preventDefault();
            const data = Object.fromEntries(new FormData(form).entries());
            const { body } = await post('/scommerce/add-to-cart', { ...data, trigger: 'buy' });
            if (body.success) updateCount(body.miniCart);
            toast(body.success ? 'Added to your cart.' : firstMessage(body));
        });
    });

    document.querySelectorAll('[data-thumb]').forEach((button) => {
        button.addEventListener('click', () => {
            const main = document.querySelector('[data-main-image]');
            if (main) main.src = button.dataset.thumb;
        });
    });

    // Cart page: quantity and removal reload the page so totals come from the server.
    document.querySelectorAll('[data-qty]').forEach((input) => {
        input.addEventListener('change', async () => {
            await post('/scommerce/add-to-cart', {
                productId: input.dataset.productId, optionId: input.dataset.optionId,
                quantity: input.value, trigger: 'quantity',
            });
            location.reload();
        });
    });
    // One line only (one towel colour): the stand's route, as sCommerce's remove-from-cart drops every colour.
    document.querySelectorAll('[data-remove]').forEach((button) => {
        button.addEventListener('click', async () => {
            await post('/shop/cart/remove-line', { product: button.dataset.remove, option: button.dataset.optionId || 0 });
            location.reload();
        });
    });

    // Checkout: store the form in the checkout session, then place the order. The order is saved
    // before the payment starts, so a refused payment still lands on the thank-you page with it.
    const checkout = document.querySelector('[data-checkout]');
    if (checkout) {
        const error = checkout.querySelector('[data-error]');
        checkout.addEventListener('submit', async (event) => {
            event.preventDefault();
            error.hidden = true;
            const button = checkout.querySelector('button[type="submit"]');
            button.disabled = true;
            try {
                const data = formObject(checkout);
                // The courier delivers to the customer's address: street and city in sCommerce's courier
                // fields, zip and country flat (the courier has no field for them).
                if (data.delivery && data.delivery.method === 'courier' && data.user && data.user.address) {
                    const a = data.user.address;
                    Object.assign(data.delivery, { courier: { street: a.street || '', city: a.city || '' }, zip: a.zip || '', country: a.country || '' });
                }
                const saved = await post('/scommerce/set-order-data', data);
                if (!saved.body.success) throw new Error(firstMessage(saved.body));
                const placed = await post('/scommerce/process-order', {});
                if (placed.body.redirectTo) { location.href = placed.body.redirectTo; return; }
                if (placed.body.order) { location.href = checkout.dataset.thanks; return; }
                throw new Error(firstMessage(placed.body));
            } catch (e) {
                error.textContent = e.message;
                error.hidden = false;
                button.disabled = false;
            }
        });
    }

    // Pay page: pay what is still due with another method (sCommerce computes the amount).
    const pay = document.querySelector('[data-pay]');
    if (pay) {
        const error = document.querySelector('[data-error]');
        pay.querySelectorAll('[data-pay-method]').forEach((button) => {
            button.addEventListener('click', async () => {
                error.hidden = true;
                const { body } = await post(`/scommerce/pay-order/${encodeURIComponent(button.dataset.payMethod)}`, { order: pay.dataset.order });
                if (body.redirectTo) { location.href = body.redirectTo; return; }
                if (body.success) { location.href = pay.dataset.thanks; return; }
                error.textContent = firstMessage(body) + (body.error_code ? ` (${body.error_code})` : '');
                error.hidden = false;
            });
        });
    }
})();
