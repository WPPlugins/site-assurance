(() => {
    'use strict';

    const config = window.SiteAssureAdmin || {};
    const scanButtons = document.querySelectorAll('.siteassure-run-scan');
    const overlay = document.querySelector('.siteassure-scan-overlay');
    const scanStep = overlay ? overlay.querySelector('[data-scan-step]') : null;
    let scanInProgress = false;
    let stepTimer = null;

    const scanSteps = Array.isArray(config.scanSteps) && config.scanSteps.length
        ? config.scanSteps
        : ['Running local assurance checks.'];

    const setScanOverlay = (visible) => {
        if (!overlay) return;
        overlay.hidden = !visible;
        document.body.style.overflow = visible ? 'hidden' : '';
    };

    const rotateSteps = () => {
        if (!scanStep) return;
        let index = 0;
        scanStep.textContent = scanSteps[index];
        stepTimer = window.setInterval(() => {
            index = Math.min(index + 1, scanSteps.length - 1);
            scanStep.textContent = scanSteps[index];
        }, 1150);
    };

    const runScan = async () => {
        if (scanInProgress || !config.ajaxUrl) return;
        scanInProgress = true;
        setScanOverlay(true);
        rotateSteps();
        scanButtons.forEach((button) => {
            button.disabled = true;
        });

        const body = new URLSearchParams();
        body.set('action', 'siteassure_run_scan');
        body.set('nonce', config.nonce || '');

        try {
            const requestScan = async (url) => {
                const response = await fetch(url, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'
                    },
                    body: body.toString()
                });
                const responseText = await response.text();
                const contentType = response.headers.get('content-type') || '';
                const returnedHtml = contentType.includes('text/html') || /^\s*</.test(responseText);
                let result = null;

                if (!returnedHtml) {
                    try {
                        result = JSON.parse(responseText);
                    } catch (parseError) {
                        result = null;
                    }
                }

                return { response, responseText, returnedHtml, result };
            };

            let scanResponse = await requestScan(config.ajaxUrl);
            const shouldRetry = Boolean(
                config.scanFallbackUrl
                && config.scanFallbackUrl !== config.ajaxUrl
                && (scanResponse.response.status === 404 || scanResponse.returnedHtml || !scanResponse.result)
            );
            if (shouldRetry) {
                scanResponse = await requestScan(config.scanFallbackUrl);
            }

            const { response, returnedHtml, result } = scanResponse;
            if (!result) {
                const status = response.status ? ` (HTTP ${response.status})` : '';
                throw new Error(
                    returnedHtml
                        ? `The server returned a webpage instead of scan data${status}. HTTP 404 means the WordPress scan endpoint was blocked or rewritten, not that the scan timed out. Check security, caching, or server rules affecting admin-ajax.php and admin-post.php.`
                        : `The server returned an invalid scan response${status}. Please try the scan again.`
                );
            }

            if (!response.ok || !result || !result.success) {
                throw new Error(result?.data?.message || config.errorLabel || 'Scan failed.');
            }

            if (scanStep) {
                const template = config.completeLabel || 'Completed with an assurance score of %d/100.';
                scanStep.textContent = template.replace('%d', result.data.score);
            }

            window.setTimeout(() => {
                window.location.href = config.reloadUrl || window.location.href;
            }, 650);
        } catch (error) {
            window.clearInterval(stepTimer);
            setScanOverlay(false);
            scanButtons.forEach((button) => {
                button.disabled = false;
            });
            scanInProgress = false;
            window.alert(error.message || config.errorLabel || 'The scan could not be completed.');
        }
    };

    scanButtons.forEach((button) => {
        button.addEventListener('click', runScan);
    });

    const repeater = document.querySelector('[data-siteassure-pages]');
    const addButton = document.querySelector('[data-add-page]');
    const suggestionButton = document.querySelector('[data-add-suggested-pages]');

    const nextIndex = () => {
        if (!repeater) return 0;
        const rows = repeater.querySelectorAll('[data-page-row]');
        let max = -1;
        rows.forEach((row) => {
            row.querySelectorAll('input').forEach((input) => {
                const match = input.name.match(/critical_pages\[(\d+)\]/);
                if (match) max = Math.max(max, Number(match[1]));
            });
        });
        return max + 1;
    };

    const escapeAttribute = (value) => String(value)
        .replace(/&/g, '&amp;')
        .replace(/"/g, '&quot;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;');

    const createPageRow = (label = '', url = '', postId = 0) => {
        if (!repeater) return;
        const index = nextIndex();
        const row = document.createElement('div');
        row.className = 'siteassure-repeater__row';
        row.dataset.pageRow = '';
        row.innerHTML = `
            <input type="text" name="critical_pages[${index}][label]" value="${escapeAttribute(label)}" placeholder="Page name">
            <input type="url" name="critical_pages[${index}][url]" value="${escapeAttribute(url)}" placeholder="https://example.com/important-page/">
            <input type="hidden" name="critical_pages[${index}][post_id]" value="${Number(postId) || 0}">
            <button type="button" class="siteassure-icon-button" data-remove-page aria-label="Remove page">
                <svg class="siteassure-icon" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 6h18M8 6V4h8v2M19 6l-1 15H6L5 6M10 11v5M14 11v5"/></svg>
            </button>
        `;
        repeater.appendChild(row);
        row.querySelector('input')?.focus();
    };

    suggestionButton?.addEventListener('click', () => {
        const existing = new Set(
            Array.from(repeater?.querySelectorAll('input[type="url"]') || []).map((input) => input.value.replace(/\/$/, ''))
        );
        (config.suggestions || []).forEach((suggestion) => {
            const normalized = String(suggestion.url || '').replace(/\/$/, '');
            if (normalized && !existing.has(normalized)) {
                createPageRow(suggestion.label || '', suggestion.url || '');
                existing.add(normalized);
            }
        });
    });

    const pagePicker = document.querySelector('[data-page-picker]');
    const pagePickerSearch = pagePicker?.querySelector('[data-page-picker-search]');
    const pagePickerList = pagePicker?.querySelector('[data-page-picker-list]');
    const pagePickerStatus = pagePicker?.querySelector('[data-page-picker-status]');
    const pagePickerEmpty = pagePicker?.querySelector('[data-page-picker-empty]');
    const pagePickerCount = pagePicker?.querySelector('[data-page-picker-selection-count]');
    const pagePickerConfirm = pagePicker?.querySelector('[data-confirm-page-picker]');
    let pagePickerPreviousFocus = null;
    let pagePickerTimer = null;
    let pagePickerController = null;

    const normalizedPageUrl = (value) => String(value || '').replace(/\/$/, '').toLowerCase();
    const currentPageUrls = () => new Set(
        Array.from(repeater?.querySelectorAll('input[type="url"]') || []).map((input) => normalizedPageUrl(input.value)).filter(Boolean)
    );
    const pagePickerItems = () => Array.from(pagePickerList?.querySelectorAll('[data-page-picker-item]') || []);

    const updatePagePickerSelection = () => {
        const selected = pagePickerItems().filter((item) => {
            const checkbox = item.querySelector('[data-page-picker-checkbox]');
            return checkbox?.checked && !checkbox.disabled;
        }).length;
        if (pagePickerCount) pagePickerCount.textContent = selected
            ? `${selected} new page${selected === 1 ? '' : 's'} selected`
            : 'No new pages selected';
        if (pagePickerConfirm) pagePickerConfirm.disabled = selected === 0;
    };

    const syncPagePickerExisting = (resetNew = false) => {
        const existing = currentPageUrls();
        pagePickerItems().forEach((item) => {
            const checkbox = item.querySelector('[data-page-picker-checkbox]');
            const badge = item.querySelector('.siteassure-badge');
            const monitored = existing.has(normalizedPageUrl(item.dataset.pageUrl));
            if (!checkbox) return;
            if (monitored || resetNew) checkbox.checked = monitored;
            checkbox.disabled = monitored;
            if (badge) badge.hidden = !monitored;
        });
        updatePagePickerSelection();
    };

    const filterPagePickerItems = () => {
        const query = String(pagePickerSearch?.value || '').trim().toLowerCase();
        let visible = 0;
        pagePickerItems().forEach((item) => {
            const matches = !query || String(item.dataset.searchText || '').includes(query);
            item.hidden = !matches;
            if (matches) visible += 1;
        });
        if (pagePickerEmpty) pagePickerEmpty.hidden = visible > 0;
    };

    const addPagePickerResult = (page) => {
        if (!pagePickerList) return null;
        const key = normalizedPageUrl(page.url);
        if (!key) return null;
        const existing = pagePickerList.querySelector(`[data-page-url="${CSS.escape(key)}"]`);
        if (existing) return existing;
        const label = document.createElement('label');
        label.className = 'siteassure-choice-card siteassure-form-picker__choice';
        label.dataset.pagePickerItem = '';
        label.dataset.pageUrl = key;
        label.dataset.pageValue = String(page.url || '');
        label.dataset.pageLabel = String(page.label || 'Critical page');
        label.dataset.pagePostId = String(Number(page.post_id) || 0);
        label.dataset.searchText = `${page.label || ''} ${page.url || ''} ${page.type_label || ''}`.toLowerCase();
        label.innerHTML = `<input type="checkbox" data-page-picker-checkbox><span class="siteassure-choice-card__check" aria-hidden="true">✓</span><span class="siteassure-choice-card__body"><strong>${escapeAttribute(page.label || 'Critical page')}${page.type_label ? ` <small>${escapeAttribute(page.type_label)}</small>` : ''}</strong><span>${escapeAttribute(page.url || '')}</span></span><span class="siteassure-badge siteassure-badge--pass" hidden>Monitored</span>`;
        pagePickerList.prepend(label);
        label.querySelector('[data-page-picker-checkbox]')?.addEventListener('change', updatePagePickerSelection);
        return label;
    };

    const searchPagePicker = async () => {
        const query = String(pagePickerSearch?.value || '').trim();
        filterPagePickerItems();
        if (query.length < 2 || !config.ajaxUrl) {
            if (pagePickerStatus) pagePickerStatus.textContent = query
                ? 'Type at least two characters to search all published public content.'
                : 'Recommended and commonly used public content is shown first.';
            return;
        }
        pagePickerController?.abort();
        pagePickerController = new AbortController();
        if (pagePickerStatus) pagePickerStatus.textContent = 'Searching published public content…';
        try {
            const body = new URLSearchParams({
                action: 'siteassure_onboarding_search_pages',
                nonce: config.nonce || '',
                query
            });
            const response = await fetch(config.ajaxUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
                body: body.toString(),
                signal: pagePickerController.signal
            });
            const payload = await response.json();
            if (!response.ok || !payload?.success) throw new Error(payload?.data?.message || 'Page search failed.');
            const matches = payload.data?.pages || [];
            matches.forEach(addPagePickerResult);
            syncPagePickerExisting(false);
            filterPagePickerItems();
            if (pagePickerStatus) pagePickerStatus.textContent = matches.length
                ? `${matches.length} matching item${matches.length === 1 ? '' : 's'} found.`
                : 'No matching published public content was found.';
        } catch (error) {
            if (error.name !== 'AbortError' && pagePickerStatus) pagePickerStatus.textContent = error.message || 'Page search failed.';
        }
    };

    const openPagePicker = () => {
        if (!pagePicker) {
            createPageRow();
            return;
        }
        pagePickerPreviousFocus = document.activeElement;
        syncPagePickerExisting(true);
        filterPagePickerItems();
        pagePicker.hidden = false;
        pagePicker.setAttribute('aria-hidden', 'false');
        document.body.classList.add('siteassure-modal-open');
        window.setTimeout(() => pagePickerSearch?.focus(), 0);
    };

    const closePagePicker = () => {
        if (!pagePicker) return;
        pagePickerController?.abort();
        pagePicker.hidden = true;
        pagePicker.setAttribute('aria-hidden', 'true');
        document.body.classList.remove('siteassure-modal-open');
        if (pagePickerSearch) pagePickerSearch.value = '';
        pagePickerItems().forEach((item) => {
            const checkbox = item.querySelector('[data-page-picker-checkbox]');
            if (checkbox && !checkbox.disabled) checkbox.checked = false;
            item.hidden = false;
        });
        if (pagePickerStatus) pagePickerStatus.textContent = 'Recommended and commonly used public content is shown first.';
        updatePagePickerSelection();
        if (pagePickerPreviousFocus && typeof pagePickerPreviousFocus.focus === 'function') pagePickerPreviousFocus.focus();
    };

    addButton?.addEventListener('click', openPagePicker);
    pagePicker?.querySelectorAll('[data-close-page-picker]').forEach((button) => button.addEventListener('click', closePagePicker));
    pagePickerItems().forEach((item) => item.querySelector('[data-page-picker-checkbox]')?.addEventListener('change', updatePagePickerSelection));
    pagePickerSearch?.addEventListener('input', () => {
        filterPagePickerItems();
        window.clearTimeout(pagePickerTimer);
        pagePickerTimer = window.setTimeout(searchPagePicker, 350);
    });
    pagePickerConfirm?.addEventListener('click', () => {
        pagePickerItems().forEach((item) => {
            const checkbox = item.querySelector('[data-page-picker-checkbox]');
            if (checkbox?.checked && !checkbox.disabled) {
                createPageRow(item.dataset.pageLabel || '', item.dataset.pageValue || item.dataset.pageUrl || '', item.dataset.pagePostId || 0);
            }
        });
        closePagePicker();
    });
    pagePicker?.querySelector('[data-add-custom-page]')?.addEventListener('click', () => {
        closePagePicker();
        createPageRow();
    });
    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && pagePicker && !pagePicker.hidden) closePagePicker();
    });

    document.addEventListener('click', (event) => {
        const remove = event.target.closest('[data-remove-page]');
        if (!remove) return;
        const row = remove.closest('[data-page-row]');
        if (row) row.remove();
    });

    document.querySelectorAll('.siteassure-monitor-checkbox').forEach((control) => {
        control.addEventListener('click', (event) => {
            event.stopPropagation();
        });
    });
})();

(() => {
    'use strict';

    const container = document.querySelector('[data-siteassure-checkout-profiles]');
    const template = document.querySelector('[data-checkout-profile-template]');
    const addButton = document.querySelector('[data-add-checkout-profile]');
    if (!container) return;
    const profileLimit = Number(container.dataset.checkoutProfileLimit) || 3;

    let checkoutStates = {};
    try {
        checkoutStates = JSON.parse(container.dataset.checkoutStates || '{}');
    } catch (error) {
        checkoutStates = {};
    }

    let nextProfileIndex = Array.from(container.querySelectorAll('[name]')).reduce((max, field) => {
        const match = field.name.match(/cloud_woocommerce_profiles\[(\d+)\]/);
        return match ? Math.max(max, Number(match[1])) : max;
    }, -1) + 1;

    const closeEditor = (dialog) => {
        if (!dialog) return;
        if (typeof dialog.close === 'function' && dialog.open) dialog.close();
        else dialog.removeAttribute('open');
    };

    const openEditor = (row) => {
        const dialog = row?.querySelector('.siteassure-profile-dialog');
        if (!dialog) return;
        if (typeof dialog.showModal === 'function' && !dialog.open) dialog.showModal();
        else dialog.setAttribute('open', 'open');
        window.setTimeout(() => row.querySelector('input[name$="[name]"]')?.focus(), 0);
    };

    const syncStateField = (row) => {
        const country = row.querySelector('[data-checkout-country]');
        const select = row.querySelector('[data-checkout-state-select]');
        const input = row.querySelector('[data-checkout-state-input]');
        if (!country || !select || !input) return;

        const previous = select.disabled ? input.value : select.value;
        const states = checkoutStates[country.value] && typeof checkoutStates[country.value] === 'object'
            ? checkoutStates[country.value]
            : {};
        const entries = Object.entries(states);

        if (entries.length) {
            select.replaceChildren();
            const placeholder = document.createElement('option');
            placeholder.value = '';
            placeholder.textContent = 'Select a province / state';
            select.appendChild(placeholder);
            entries.forEach(([code, label]) => {
                const option = document.createElement('option');
                option.value = code;
                option.textContent = label;
                select.appendChild(option);
            });
            select.value = Object.prototype.hasOwnProperty.call(states, previous) ? previous : '';
            select.hidden = false;
            select.disabled = false;
            input.hidden = true;
            input.disabled = true;
        } else {
            input.value = previous;
            input.hidden = false;
            input.disabled = false;
            select.hidden = true;
            select.disabled = true;
        }
    };

    const refresh = () => {
        const rows = Array.from(container.querySelectorAll('[data-checkout-profile]'));
        if (addButton) addButton.disabled = rows.length >= profileLimit;
        rows.forEach((row) => {
            const name = row.querySelector('input[name$="[name]"]');
            const product = row.querySelector('select[name$="[product_id]"]');
            const currency = row.querySelector('select[name$="[currency]"]');
            const country = row.querySelector('select[name$="[billing_country]"]');
            const stateSelect = row.querySelector('[data-checkout-state-select]');
            const stateInput = row.querySelector('[data-checkout-state-input]');
            const heading = row.querySelector('.siteassure-checkout-profile__name strong');
            const dialogHeading = row.querySelector('.siteassure-profile-dialog__header h3');
            const summary = row.querySelector('.siteassure-checkout-profile__name small');
            const productSummary = row.querySelector('[data-checkout-summary-product]');
            const currencySummary = row.querySelector('[data-checkout-summary-currency]');
            const locationSummary = row.querySelector('[data-checkout-summary-location]');
            const gatewaysSummary = row.querySelector('[data-checkout-summary-gateways]');
            const profileName = name?.value.trim() || 'New checkout profile';
            const summaryText = [currency?.value.trim().toUpperCase(), country?.value.trim().toUpperCase()]
                .filter(Boolean)
                .join(' · ');
            const productText = product?.selectedOptions[0]?.textContent.trim() || '';
            const countryText = country?.value ? country.selectedOptions[0]?.textContent.trim() : '';
            const stateText = stateSelect && !stateSelect.disabled
                ? (stateSelect.value ? stateSelect.selectedOptions[0]?.textContent.trim() : '')
                : stateInput?.value.trim();
            const gatewayText = Array.from(row.querySelectorAll('input[name$="[expected_gateways][]"]:checked'))
                .map((field) => field.closest('.siteassure-choice-card')?.querySelector('.siteassure-choice-card__body strong')?.textContent.trim())
                .filter(Boolean)
                .join(', ');
            if (heading) heading.textContent = profileName;
            if (dialogHeading) dialogHeading.textContent = profileName;
            if (summary) summary.textContent = summaryText || 'Configure checkout context';
            if (productSummary) productSummary.textContent = productText || 'Automatic product selection';
            if (currencySummary) currencySummary.textContent = currency?.value.trim().toUpperCase() || 'Not selected';
            if (locationSummary) locationSummary.textContent = [countryText, stateText].filter(Boolean).join(', ') || 'Not selected';
            if (gatewaysSummary) gatewaysSummary.textContent = gatewayText || 'None selected';
        });
    };

    addButton?.addEventListener('click', () => {
        if (!template) return;
        if (container.querySelectorAll('[data-checkout-profile]').length >= profileLimit) return;
        const index = nextProfileIndex++;
        const holder = document.createElement('div');
        holder.innerHTML = template.innerHTML.replaceAll('__INDEX__', String(index)).trim();
        const row = holder.firstElementChild;
        if (!row) return;
        const id = row.querySelector('input[name$="[id]"]');
        if (id) id.value = `profile-${Date.now().toString(36)}-${index}`;
        container.appendChild(row);
        syncStateField(row);
        refresh();
        openEditor(row);
    });

    container.addEventListener('click', (event) => {
        const editButton = event.target.closest('[data-edit-checkout-profile]');
        if (editButton) {
            openEditor(editButton.closest('[data-checkout-profile]'));
            return;
        }

        const closeButton = event.target.closest('[data-close-checkout-profile]');
        if (closeButton) {
            closeEditor(closeButton.closest('.siteassure-profile-dialog'));
            return;
        }

        const removeButton = event.target.closest('[data-remove-checkout-profile]');
        if (!removeButton) return;
        const row = removeButton.closest('[data-checkout-profile]');
        if (!row || row.hasAttribute('data-default-profile')) return;
        if (!window.confirm('Delete this checkout profile?')) return;
        row.remove();
        refresh();
    });
    container.addEventListener('input', (event) => {
        if (event.target.matches('input[name$="[name]"], [data-checkout-state-input]')) refresh();
    });
    container.addEventListener('change', (event) => {
        const row = event.target.closest('[data-checkout-profile]');
        if (row && event.target.matches('[data-checkout-country]')) syncStateField(row);
        refresh();
    });
    container.addEventListener('click', (event) => {
        const dialog = event.target.closest('.siteassure-profile-dialog');
        if (dialog && event.target === dialog) closeEditor(dialog);
    });
    container.querySelectorAll('[data-checkout-profile]').forEach(syncStateField);
    refresh();
})();

(() => {
    'use strict';

    const config = window.SiteAssureAdmin || {};
    const labels = config.mailTest || {};
    const button = document.querySelector('[data-siteassure-mail-test]');
    const recipient = document.querySelector('#siteassure-mail-test-recipient');
    const resultBox = document.querySelector('[data-siteassure-mail-test-result]');

    if (!button || !recipient || !resultBox) return;

    const showResult = (tone, message, reference = '') => {
        resultBox.hidden = false;
        resultBox.className = `siteassure-mail-test-result siteassure-mail-test-result--${tone}`;
        resultBox.textContent = reference ? `${message} Reference: ${reference}` : message;
    };

    button.addEventListener('click', async () => {
        const email = recipient.value.trim();
        if (!email) {
            showResult('warning', 'Enter a valid test recipient.');
            recipient.focus();
            return;
        }

        button.disabled = true;
        const original = button.innerHTML;
        button.textContent = labels.running || 'Sending test…';
        resultBox.hidden = true;

        const body = new URLSearchParams({
            action: 'siteassure_send_mail_test',
            nonce: config.nonce || '',
            recipient: email
        });

        try {
            const response = await fetch(config.ajaxUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
                body: body.toString()
            });
            const payload = await response.json();
            if (!response.ok || !payload.success) {
                throw new Error(payload?.data?.message || labels.error || 'The mail test could not be completed.');
            }
            showResult('pass', payload.data.message || 'WordPress accepted the message for processing.', payload.data.reference || '');
        } catch (error) {
            showResult('critical', error.message || labels.error || 'The mail test could not be completed.');
        } finally {
            button.disabled = false;
            button.innerHTML = original;
        }
    });
})();

(() => {
    'use strict';

    const config = window.SiteAssureAdmin || {};
    const labels = config.formDiscovery || {};
    const panel = document.querySelector('[data-siteassure-form-location-discovery]');
    if (!panel || !config.ajaxUrl) return;

    const button = panel.querySelector('[data-refresh-form-locations]');
    const fullButton = panel.querySelector('[data-full-form-location-scan]');
    const heading = panel.querySelector('[data-form-location-heading]');
    const message = panel.querySelector('[data-form-location-message]');
    const error = panel.querySelector('[data-form-location-error]');
    const progress = panel.querySelector('[data-form-location-progress]');
    const statusLabel = panel.querySelector('[data-form-location-status-label]');
    const summary = panel.querySelector('[data-form-location-summary]');
    const checked = panel.querySelector('[data-form-location-checked]');
    const found = panel.querySelector('[data-form-location-found]');
    const isFormsCard = panel.classList.contains('siteassure-form-location-discovery--forms');
    let active = false;

    const setDiscoveryControlsDisabled = (disabled) => {
        if (button) button.disabled = disabled;
        if (fullButton) fullButton.disabled = disabled;
        panel.setAttribute('aria-busy', disabled ? 'true' : 'false');
    };

    const shouldStart = panel.dataset.status === 'running' || panel.dataset.autoStart === '1';
    setDiscoveryControlsDisabled(shouldStart);

    const request = async (action, extra = {}) => {
        const body = new URLSearchParams({
            action,
            nonce: config.nonce || '',
            ...extra
        });
        const response = await fetch(config.ajaxUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
            body: body.toString()
        });
        const payload = await response.json();
        if (!response.ok || !payload.success) {
            throw new Error(payload?.data?.message || labels.error || 'Form-location discovery could not continue.');
        }
        return payload.data || {};
    };

    const update = (state) => {
        const status = state.status || 'running';
        const modeLabel = state.mode === 'full'
            ? (labels.fullLabel || 'Full discovery')
            : (labels.smartLabel || 'Smart discovery');
        panel.dataset.status = status;
        if (isFormsCard) {
            const statusText = status === 'complete'
                ? (labels.statusComplete || 'Complete')
                : (status === 'running' ? (labels.statusScanning || 'Scanning') : (labels.statusIdle || 'Not run'));
            if (statusLabel) {
                statusLabel.textContent = statusText;
                statusLabel.classList.remove('siteassure-form-location-discovery__badge--complete', 'siteassure-form-location-discovery__badge--running', 'siteassure-form-location-discovery__badge--idle');
                statusLabel.classList.add(`siteassure-form-location-discovery__badge--${status}`);
            }
            if (summary) {
                const template = status === 'complete'
                    ? (labels.summaryComplete || '%s complete')
                    : (status === 'running' ? (labels.summaryRunning || '%s in progress') : (labels.idleDetail || 'Discovery has not run yet.'));
                summary.textContent = template.replace('%s', modeLabel);
            }
            if (message) message.textContent = status === 'complete'
                ? (labels.lastCheckedNow || 'Last checked just now.')
                : (state.message || labels.idleDetail || 'Discovery has not run yet.');
            if (checked) checked.textContent = String(status === 'complete' ? (Number(state.total) || 0) : (Number(state.processed) || 0));
            if (found) found.textContent = String(Number(state.found) || 0);
        } else if (message) {
            message.textContent = state.message || '';
        }
        if (progress) progress.style.width = `${Math.max(0, Math.min(100, Number(state.percent) || 0))}%`;
        if (error) {
            error.hidden = true;
            error.textContent = '';
        }
    };

    const delay = (ms) => new Promise((resolve) => window.setTimeout(resolve, ms));

    const refreshInventory = async () => {
        const inventories = Array.from(document.querySelectorAll('[data-form-discovery-inventory]'));
        if (!inventories.length) return;
        const response = await fetch(window.location.href, { credentials: 'same-origin', cache: 'no-store' });
        if (!response.ok) throw new Error(labels.refreshError || 'Discovery finished, but the form list could not refresh. Save your choices before refreshing the page.');
        const updated = new DOMParser().parseFromString(await response.text(), 'text/html');
        const next = Array.from(updated.querySelectorAll('[data-form-discovery-inventory]'));
        if (next.length !== inventories.length) throw new Error(labels.listChanged || 'Discovery finished. Save your choices before refreshing the form list.');
        // Read choices after the request so edits made while it was in flight survive.
        const fields = new Map();
        inventories.forEach((inventory) => inventory.querySelectorAll('input[name], select[name]').forEach((field) => {
            fields.set(field.type === 'checkbox' ? `form:${field.value}` : field.name,
                field.type === 'checkbox' ? field.checked : field.value);
        }));
        inventories.forEach((inventory, index) => {
            inventory.replaceChildren(...Array.from(next[index].childNodes));
            inventory.querySelectorAll('input[name], select[name]').forEach((field) => {
                const key = field.type === 'checkbox' ? `form:${field.value}` : field.name;
                if (!fields.has(key)) return;
                if (field.type === 'checkbox') field.checked = Boolean(fields.get(key));
                else {
                    const value = String(fields.get(key) || '');
                    if (field.tagName === 'SELECT' && value && !Array.from(field.options).some((option) => option.value === value)) {
                        const option = document.createElement('option');
                        option.value = value;
                        option.textContent = (labels.selectedPage || 'Selected page — %s').replace('%s', value);
                        field.appendChild(option);
                    }
                    field.value = value;
                }
            });
        });
        document.dispatchEvent(new CustomEvent('siteassure:form-inventory-updated'));
    };

    const run = async (force = false, mode = 'smart') => {
        if (active) return;
        active = true;
        setDiscoveryControlsDisabled(true);
        if (message) message.textContent = labels.starting || 'Preparing frontend form discovery…';

        try {
            let state;
            if (force || panel.dataset.status !== 'running') {
                state = await request('siteassure_form_location_discovery_start', { force: force ? '1' : '0', mode });
                update(state);
            }

            do {
                state = await request('siteassure_form_location_discovery_batch');
                update(state);
                if (state.status === 'complete' && state.initial_scan_pending === true) {
                    state = await request('siteassure_form_location_discovery_start', { force: '0', mode: 'smart' });
                    update(state);
                }
                if (state.status !== 'complete') await delay(450);
            } while (state.status !== 'complete');

            await refreshInventory();
            document.dispatchEvent(new CustomEvent('siteassure:form-discovery-notice', { detail: state.discovery_notice || {} }));
            if (heading && panel.dataset.completeHeading) heading.textContent = panel.dataset.completeHeading;
            if (!isFormsCard && message) message.textContent = panel.dataset.completeMessage || labels.complete || 'Discovery complete. Forms and their known locations are updated below.';
        } catch (requestError) {
            if (error) {
                error.hidden = false;
                error.textContent = requestError.message || labels.error || 'Form-location discovery could not continue.';
            }
            if (message) message.textContent = labels.error || 'Form-location discovery could not continue.';
        } finally {
            active = false;
            setDiscoveryControlsDisabled(false);
        }
    };

    button?.addEventListener('click', () => run(true, 'smart'));
    fullButton?.addEventListener('click', () => {
        const confirmed = window.confirm('Scan every published frontend URL? Smart discovery is recommended for routine use on large sites.');
        if (confirmed) run(true, 'full');
    });

    if (shouldStart) {
        window.setTimeout(() => run(false, panel.dataset.mode || 'smart'), 250);
    }
})();

(() => {
    'use strict';
    const config = window.SiteAssureAdmin || {};
    const popup = document.querySelector('[data-form-discovery-popup]');
    if (!popup) return;
    const review = popup.querySelector('[data-review-discovered-forms]');
    const closeButton = popup.querySelector('[data-dismiss-form-discovery]');
    let activeId = '';
    let previousFocus = null;
    const opened = new Set();
    const close = () => {
        if (popup.hidden) return;
        popup.hidden = true;
        popup.setAttribute('aria-hidden', 'true');
        document.body.classList.remove('siteassure-modal-open');
        previousFocus?.focus?.();
        const id = activeId;
        activeId = '';
        if (config.ajaxUrl && id) fetch(config.ajaxUrl, { method: 'POST', credentials: 'same-origin',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
            body: new URLSearchParams({action: 'siteassure_acknowledge_form_discovery', nonce: config.nonce || '', notice_id: id}).toString()
        }).catch(() => {});
    };
    const show = (notice) => {
        if (!notice || !/^[a-f0-9]{64}$/.test(notice.id || '') || Number(notice.count) < 1 || opened.has(notice.id)) return;
        if (document.querySelector('.siteassure-form-tracking-form')?.getAttribute('aria-busy') === 'true') return;
        if (!document.querySelector('[data-form-picker]')?.hidden) return;
        opened.add(notice.id);
        activeId = notice.id;
        previousFocus = document.activeElement;
        popup.hidden = false;
        popup.setAttribute('aria-hidden', 'false');
        document.body.classList.add('siteassure-modal-open');
        review?.focus();
    };
    closeButton?.addEventListener('click', close);
    popup.addEventListener('click', (event) => { if (event.target === popup) close(); });
    review?.addEventListener('click', () => { close(); document.querySelector('[data-open-form-picker]')?.click(); });
    document.addEventListener('keydown', (event) => {
        if (popup.hidden) return;
        if (event.key === 'Escape') { event.preventDefault(); close(); }
        if (event.key === 'Tab') {
            if (event.shiftKey && document.activeElement === closeButton) { event.preventDefault(); review?.focus(); }
            else if (!event.shiftKey && document.activeElement === review) { event.preventDefault(); closeButton?.focus(); }
        }
    });
    document.addEventListener('siteassure:form-discovery-notice', (event) => show(event.detail));
    window.setTimeout(() => show(config.formDiscovery?.notice), 0);
})();

(() => {
    'use strict';

    const form = document.querySelector('.siteassure-form-tracking-form');
    const overlay = document.querySelector('[data-siteassure-form-save-overlay]');
    if (!form || !overlay) return;
    const labels = window.SiteAssureAdmin?.formSaving || {};
    let saving = false;
    let pendingFrame = null;
    let buttons = [];
    const reset = () => {
        if (pendingFrame !== null) window.cancelAnimationFrame(pendingFrame);
        pendingFrame = null;
        saving = false;
        form.removeAttribute('aria-busy');
        overlay.hidden = true;
        overlay.setAttribute('aria-hidden', 'true');
        buttons.forEach(({ button, disabled, html }) => {
            button.disabled = disabled;
            button.innerHTML = html;
        });
        buttons = [];
        document.dispatchEvent(new CustomEvent('siteassure:form-inventory-updated'));
    };
    form.addEventListener('submit', (event) => {
        if (event.defaultPrevented || (typeof form.checkValidity === 'function' && !form.checkValidity())) return;
        event.preventDefault();
        if (saving) return;
        // Retain the same limit guard when submitting with the keyboard.
        const limit = form.querySelector('[data-form-monitor-limit]');
        if (limit && limit.querySelectorAll('[data-form-picker-checkbox]:checked').length > Number(limit.dataset.formMonitorLimit || 5)) return;
        saving = true;
        form.setAttribute('aria-busy', 'true');
        buttons = Array.from(form.querySelectorAll('button')).map((button) => ({ button, disabled: button.disabled, html: button.innerHTML }));
        buttons.forEach(({ button }) => { button.disabled = true; });
        const submitter = event.submitter || form.querySelector('button[type="submit"]');
        if (submitter) submitter.textContent = labels.saving || 'Saving…';
        overlay.hidden = false;
        overlay.setAttribute('aria-hidden', 'false');
        overlay.querySelector('[role="dialog"]')?.focus({ preventScroll: true });
        // Paint the saving animation before the admin-post navigation begins.
        pendingFrame = window.requestAnimationFrame(() => {
            pendingFrame = window.requestAnimationFrame(() => {
                pendingFrame = null;
                try { HTMLFormElement.prototype.submit.call(form); }
                catch { reset(); }
            });
        });
    });
    window.addEventListener('pageshow', reset);
})();

(() => {
    const accessPanel = document.querySelector('[data-siteassure-onboarding-access]');
    if (!accessPanel || typeof SiteAssureAdmin === 'undefined') return;

    const title = accessPanel.querySelector('[data-access-title]');
    const message = accessPanel.querySelector('[data-access-message]');
    const spinner = accessPanel.querySelector('.siteassure-spinner');
    const toggle = document.querySelector('[data-onboarding-auth-toggle]');
    const fields = document.querySelector('[data-onboarding-auth-fields]');
    const authSettings = document.querySelector('[data-onboarding-auth-settings]');
    const continueButton = document.querySelector('[data-onboarding-access-continue]');
    const labels = SiteAssureAdmin.onboarding || {};
    const controller = new AbortController();
    const timeout = window.setTimeout(() => controller.abort(), 20000);
    let checking = true;

    continueButton?.form?.addEventListener('submit', (event) => {
        if (checking) event.preventDefault();
    });

    const updateFields = () => {
        if (!fields || !toggle) return;
        fields.hidden = !toggle.checked;
    };
    toggle?.addEventListener('change', updateFields);
    updateFields();

    const body = new URLSearchParams({
        action: 'siteassure_onboarding_check_access',
        nonce: SiteAssureAdmin.nonce || ''
    });

    fetch(SiteAssureAdmin.ajaxUrl, {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
        body: body.toString(),
        signal: controller.signal
    })
        .then((response) => response.json())
        .then((payload) => {
            if (!payload?.success) throw new Error(payload?.data?.message || labels.accessError || 'Access check failed.');
            const state = payload.data || {};
            accessPanel.dataset.status = state.status || 'attention';
            if (title) {
                title.textContent = state.status === 'protected'
                    ? labels.accessProtected || 'HTTP authentication detected'
                    : state.status === 'public'
                        ? labels.accessPublic || 'Public access confirmed'
                        : labels.accessReview || 'Frontend access needs review';
            }
            if (message) message.textContent = state.message || '';
            if (authSettings) authSettings.hidden = state.status === 'public';
            if (state.status === 'protected' && toggle && !toggle.checked) {
                toggle.checked = true;
                updateFields();
            }
        })
        .catch((error) => {
            accessPanel.dataset.status = 'attention';
            if (title) title.textContent = labels.accessReview || 'Frontend access needs review';
            if (message) message.textContent = (error.name !== 'AbortError' && error.message) || labels.accessError || 'Access check failed.';
            if (authSettings) authSettings.hidden = false;
        })
        .finally(() => {
            window.clearTimeout(timeout);
            spinner?.classList.remove('is-active');
            accessPanel.setAttribute('aria-busy', 'false');
            checking = false;
            if (continueButton) continueButton.disabled = false;
        });
})();


(() => {
    'use strict';

    const forms = document.querySelectorAll('form[data-siteassure-cloud-connect]');
    const overlay = document.querySelector('[data-siteassure-cloud-connection-overlay]');
    if (!forms.length || !overlay) return;

    const dialog = overlay.querySelector('.siteassure-cloud-connection-dialog');

    const reset = () => {
        overlay.hidden = true;
        overlay.setAttribute('aria-hidden', 'true');
        document.body.classList.remove('siteassure-modal-open');
        forms.forEach((form) => {
            delete form.dataset.siteassureCloudConnecting;
            form.removeAttribute('aria-busy');
            const button = form.querySelector('button[type="submit"]');
            if (button) button.disabled = false;
        });
    };

    forms.forEach((form) => {
        form.addEventListener('submit', (event) => {
            if (typeof form.checkValidity === 'function' && !form.checkValidity()) return;
            event.preventDefault();
            if (form.dataset.siteassureCloudConnecting === '1') return;

            form.dataset.siteassureCloudConnecting = '1';
            form.setAttribute('aria-busy', 'true');
            const button = form.querySelector('button[type="submit"]');
            if (button) button.disabled = true;
            overlay.hidden = false;
            overlay.setAttribute('aria-hidden', 'false');
            document.body.classList.add('siteassure-modal-open');
            dialog?.focus({ preventScroll: true });

            // Give the browser two paint opportunities before navigation so
            // the progress modal is visible even on a fast admin-post submit.
            window.requestAnimationFrame(() => {
                window.requestAnimationFrame(() => {
                    HTMLFormElement.prototype.submit.call(form);
                });
            });
        });
    });

    window.addEventListener('pageshow', reset);
})();


(() => {
    'use strict';

    document.addEventListener('submit', (event) => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement)) return;

        const removeButton = event.submitter?.closest('[data-siteassure-remove-test-user]');
        const configuredThroughOnboarding = form.dataset.siteassureTestUserConfigured === '1';
        const onboardingToggle = form.querySelector('[data-siteassure-test-user-toggle]');
        const disablesOnboardingUser = configuredThroughOnboarding && onboardingToggle && !onboardingToggle.checked;
        if (!removeButton && !disablesOnboardingUser) return;

        const warning = removeButton?.dataset.confirmMessage
            || form.dataset.siteassureTestUserRemovalWarning
            || 'Remove the Assurance Test User? This action cannot be undone.';
        if (window.confirm(warning)) return;

        event.preventDefault();
        event.stopImmediatePropagation();
    }, true);
})();

(() => {
    'use strict';

    const loading = document.querySelector('[data-siteassure-onboarding-loading]');
    if (!loading) return;

    document.querySelectorAll('.siteassure-onboarding form').forEach((form) => {
        form.addEventListener('submit', (event) => {
            if (event.defaultPrevented || form.matches('[data-siteassure-cloud-connect]')) return;
            if (typeof form.checkValidity === 'function' && !form.checkValidity()) return;
            loading.hidden = false;
            const button = form.querySelector('button[type="submit"]');
            if (button) button.disabled = true;
        });
    });
})();

(() => {
    'use strict';

    const input = document.querySelector('[data-onboarding-page-search]');
    const list = document.querySelector('[data-onboarding-page-list]');
    if (!input || !list || typeof SiteAssureAdmin === 'undefined') return;

    const spinner = document.querySelector('[data-onboarding-page-search-spinner]');
    const status = document.querySelector('[data-onboarding-page-search-status]');
    let timer = null;
    let controller = null;

    const escapeHtml = (value) => String(value || '').replace(/[&<>'"]/g, (char) => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', "'": '&#039;', '"': '&quot;'
    }[char]));

    const normalizePublicUrl = (value) => {
        try {
            const url = new URL(value, window.location.origin);
            url.hash = '';
            url.pathname = url.pathname.replace(/\/+$/, '') || '/';
            return url.toString().replace(/\/$/, '').toLowerCase();
        } catch (error) {
            return String(value || '').replace(/\/+$/, '').toLowerCase();
        }
    };

    const validatePublicDestination = async (item) => {
        const urlField = item.querySelector('input[name*="[url]"]');
        const requestedUrl = String(urlField?.value || '');
        if (!requestedUrl) return;
        try {
            const response = await fetch(requestedUrl, {
                method: 'HEAD',
                credentials: 'omit',
                redirect: 'follow',
                cache: 'no-store'
            });
            if (response.redirected && normalizePublicUrl(response.url) !== normalizePublicUrl(requestedUrl)) {
                item.remove();
            }
        } catch (error) {
            // A failed public probe is not enough evidence to hide a candidate.
        }
    };

    const redirectObserver = 'IntersectionObserver' in window
        ? new IntersectionObserver((entries, observer) => {
            entries.forEach((entry) => {
                if (!entry.isIntersecting) return;
                observer.unobserve(entry.target);
                validatePublicDestination(entry.target);
            });
        }, { rootMargin: '240px 0px' })
        : null;

    const observePublicDestination = (item) => {
        if (redirectObserver && item) redirectObserver.observe(item);
    };

    const addPage = (page) => {
        const key = String(page.url || '').replace(/\/$/, '').toLowerCase();
        if (!key) return false;
        const existing = list.querySelector(`[data-page-url="${CSS.escape(key)}"]`);
        if (existing) {
            list.prepend(existing);
            existing.classList.add('is-search-match');
            window.setTimeout(() => existing.classList.remove('is-search-match'), 1800);
            return true;
        }
        const index = `search_${Number(page.post_id) || Date.now()}`;
        const label = document.createElement('label');
        label.className = 'siteassure-choice-card';
        label.dataset.pageUrl = key;
        label.innerHTML = `
            <input type="checkbox" name="critical_pages[${index}][enabled]" value="1" ${page.selected ? 'checked' : ''}>
            <input type="hidden" name="critical_pages[${index}][label]" value="${escapeHtml(page.label)}">
            <input type="hidden" name="critical_pages[${index}][url]" value="${escapeHtml(page.url)}">
            <input type="hidden" name="critical_pages[${index}][post_id]" value="${Number(page.post_id) || 0}">
            <span class="siteassure-choice-card__check" aria-hidden="true">✓</span>
            <span class="siteassure-choice-card__body"><strong>${escapeHtml(page.label)}${page.type_label ? ` <small>${escapeHtml(page.type_label)}</small>` : ''}</strong><span>${escapeHtml(page.url)}</span></span>`;
        list.prepend(label);
        observePublicDestination(label);
        return true;
    };

    const search = async () => {
        const query = input.value.trim();
        if (query.length < 2) {
            if (status) status.textContent = 'Type at least two characters to search published public content.';
            return;
        }
        controller?.abort();
        controller = new AbortController();
        spinner?.classList.add('is-active');
        if (status) status.textContent = 'Searching published public content…';
        try {
            const body = new URLSearchParams({
                action: 'siteassure_onboarding_search_pages',
                nonce: SiteAssureAdmin.nonce || '',
                query
            });
            const response = await fetch(SiteAssureAdmin.ajaxUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
                body: body.toString(),
                signal: controller.signal
            });
            const payload = await response.json();
            if (!response.ok || !payload?.success) throw new Error(payload?.data?.message || 'Page search failed.');
            let added = 0;
            (payload.data?.pages || []).forEach((page) => { if (addPage(page)) added += 1; });
            if (status) status.textContent = added
                ? `${added} matching item${added === 1 ? '' : 's'} moved to the top of the list.`
                : 'No additional matching public content was found.';
        } catch (error) {
            if (error.name !== 'AbortError' && status) status.textContent = error.message || 'Page search failed.';
        } finally {
            spinner?.classList.remove('is-active');
        }
    };

    input.addEventListener('input', () => {
        window.clearTimeout(timer);
        timer = window.setTimeout(search, 350);
    });
    list.querySelectorAll('[data-page-url]').forEach(observePublicDestination);
})();


(() => {
    'use strict';

    const enforceFormMonitorLimit = (checkbox) => {
        const container = checkbox.closest('[data-form-monitor-limit]');
        if (!container || !checkbox.checked) return true;
        const limit = Number(container.dataset.formMonitorLimit || 5);
        const selected = container.querySelectorAll('[data-form-picker-checkbox]:checked');
        if (selected.length <= limit) return true;
        checkbox.checked = false;
        const message = container.querySelector('[data-form-monitor-limit-message]');
        if (message) {
            message.textContent = `You can monitor up to ${limit} forms per website. Deselect one form before choosing another.`;
            message.classList.add('is-limit-reached');
        }
        document.dispatchEvent(new CustomEvent('siteassure:form-limit-updated'));
        return false;
    };

    const reflectExistingSelection = (container) => {
        const limit = Number(container.dataset.formMonitorLimit || 5);
        const count = container.querySelectorAll('[data-form-picker-checkbox]:checked').length;
        const exceeded = count > limit;
        const message = container.querySelector('[data-form-monitor-limit-message]');
        if (message) {
            message.dataset.defaultText ||= message.textContent;
            message.textContent = exceeded
                ? `${count} forms are currently selected. Deselect forms until ${limit} or fewer remain before saving.`
                : message.dataset.defaultText;
            message.classList.toggle('is-limit-reached', exceeded);
        }
        const form = container.closest('form');
        form?.querySelectorAll('button[type="submit"], input[type="submit"]').forEach((button) => {
            button.disabled = exceeded || form.getAttribute('aria-busy') === 'true';
        });
    };

    document.addEventListener('change', (event) => {
        const checkbox = event.target.closest?.('[data-form-picker-checkbox]');
        if (!checkbox) return;
        const container = checkbox.closest('[data-form-monitor-limit]');
        if (enforceFormMonitorLimit(checkbox) && container) reflectExistingSelection(container);
    });
    document.querySelectorAll('[data-form-monitor-limit]').forEach(reflectExistingSelection);
    document.addEventListener('siteassure:form-inventory-updated', () => {
        document.querySelectorAll('[data-form-monitor-limit]').forEach(reflectExistingSelection);
    });
})();


(() => {
    'use strict';

    const picker = document.querySelector('[data-form-picker]');
    const openButton = document.querySelector('[data-open-form-picker]');
    if (!picker || !openButton) return;

    const search = picker.querySelector('[data-form-picker-search]');
    const items = () => Array.from(picker.querySelectorAll('[data-form-picker-item]'));
    const checkboxes = () => Array.from(picker.querySelectorAll('[data-form-picker-checkbox]'));
    const empty = () => picker.querySelector('[data-form-picker-empty]');
    const selectionCount = picker.querySelector('[data-form-picker-selection-count]');
    let previousFocus = null;
    let initialSelection = new Map();
    let initialLocations = new Map();

    const updateSelectionCount = () => {
        const count = checkboxes().filter((checkbox) => checkbox.checked).length;
        if (selectionCount) selectionCount.textContent = `${count} form${count === 1 ? '' : 's'} selected`;
        items().forEach((item) => {
            const badge = item.querySelector('.siteassure-badge');
            const checkbox = item.querySelector('[data-form-picker-checkbox]');
            if (badge) badge.hidden = !checkbox?.checked;
        });
    };

    const filterItems = () => {
        const query = String(search?.value || '').trim().toLowerCase();
        let visible = 0;
        items().forEach((item) => {
            const matches = !query || String(item.dataset.searchText || '').includes(query);
            item.hidden = !matches;
            if (matches) visible += 1;
        });
        picker.querySelectorAll('.siteassure-form-picker__provider').forEach((provider) => {
            provider.hidden = !provider.querySelector('[data-form-picker-item]:not([hidden])');
        });
        picker.querySelectorAll('[data-form-discovery-group]').forEach((group) => {
            group.hidden = Boolean(query) && !group.querySelector('[data-form-picker-item]:not([hidden])');
        });
        if (empty()) empty().hidden = visible > 0 || !query;
    };

    const open = () => {
        previousFocus = document.activeElement;
        initialSelection = new Map(checkboxes().map((checkbox) => [checkbox.value, checkbox.checked]));
        initialLocations = new Map(Array.from(picker.querySelectorAll('select[name], input[type="url"][name]')).map((field) => [field.name, field.value]));
        picker.hidden = false;
        picker.setAttribute('aria-hidden', 'false');
        document.body.classList.add('siteassure-modal-open');
        window.setTimeout(() => search?.focus(), 0);
    };

    const close = () => {
        if (picker.closest('form')?.getAttribute('aria-busy') === 'true') return;
        checkboxes().forEach((checkbox) => { checkbox.checked = Boolean(initialSelection.get(checkbox.value)); });
        picker.querySelectorAll('select[name], input[type="url"][name]').forEach((field) => { field.value = initialLocations.get(field.name) || ''; });
        updateSelectionCount();
        picker.hidden = true;
        picker.setAttribute('aria-hidden', 'true');
        document.body.classList.remove('siteassure-modal-open');
        if (search) {
            search.value = '';
            filterItems();
        }
        if (previousFocus && typeof previousFocus.focus === 'function') previousFocus.focus();
    };

    openButton.addEventListener('click', open);
    picker.querySelectorAll('[data-close-form-picker]').forEach((button) => button.addEventListener('click', close));
    picker.addEventListener('change', (event) => {
        if (event.target.matches('[data-form-picker-checkbox]')) updateSelectionCount();
    });
    picker.addEventListener('click', (event) => {
        if (event.target.closest('.siteassure-form-picker__placements a')) event.stopPropagation();
    });
    document.addEventListener('siteassure:form-inventory-updated', () => { updateSelectionCount(); filterItems(); });
    document.addEventListener('siteassure:form-limit-updated', updateSelectionCount);
    search?.addEventListener('input', filterItems);
    document.addEventListener('keydown', (event) => {
        if (!picker.hidden && event.key === 'Escape') close();
    });
    updateSelectionCount();
})();


(() => {
    'use strict';

    const config = window.SiteAssureAdmin || {};
    const pendingScore = document.querySelector('.siteassure-score-ring--scanning');
    if (!pendingScore || !config.ajaxUrl) return;

    let requestInFlight = false;
    let attempts = 0;
    let pollTimer = null;
    const maximumAttempts = 150;
    const stopPolling = () => {
        if (pollTimer) window.clearInterval(pollTimer);
        pollTimer = null;
    };
    const refreshInitialScanStatus = async () => {
        if (attempts >= maximumAttempts) {
            stopPolling();
            return;
        }
        if (requestInFlight || document.hidden) return;
        requestInFlight = true;
        attempts += 1;
        const body = new URLSearchParams({
            action: 'siteassure_initial_scan_status',
            nonce: config.nonce || ''
        });
        try {
            const response = await fetch(config.ajaxUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
                body: body.toString()
            });
            const payload = await response.json();
            if (response.ok && payload?.success && payload.data?.ready) {
                stopPolling();
                window.location.reload();
            }
        } catch (error) {
            // The next bounded poll will retry without interrupting the dashboard.
        } finally {
            requestInFlight = false;
        }
    };

    window.setTimeout(refreshInitialScanStatus, 1500);
    pollTimer = window.setInterval(refreshInitialScanStatus, 4000);
    document.addEventListener('visibilitychange', () => {
        if (!document.hidden) refreshInitialScanStatus();
    });
})();


(() => {
    'use strict';

    const config = window.SiteAssureAdmin || {};
    const lastChecked = document.querySelector('[data-siteassure-uptime-last-checked]');
    const response = document.querySelector('[data-siteassure-uptime-response]');
    if (!lastChecked || !response || !config.ajaxUrl) return;

    let requestInFlight = false;
    const refreshCloudStatus = async () => {
        if (requestInFlight || document.hidden) return;
        requestInFlight = true;
        const body = new URLSearchParams({
            action: 'siteassure_cloud_status_refresh',
            nonce: config.nonce || ''
        });
        try {
            const result = await fetch(config.ajaxUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
                body: body.toString()
            });
			const payload = await result.json();
			if (result.ok && payload?.success && payload.data) {
				if (payload.data.disconnected) {
					window.location.reload();
					return;
				}
				lastChecked.textContent = payload.data.last_checked || lastChecked.textContent;
                response.textContent = payload.data.response || response.textContent;
            }
        } catch (error) {
            // Keep the last known cloud state; the next poll will retry.
        } finally {
            requestInFlight = false;
        }
    };

    window.setInterval(refreshCloudStatus, 60 * 1000);
    document.addEventListener('visibilitychange', () => {
        if (!document.hidden) refreshCloudStatus();
    });
})();
