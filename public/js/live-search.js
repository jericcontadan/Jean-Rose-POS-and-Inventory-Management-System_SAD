/*
 * Live search for Sales Records, Inventory and Audit Log. Plain JavaScript, no packages.
 *
 * How it works:
 *  1. The page has ONE <form data-live-form> (search box, lists, dates). Typing waits 300 ms after the last key;
 *     a list, a date or Enter searches right away.
 *  2. We ask the server for the same page with the header "X-Requested-With: XMLHttpRequest". The controller then
 *     sends only the parts that change (Controller::pageOrLive, the <page>/_live.blade.php view).
 *  3. Each part has an id and data-live-region. We put each new part in place of the old one with the same id.
 *     The search box is never one of these parts, so it keeps the focus and the cursor.
 *  4. A newer search cancels an older one that is still loading (AbortController), so old results never win.
 *  5. The address bar is updated (history.replaceState), so Refresh, Back and Download PDF use the same filters.
 *     The form has no "page" field, so a new search always starts at page 1.
 *     The forms have autocomplete="off": after Back the browser does not refill them with old values,
 *     so the form always matches the address the page was drawn from.
 * Without JavaScript nothing here runs: the Search / Apply buttons send the form as before.
 */
(function () {
    'use strict';

    const form = document.querySelector('form[data-live-form]');
    if (!form) {
        return;
    }

    const WAIT_MS = 300; // wait this long after the last key before searching
    const loading = form.querySelector('[data-live-loading]'); // small spinner
    const errorBox = document.querySelector('[data-live-error]');
    const periodForm = document.querySelector('form[data-live-period]'); // Sales Records: Custom range dates

    let timer = null;       // the 300 ms wait
    let request = null;     // the AbortController of the search that is loading
    let lastUrl = formUrl(); // the results on screen are for this address

    // ---------- 1. Listen to the form ----------

    // Text and search boxes: wait until the owner stops typing.
    form.addEventListener('input', function (event) {
        if (isTextBox(event.target)) {
            clearTimeout(timer);
            timer = setTimeout(search, WAIT_MS);
        }
    });

    // Lists and dates: search right away. (Text boxes also fire "change" when they lose focus; skip those.)
    form.addEventListener('change', function (event) {
        if (!isTextBox(event.target)) {
            search();
        }
    });

    // Enter in the search box: search right away, without reloading the page.
    form.addEventListener('submit', function (event) {
        event.preventDefault();
        search();
    });

    // Escape in a search box empties it.
    form.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' && isTextBox(event.target) && event.target.value !== '') {
            event.preventDefault();
            event.target.value = '';
            search();
        }
    });

    // Clicks on the whole page: Clear buttons, page links and period buttons.
    // (Listened on the page, so they also work on parts that were just put in.)
    document.addEventListener('click', function (event) {
        const clear = event.target.closest('[data-live-clear]');
        if (clear) {
            event.preventDefault();
            clearFilters();
            return;
        }

        const link = event.target.closest('[data-live-region] .pagination a, a[data-live-link]');
        if (!link || event.ctrlKey || event.metaKey || event.shiftKey || event.button !== 0) {
            return; // not ours, or "open in a new tab": let the browser do it
        }
        event.preventDefault();

        if (link.matches('[data-live-link]')) {
            // A period button: take only the period from the link; the filters stay as they are in the form.
            setPeriod(Object.fromEntries(new URL(link.href).searchParams));
            search();
        } else {
            // A page link (it already has the filters and the page number).
            load(link.href, true);
        }
    });

    // Sales Records: the Custom range dates. Both filled = show that range right away.
    if (periodForm) {
        const applyDates = function () {
            const from = periodForm.elements.from.value;
            const to = periodForm.elements.to.value;
            if (from && to) {
                setPeriod({ period: 'custom', from: from, to: to });
                search();
            }
        };
        periodForm.addEventListener('change', applyDates);
        periodForm.addEventListener('submit', function (event) {
            event.preventDefault();
            applyDates();
        });
    }

    // ---------- 2. Search ----------

    function search() {
        load(formUrl(), false);
    }

    // The form's address with only the fields that are filled in (no "page": back to page 1).
    function formUrl() {
        // getAttribute: on the Audit Log form, form.action would be the "action" list, not the address.
        const url = new URL(form.getAttribute('action'), window.location.href);
        new FormData(form).forEach(function (value, name) {
            const text = String(value).trim();
            if (text !== '') {
                url.searchParams.set(name, text);
            }
        });
        return url.toString();
    }

    // Ask the server for the results at this address and put them on the page.
    function load(url, isPageLink) {
        clearTimeout(timer);
        if (url === lastUrl && !request) {
            return; // these results are already on screen (for example a space typed at the end)
        }

        if (request) {
            request.abort(); // a newer search cancels the older one
        }
        const mine = new AbortController();
        request = mine;
        setBusy(true);

        fetch(url, {
            headers: {
                'X-Requested-With': 'XMLHttpRequest', // = $request->ajax() on the server: send only the parts
                'Accept': '*/*', // the parts come as HTML; a refused filter comes as JSON (422) with the messages
            },
            cache: 'no-store',
            credentials: 'same-origin',
            signal: mine.signal,
        })
            .then(function (response) {
                if (response.status === 401 || response.status === 419) {
                    window.location.href = url; // logged out: open the page normally (it goes to the login page)
                    return null;
                }
                if (response.status === 422) {
                    // A filter was refused (for example To before From): show why, keep the old results.
                    return response.json().then(function (data) {
                        showErrors(Object.values(data.errors || {}).map(function (list) { return list[0]; }));
                    });
                }
                if (!response.ok) {
                    throw new Error('HTTP ' + response.status);
                }
                return response.text().then(function (html) {
                    putParts(html);
                    showErrors([]);
                    lastUrl = url;
                    history.replaceState(null, '', url);
                    if (isPageLink && form.getBoundingClientRect().top < 0) {
                        form.scrollIntoView({ block: 'start' }); // a new page: show its top
                    }
                });
            })
            .catch(function (error) {
                if (error.name !== 'AbortError') {
                    console.error('Live search:', error); // the details for us (F12, Console)
                    showErrors(['Could not load the results. Please try again.']);
                }
            })
            .finally(function () {
                if (request === mine) { // only the newest search turns the spinner off
                    request = null;
                    setBusy(false);
                }
            });
    }

    // ---------- 3. Put the new parts on the page ----------

    function putParts(html) {
        const page = new DOMParser().parseFromString(html, 'text/html');
        const focusedId = document.activeElement ? document.activeElement.id : '';

        page.querySelectorAll('[data-live-region][id]').forEach(function (fresh) {
            const old = document.getElementById(fresh.id);
            if (old) {
                old.replaceWith(document.adoptNode(fresh));
            }
        });

        // A replaced part had the focus (for example the Cashier list): give it to the new one.
        const again = focusedId ? document.getElementById(focusedId) : null;
        if (again && !again.contains(document.activeElement)) {
            again.focus();
        }

        syncPeriodDates();
    }

    // Sales Records: after a period button, put that period's dates in the Custom range boxes,
    // and keep the Custom range button telling screen readers whether the dates are open.
    function syncPeriodDates() {
        const pills = document.getElementById('periodPills');
        if (!pills || !periodForm) {
            return;
        }
        [['from', pills.dataset.periodFrom], ['to', pills.dataset.periodTo]].forEach(function (pair) {
            const box = periodForm.elements[pair[0]];
            if (box && box !== document.activeElement && pair[1]) {
                box.value = pair[1];
            }
        });
        const panel = document.getElementById('periodCustom');
        const button = pills.querySelector('[data-bs-target="#periodCustom"]');
        if (panel && button) {
            button.setAttribute('aria-expanded', panel.classList.contains('show') ? 'true' : 'false');
        }
    }

    // ---------- Small helpers ----------

    function isTextBox(element) {
        return element.matches('input[type="search"], input[type="text"]');
    }

    // Set the hidden period fields of the form (period, from, to, date). Missing ones become empty.
    function setPeriod(values) {
        form.querySelectorAll('input[type="hidden"]').forEach(function (input) {
            input.value = values[input.name] || '';
        });
    }

    // Clear: empty the search box and set every list back to "All" (the period stays).
    function clearFilters() {
        form.querySelectorAll('input:not([type="hidden"]), select').forEach(function (field) {
            field.value = '';
        });
        const box = form.querySelector('input[type="search"]');
        if (box) {
            box.focus();
        }
        search();
    }

    // Spinner on, and the old results dimmed (aria-busy, see jeanrose.css) while waiting.
    function setBusy(busy) {
        if (loading) {
            loading.classList.toggle('is-on', busy); // visible / invisible (it keeps its place, so nothing moves)
        }
        document.querySelectorAll('[data-live-region]').forEach(function (part) {
            if (busy) {
                part.setAttribute('aria-busy', 'true');
            } else {
                part.removeAttribute('aria-busy');
            }
        });
    }

    // Show error messages (one per line) in the red box, or hide the box when there are none.
    function showErrors(messages) {
        if (!errorBox) {
            return;
        }
        errorBox.replaceChildren();
        messages.forEach(function (text) {
            const line = document.createElement('div');
            line.textContent = text;
            errorBox.appendChild(line);
        });
        errorBox.hidden = messages.length === 0;
    }
})();
