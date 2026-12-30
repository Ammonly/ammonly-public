/**
 * @license For full copyright and license information, please see the LICENSE.md file.
 * PDP (Product Detail Page) Core Controller: Quantity Stepper, Desktop + Mobile Sticky CTA Bar,
 * and Product Inquiry Drawer.
 */
(() => {
    'use strict';

    function clearDomNode(n) {
        if (!n) return;
        if (globalThis.AmmonlyDom?.clear) globalThis.AmmonlyDom.clear(n);
        else if (n.replaceChildren) n.replaceChildren();
        else n.textContent = "";
    }
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const getCsrfToken = () => globalThis.getCsrfToken?.()
        || globalThis.AmmonlyApiClient?.getCsrfToken?.()
        || globalThis.AmmonlyUtils?.getCsrfToken?.()
        || '';
    const resolveTierApiPrefix = () => {
        const raw = (document.documentElement?.dataset?.tier || document.body?.dataset?.appTier || 'cms').trim();
        return `/api/v1/${/^[a-z0-9_-]+$/i.test(raw) ? raw.toLowerCase() : 'cms'}`;
    };

    document.addEventListener('DOMContentLoaded', () => {
        initQuantityButtons();
        initBasicVariantFallback();
        initBasicThumbFallback();
        initStarRating();
        initStickyBar();
        initProductChat();
    });

    function resolveFallbackCurrency(priceEl) {
        const raw = (priceEl?.dataset?.currency || document.body?.dataset?.activeCurrency
            || document.body?.dataset?.baseCurrency || '').trim().toUpperCase();
        return /^[A-Z]{3}$/.test(raw) ? raw : '';
    }

    function initBasicVariantFallback() {
        if (globalThis.AmmonlyShopPdpVariants) return;
        const skuEl = document.getElementById('product-sku-display');
        const priceEl = document.getElementById('product-price-gross-display');
        const netEl = document.getElementById('product-price-net-display');
        const mobEl = document.getElementById('mobile-price-display');
        document.querySelectorAll('input[name="variant_id"]').forEach((input) => {
            input.addEventListener('change', () => {
                const { variantSku: sku, variantPrice: price, variantNetPrice: net } = input.dataset || {};
                if (sku && skuEl) skuEl.textContent = sku;
                if (price) {
                    const curr = resolveFallbackCurrency(priceEl);
                    const fmt = curr ? price + ' ' + curr : price;
                    if (priceEl) priceEl.textContent = fmt;
                    if (mobEl) mobEl.textContent = fmt;
                }
                if (net && netEl) netEl.textContent = net;
            });
        });
    }

    function initBasicThumbFallback() {
        if (globalThis.AmmonlyShopPdpExtras) return;
        const mainImg = document.getElementById('main-product-image');
        const swatches = document.querySelectorAll('.variant-swatch[data-image-url]');
        swatches.forEach((sw) => sw.addEventListener('click', () => {
            if (sw.dataset?.imageUrl && mainImg) {
                mainImg.src = sw.dataset.imageUrl;
                swatches.forEach((s) => s.classList.remove('active'));
                sw.classList.add('active');
            }
        }));
    }

    function initStarRating() {
        const box = document.getElementById('pdp-rating-input-container');
        if (!box) return;
        const ratingInput = document.getElementById('pdp-rating-value');
        const stars = box.querySelectorAll('.pdp-star-btn');
        stars.forEach((star, idx) => star.addEventListener('click', () => {
            const val = idx + 1;
            if (ratingInput) ratingInput.value = String(val);
            stars.forEach((s, i) => {
                s.classList.toggle('is-filled', i < val);
                const icon = s.querySelector('i');
                if (icon) icon.className = i < val ? 'bi bi-star-fill text-warning' : 'bi bi-star text-secondary';
            });
        }));
    }

    /** Quantity stepper (+ / -) clamped to [1, 99]. */
    function initQuantityButtons() {
        const qtyInput = document.getElementById('pdp-qty');
        if (!qtyInput) {
            return;
        }
        const minusBtn = document.getElementById('pdp-qty-minus');
        const plusBtn = document.getElementById('pdp-qty-plus');
        const syncBounds = () => {
            const val = Math.max(1, Math.min(99, Number.parseInt(qtyInput.value, 10) || 1));
            qtyInput.value = String(val);
            if (minusBtn) minusBtn.disabled = val <= 1;
            if (plusBtn) plusBtn.disabled = val >= 99;
        };
        minusBtn?.addEventListener('click', () => {
            qtyInput.value = String(Math.max(1, (Number.parseInt(qtyInput.value, 10) || 1) - 1));
            syncBounds();
        });
        plusBtn?.addEventListener('click', () => {
            qtyInput.value = String(Math.min(99, (Number.parseInt(qtyInput.value, 10) || 1) + 1));
            syncBounds();
        });
        qtyInput.addEventListener('change', syncBounds);
        syncBounds();
    }

    /** Reveals desktop + mobile sticky add-to-cart bar only after primary CTA scrolls out of view. */
    function initStickyBar() {
        const bar = document.getElementById('pdp-sticky-bar');
        const sentinel = document.getElementById('pdp-primary-cta-sentinel');
        if (!bar || !sentinel) return;
        const setVisible = (visible) => {
            bar.classList.toggle('is-hidden', !visible);
            bar.setAttribute('aria-hidden', visible ? 'false' : 'true');
            document.body?.classList?.toggle('has-pdp-sticky-bar', visible);
        };
        const syncFromRect = () => {
            const rect = sentinel.getBoundingClientRect?.();
            if (!rect) return;
            setVisible(rect.bottom < 0);
        };
        if (typeof globalThis.IntersectionObserver === 'function') {
            const observer = new globalThis.IntersectionObserver((entries) => {
                const entry = entries.at(-1);
                if (!entry) return;
                const scrolledPast = !entry.isIntersecting && (entry.boundingClientRect?.top ?? -1) < 0;
                setVisible(scrolledPast);
            }, { threshold: 0 });
            observer.observe(sentinel);
        }
        globalThis.addEventListener?.('scroll', syncFromRect, { passive: true });
        globalThis.addEventListener?.('resize', syncFromRect, { passive: true });
        syncFromRect();
    }

    function resolveSelectedVariant() {
        const checked = document.querySelector?.('input[name="variant_id"]:checked');
        if (!checked) return null;
        const variantId = Number.parseInt(checked.value, 10) || null;
        const sku = checked.dataset?.variantSku || '';
        const label = checked.dataset?.variantName || checked.closest?.('label')?.textContent?.trim() || sku;
        return { variantId, label };
    }

    function showChatStatus(statusBox, msg, type = 'danger') {
        if (!statusBox) {
            globalThis.alert?.(msg);
            return;
        }
        statusBox.className = `alert small rounded-3 py-2 px-3 mb-2 alert-${type === 'success' ? 'success' : 'danger'}`;
        statusBox.classList.remove('d-none');
        statusBox.textContent = msg;
    }

    async function postShopJson(url, payload) {
        const headers = { 'Content-Type': 'application/json', 'X-CSRF-Token': getCsrfToken() };
        const res = await globalThis.AmmonlyApiClient.raw(
            url, { method: 'POST', headers, body: JSON.stringify(payload) });
        const json = await res.json();
        const ok = json.success === true || json.status === 'success' || json.data?.success === true;
        return { ok: res.ok && ok, json };
    }

    function renderChatMessages(msgContainer, messages) {
        clearDomNode(msgContainer);
        messages.forEach((m) => {
            const isCustomer = m.sender_type === 'customer';
            const row = document.createElement('div');
            row.className = isCustomer ? 'd-flex justify-content-end mb-2' : 'd-flex gap-2 mb-2';
            if (!isCustomer) {
                const avatar = document.createElement('div');
                avatar.className = 'shop-service-icon flex-shrink-0';
                const icon = document.createElement('i');
                icon.className = 'bi bi-headset';
                avatar.appendChild(icon);
                row.appendChild(avatar);
            }
            const bubble = document.createElement('div');
            bubble.className = isCustomer
                ? 'card bg-primary text-white border-0 p-2 rounded-3 small'
                : 'card shop-surface-inset border-0 p-2 rounded-3 small';
            bubble.textContent = m.message;
            row.appendChild(bubble);
            msgContainer.appendChild(row);
        });
        msgContainer.scrollTop = msgContainer.scrollHeight;
    }

    function validateGuestInputs(refs) {
        const checks = [
            [(refs.firstName?.value.trim() || '').length < 2, 'Please enter your first name.', refs.firstName],
            [(refs.lastName?.value.trim() || '').length < 2, 'Please enter your last name.', refs.lastName],
            [!(refs.email?.value.trim() || '').includes('@'), 'Please provide a valid email address.', refs.email],
            [Boolean(refs.privacy && !refs.privacy.checked), 'Please accept the Privacy Policy.', refs.privacy],
        ];
        const failed = checks.find(([cond]) => cond);
        if (!failed) return true;
        showChatStatus(refs.status, __t(failed[1]));
        failed[2]?.focus?.();
        return false;
    }

    function readInquiryRefs() {
        const ids = {
            name: 'chat-name', firstName: 'chat-first-name', lastName: 'chat-last-name',
            email: 'chat-email', phone: 'chat-phone', subject: 'chat-subject',
            subjectRow: 'chat-subject-row', privacy: 'chat-privacy', honeypot: 'chat-honeypot',
            status: 'chat-status', variantChip: 'inquiry-variant-chip', userFields: 'chat-user-fields',
        };
        return Object.fromEntries(Object.entries(ids).map(([k, s]) => [k, document.getElementById('pdp-' + s)]));
    }

    function buildStartPayload(productId, offcanvas, refs, text, structured) {
        const val = (el) => el?.value.trim() || '';
        const isLoggedIn = offcanvas.dataset.loggedIn === '1';
        if (!structured) {
            return {
                url: `${resolveTierApiPrefix()}/products/${productId}/chat/start`,
                payload: {
                    email: val(refs.email),
                    name: val(refs.name) || offcanvas.dataset.guestLabel || __t('Customer'),
                    message: text,
                },
            };
        }
        return {
            url: `${resolveTierApiPrefix()}/products/${productId}/inquiry`,
            payload: {
                first_name: val(refs.firstName), last_name: val(refs.lastName), email: val(refs.email),
                phone: val(refs.phone), subject: val(refs.subject), message: text,
                variant_id: resolveSelectedVariant()?.variantId || null,
                privacy_accepted: isLoggedIn || Boolean(refs.privacy?.checked),
                website_url: refs.honeypot?.value || '', source: 'pdp',
            },
        };
    }

    function validateStartInputs(offcanvas, refs, msgInput, text, structured) {
        if (!structured) {
            if (refs.email?.value.trim()) return true;
            showChatStatus(refs.status, __t('Please provide an email address so we can send the reply.'));
            refs.email?.focus?.();
            return false;
        }
        if (offcanvas.dataset.loggedIn !== '1' && !validateGuestInputs(refs)) return false;
        if (text.length >= 5) return true;
        showChatStatus(refs.status, __t('Question must be at least 5 characters long.'));
        msgInput.focus?.();
        return false;
    }

    async function dispatchStartThread(productId, offcanvas, refs, msgInput, text) {
        if (refs.status) {
            refs.status.classList.add('d-none');
            refs.status.textContent = '';
        }
        const structured = Boolean(refs.firstName && refs.lastName);
        if (!validateStartInputs(offcanvas, refs, msgInput, text, structured)) return null;
        const { url, payload } = buildStartPayload(productId, offcanvas, refs, text, structured);
        const { ok, json } = await postShopJson(url, payload);
        if (!ok) {
            const fallback = structured ? 'Error starting inquiry.' : 'Error starting chat.';
            showChatStatus(refs.status, globalThis.AmmonlyApiClient.extractError(json, __t(fallback)));
            return null;
        }
        const inqNo = json.data?.inquiry_number || json.inquiry_number || '';
        if (structured && inqNo && refs.status) {
            showChatStatus(refs.status, `${__t('Inquiry saved')}: ${inqNo}`, 'success');
        }
        return json.data?.thread_token || json.thread_token || null;
    }

    /** Live product inquiry & quote drawer controller. */
    function initProductChat() {
        const offcanvas = document.getElementById('pdp-chat-offcanvas');
        const sendBtn = document.getElementById('pdp-chat-send-btn');
        const msgInput = document.getElementById('pdp-chat-input');
        const msgContainer = document.getElementById('pdp-chat-messages-container');
        const productId = offcanvas?.dataset?.productId;
        if (!productId || !sendBtn || !msgInput || !msgContainer) return;

        const refs = readInquiryRefs();
        const storageKey = 'ammonly_chat_token_' + productId;
        let activeToken = null;
        try { activeToken = globalThis.sessionStorage?.getItem(storageKey) || null; } catch (err) {
            globalThis.AmmonlyDebug?.(err);
        }

        const hidePreThread = () => {
            refs.userFields?.classList?.add('d-none');
            refs.subjectRow?.classList?.add('d-none');
        };
        const syncVariantChip = () => {
            if (!refs.variantChip) return;
            const label = resolveSelectedVariant()?.label || '';
            refs.variantChip.textContent = label;
            refs.variantChip.classList[label ? 'remove' : 'add']('d-none');
        };

        offcanvas.addEventListener?.('show.bs.offcanvas', syncVariantChip);
        (document.querySelectorAll?.('[data-bs-target="#pdp-chat-offcanvas"]') || []).forEach((btn) => {
            btn.addEventListener('click', () => {
                syncVariantChip();
                if (!globalThis.bootstrap?.Offcanvas) offcanvas.classList.add('show');
            });
        });

        const fetchMessages = async () => {
            if (!activeToken) return;
            try {
                const url = `${resolveTierApiPrefix()}/products/${productId}/chat/messages`;
                const res = await globalThis.AmmonlyApiClient.raw(url, {
                    credentials: 'same-origin',
                    headers: {
                        'X-Shop-Chat-Token': activeToken,
                    },
                });
                const json = res.ok ? await res.json() : null;
                const messages = json?.data?.messages || json?.messages;
                if ((json?.success === true || json?.status === 'success') && Array.isArray(messages)) {
                    renderChatMessages(msgContainer, messages);
                }
            } catch (err) {
                globalThis.AmmonlyDebug?.(err);
            }
        };

        const sendMessage = async () => {
            const text = msgInput.value.trim();
            if (!text) return;
            sendBtn.disabled = true;
            try {
                if (!activeToken) {
                    const token = await dispatchStartThread(productId, offcanvas, refs, msgInput, text);
                    if (!token) return;
                    activeToken = token;
                    try { globalThis.sessionStorage?.setItem(storageKey, activeToken); } catch (err) {
                        globalThis.AmmonlyDebug?.(err);
                    }
                    hidePreThread();
                } else {
                    const { ok, json } = await postShopJson(
                        `${resolveTierApiPrefix()}/products/${productId}/chat/message`,
                        { thread_token: activeToken, message: text }
                    );
                    if (!ok) {
                        showChatStatus(
                            refs.status,
                            globalThis.AmmonlyApiClient.extractError(json, __t('Error sending message.'))
                        );
                        return;
                    }
                }
                msgInput.value = '';
                await fetchMessages();
            } finally {
                sendBtn.disabled = false;
            }
        };

        sendBtn.addEventListener('click', sendMessage);
        msgInput.addEventListener('keydown', (e) => {
            if (e.key === 'Enter' && !e.shiftKey) {
                e.preventDefault();
                sendMessage();
            }
        });
        if (activeToken) {
            hidePreThread();
            fetchMessages();
        }
    }

    globalThis.AmmonlyShopPdp = Object.freeze({
        initProductChat,
        initQuantityButtons,
        initStickyBar,
    });
})();
