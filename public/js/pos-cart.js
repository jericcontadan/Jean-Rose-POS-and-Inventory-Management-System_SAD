/*
 * POS cart without a page reload: "Add to order", "+", "−", "×" and "Yes, cancel order". Plain JavaScript, no packages.
 *
 * How it works:
 *  1. Every cart form has data-cart. When one is sent we stop the normal submit and send the same form with fetch,
 *     with the header "X-Requested-With: XMLHttpRequest".
 *  2. The server (PosController::run / cartJson) does the cart action and answers with JSON:
 *     the new Order Details panel (HTML), the new card of that product (its stock badge), the totals for the
 *     payment box, and a message. Prices and totals are always worked out on the server.
 *  3. We swap ONLY the panel and that one card. The page does not reload, so the scroll position and the
 *     search text stay. The message is shown as a small toast in a corner (it never pushes the grid down).
 *  4. Refused (422, for example "Only 3 Serum in stock.") or no connection: we change NOTHING on the page
 *     (the cart in the session was not changed either) and show the error as a toast.
 *  5. Requests are sent one after the other (a queue), so two quick taps never overwrite each other's cart.
 * Without JavaScript nothing here runs: the forms are sent normally and the page reloads as before.
 */
(function () {
    'use strict';

    const toastArea = document.getElementById('posToasts');
    let queue = Promise.resolve(); // the requests wait for each other here

    // ---------- 1. Catch the cart forms (also the ones swapped in later: listened on the page) ----------

    document.addEventListener('submit', function (event) {
        const form = event.target.closest('form[data-cart]');
        if (!form) {
            return;
        }

        event.preventDefault();
        const button = form.querySelector('button[type="submit"]');
        if (button) {
            button.disabled = true; // one tap = one request
        }

        queue = queue.then(function () { return send(form, button); });
    });

    // ---------- 2. Send one form ----------

    function send(form, button) {
        // Remember what had the focus and how far the order list was scrolled, to put them back after the swap.
        const focusLabel = document.activeElement ? document.activeElement.getAttribute('aria-label') : null;
        const oldLines = document.querySelector('#orderPanel .jr-order-lines');
        const linesScroll = oldLines ? oldLines.scrollTop : 0;

        return fetch(form.action, {
            method: 'POST', // @method('DELETE') travels inside the form data as _method
            body: new FormData(form),
            credentials: 'same-origin',
            headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' },
        })
            .then(function (response) {
                // Logged out meanwhile (401): reload, the server shows the login page.
                if (response.status === 401) {
                    window.location.reload();
                    return null;
                }
                return response.json().catch(function () { return {}; }).then(function (data) {
                    return { status: response.status, data: data };
                });
            })
            .then(function (result) {
                if (!result) {
                    return;
                }
                const data = result.data || {};

                if (result.status !== 200 || !data.ok) {
                    // Refused: leave the page as it was.
                    const message = result.status === 419
                        ? 'This page expired. Please refresh the page and try again.'
                        : (data.message || 'Could not update the order. Please try again.');
                    toast(message, 'error');
                    if (button) {
                        button.disabled = false;
                    }
                    return;
                }

                swapPanel(data.panel, focusLabel, linesScroll);
                swapCard(data.product_id, data.card);
                if (window.jrPayment) {
                    window.jrPayment.refresh(data.totals); // payment box and panel total (Senior / PWD)
                }
                closeCancelBox(form);

                if (data.message) {
                    toast(data.message, 'success');
                }
                (data.notices || []).forEach(function (notice) { toast(notice, 'error'); });
            })
            .catch(function () {
                // No connection or the server did not answer: nothing was changed on the page.
                toast('Could not update the order. Please check the connection and try again.', 'error');
                if (button) {
                    button.disabled = false;
                }
            });
    }

    // ---------- 3. Swap the parts ----------

    // Put the new Order Details panel in place of the old one (same id), keep the list's scroll and the focus.
    function swapPanel(html, focusLabel, linesScroll) {
        const oldPanel = document.getElementById('orderPanel');
        const newPanel = toElement(html);
        if (!oldPanel || !newPanel) {
            return;
        }
        oldPanel.replaceWith(newPanel);

        const lines = newPanel.querySelector('.jr-order-lines');
        if (lines) {
            lines.scrollTop = linesScroll;
        }
        if (focusLabel) {
            const again = newPanel.querySelector('[aria-label="' + CSS.escape(focusLabel) + '"]');
            if (again && !again.disabled) {
                again.focus();
            }
        }
    }

    // Put the new card of the product in place of the old one. It keeps the old card's hidden state,
    // so a card hidden by the search box stays hidden.
    function swapCard(productId, html) {
        if (!productId || !html) {
            return;
        }
        const oldCard = document.querySelector('#posProductGrid .jr-product-card[data-product-id="' + productId + '"]');
        const newCard = toElement(html);
        if (!oldCard || !newCard) {
            return;
        }
        newCard.hidden = oldCard.hidden;
        oldCard.replaceWith(newCard);
    }

    // "Yes, cancel order" was in the confirm box: close the box.
    function closeCancelBox(form) {
        const modal = form.closest('.modal');
        if (modal && window.bootstrap) {
            bootstrap.Modal.getOrCreateInstance(modal).hide();
        }
    }

    // HTML text from the server -> one element.
    function toElement(html) {
        const template = document.createElement('template');
        template.innerHTML = (html || '').trim();
        return template.content.firstElementChild;
    }

    // ---------- 4. Toasts ----------

    // A small message in the corner that goes away by itself after 3 seconds (errors after 5).
    function toast(message, type) {
        if (!toastArea) {
            return;
        }
        const box = document.createElement('div');
        box.className = 'jr-toast ' + (type === 'error' ? 'is-error' : 'is-success');
        box.setAttribute('role', type === 'error' ? 'alert' : 'status');
        box.textContent = message; // text only, never HTML
        toastArea.appendChild(box);

        setTimeout(function () { box.remove(); }, type === 'error' ? 5000 : 3000);
    }
})();
