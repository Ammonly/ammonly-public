"use strict";

/**
 * @license For full copyright and license information, please see the LICENSE.md file.
 * Controller for the Panel System API Studio & Compiled Endpoint Inspector (#295 system_api).
 */
(function (root) {
    function resolveCsrfToken() {
        const meta = document.querySelector('meta[name="csrf-token"]');
        return meta ? String(meta.getAttribute("content") || "") : "";
    }

    async function apiJson(url, method, body) {
        const headers = { "Accept": "application/json", "X-CSRF-Token": resolveCsrfToken() };
        const opts = { method: method || "GET", headers: headers, credentials: "same-origin" };
        if (body !== undefined && body !== null) {
            headers["Content-Type"] = "application/json";
            opts.body = JSON.stringify(body);
        }
        const res = await fetch(url, opts);
        const json = await res.json().catch(function () { return {}; });
        return { status: res.status, ok: res.ok, body: json };
    }

    function populateSelect(selectEl, rows, allowEmpty) {
        if (!selectEl) {
            return;
        }
        selectEl.replaceChildren();
        if (allowEmpty) {
            const emptyOpt = document.createElement("option");
            emptyOpt.value = "";
            emptyOpt.textContent = "-- Optional --";
            selectEl.appendChild(emptyOpt);
        }
        (Array.isArray(rows) ? rows : []).forEach(function (r) {
            const opt = document.createElement("option");
            opt.value = String(r.id || "");
            opt.textContent = "#" + String(r.id) + " — " + String(r.label || r.name || "");
            selectEl.appendChild(opt);
        });
    }

    function filterAccountsList(accounts, wantedPlane, rawQuery) {
        const q = String(rawQuery || "").trim().toLowerCase();
        return (Array.isArray(accounts) ? accounts : []).filter(function (a) {
            const planeOk = !wantedPlane || wantedPlane === "all" || String(a.api_plane) === wantedPlane;
            const hay = (String(a.name || "") + " " + String(a.key_prefix || "")).toLowerCase();
            return planeOk && (q === "" || hay.includes(q));
        });
    }

    function buildProvisionPayload(fd) {
        const rawBound = fd.get("bound_user_id");
        return {
            name: String(fd.get("name") || ""),
            api_plane: String(fd.get("api_plane") || "user"),
            bound_user_id: rawBound ? Number(rawBound) : null,
            profile_id: Number(fd.get("profile_id") || 0),
            access_id: Number(fd.get("access_id") || 0),
            ownership_mode: String(fd.get("ownership_mode") || "user"),
            rate_limit: Number(fd.get("rate_limit") || 120),
            max_records_per_hour: Number(fd.get("max_records_per_hour") || 5000),
            generate_client_secret: fd.get("generate_client_secret") === "1",
        };
    }

    function showModalById(id) {
        const modalEl = document.getElementById(id);
        if (modalEl && root.bootstrap && root.bootstrap.Modal) {
            root.bootstrap.Modal.getOrCreateInstance(modalEl).show();
        }
    }

    function hideModalById(id) {
        const modalEl = document.getElementById(id);
        if (modalEl && root.bootstrap && root.bootstrap.Modal) {
            root.bootstrap.Modal.getOrCreateInstance(modalEl).hide();
        }
    }

    function openIssuedCredentialModal(data) {
        const keyInput = document.getElementById("issued-raw-api-key");
        const secWrap = document.getElementById("issued-secret-wrap");
        const secInput = document.getElementById("issued-raw-secret");
        const rawKey = data.raw_api_key || data.api_key || "";
        const rawSecret = data.raw_client_secret || data.client_secret || "";
        if (keyInput) {
            keyInput.value = String(rawKey);
        }
        if (secWrap && secInput) {
            const hasSec = Boolean(rawSecret);
            secWrap.classList.toggle("d-none", !hasSec);
            secInput.value = hasSec ? String(rawSecret) : "";
        }
        showModalById("modal-system-api-secret");
    }

    function renderInspectorDom(R, accountId, tier, qs, apiBase, insData, logBody, verBody) {
        const titleEl = document.getElementById("inspector-modal-title");
        const accName = (insData.account && insData.account.name) ? insData.account.name : ("#" + accountId);
        if (titleEl) {
            titleEl.textContent = "API Inspector — " + String(accName);
        }
        const dlLink = document.getElementById("btn-inspector-download-openapi");
        if (dlLink) {
            dlLink.href = apiBase("/api-accounts/" + accountId + "/openapi.json" + qs);
        }
        const badges = document.getElementById("inspector-summary-badges");
        if (badges) {
            const vecShort = String(insData.permission_vector_hash || "").slice(0, 12);
            badges.replaceChildren(
                R.el("span", "badge bg-blue-lt", "Tier: " + String(insData.tier || tier)),
                R.el("span", "badge bg-indigo-lt", "Plane: " + String(insData.api_plane || "")),
                R.el("span", "badge bg-green-lt", "Methods: " + String(insData.method_count || 0)),
                R.el("span", "badge bg-secondary-lt", "Vector: " + vecShort)
            );
        }
        R.renderInspectorFields(
            document.getElementById("inspector-fields-box"),
            insData.fields_read,
            insData.fields_write
        );
        R.renderInspectorMethods(document.getElementById("inspector-endpoints-tbody"), insData.methods);
        R.renderLogsRows(document.getElementById("inspector-logs-tbody"), logBody ? logBody.logs : []);
        R.renderVersionRows(document.getElementById("inspector-versions-tbody"), verBody ? verBody.versions : []);
        showModalById("modal-system-api-inspector");
    }

    function resolveActiveStudioTier(container) {
        const search = root.location?.search ? String(root.location.search) : "";
        const m = /[?&](?:tier|level)=([^&#]+)/.exec(search);
        const fromUrl = m?.[1] ? decodeURIComponent(m[1]).trim().toLowerCase() : "";
        const bodyTier = document.body?.dataset ? document.body.dataset.appTier : "";
        const fromDom = String(container.dataset.tier || bodyTier || "").trim().toLowerCase();
        const candidate = fromUrl || fromDom || "panel";
        if (
            ["panel", "helpdesk", "crm", "shop"].includes(candidate)
            || root.AmmonlyUtils?.isValidTierSlug?.(candidate)
            || (/^[a-z][a-z0-9_-]{1,31}$/.test(candidate) && fromDom === candidate)
        ) {
            return candidate;
        }
        return "panel";
    }

    function createStudioContext(container, R) {
        const basePath = container.dataset.basePath || "";
        const routeUrl = container.dataset.routeUrl || "/system/api";
        const planeFilter = document.getElementById("system-api-plane-filter");
        const searchInput = document.getElementById("system-api-search");
        const tbody = document.getElementById("system-api-accounts-tbody");
        const feedback = document.getElementById("system-api-feedback");

        const ctx = {
            R: R,
            routeUrl: routeUrl,
            planeFilter: planeFilter,
            searchInput: searchInput,
            tbody: tbody,
            cachedAccounts: [],
            inspectedAccountId: 0,
            currentTier: function () {
                return resolveActiveStudioTier(container);
            },
            apiBase: function (subpath) {
                return basePath + "/api/v1/panel/system" + subpath;
            },
            showFeedback: function (message, isError) {
                if (!feedback) {
                    return;
                }
                feedback.className = "alert m-3 " + (isError ? "alert-danger" : "alert-success");
                feedback.textContent = String(message || "");
            },
        };
        return ctx;
    }

    function renderStudioAccounts(ctx) {
        if (!ctx.tbody) {
            return;
        }
        ctx.tbody.replaceChildren();
        const wanted = ctx.planeFilter ? ctx.planeFilter.value : "all";
        const query = ctx.searchInput ? ctx.searchInput.value : "";
        const filtered = filterAccountsList(ctx.cachedAccounts, wanted, query);
        if (filtered.length === 0) {
            const tr = ctx.R.el("tr");
            const td = ctx.R.el("td", "text-center text-secondary py-4", "No matching API accounts on this tier.");
            td.colSpan = 7;
            tr.appendChild(td);
            ctx.tbody.appendChild(tr);
            return;
        }
        filtered.forEach(function (acc) {
            ctx.tbody.appendChild(ctx.R.renderAccountRow(acc, ctx.routeUrl));
        });
    }

    async function loadStudioTierData(ctx) {
        const tier = encodeURIComponent(ctx.currentTier());
        const [accRes, optRes] = await Promise.all([
            apiJson(ctx.apiBase("/api-accounts?tier=" + tier), "GET"),
            apiJson(ctx.apiBase("/api-accounts/options?tier=" + tier), "GET"),
        ]);
        const accData = accRes.ok && accRes.body ? accRes.body.data : null;
        ctx.cachedAccounts = (accData && Array.isArray(accData.accounts)) ? accData.accounts : [];
        renderStudioAccounts(ctx);
        const optData = optRes.ok && optRes.body ? optRes.body.data : null;
        if (optData) {
            populateSelect(document.getElementById("prov-bound-user"), optData.users, true);
            populateSelect(document.getElementById("prov-profile"), optData.profiles, false);
            populateSelect(document.getElementById("prov-access"), optData.access, false);
        }
    }

    async function openStudioInspector(ctx, accountId) {
        ctx.inspectedAccountId = Number(accountId);
        const tier = ctx.currentTier();
        const qs = "?tier=" + encodeURIComponent(tier);
        const [insRes, logRes, verRes] = await Promise.all([
            apiJson(ctx.apiBase("/api-accounts/" + accountId + "/inspector" + qs), "GET"),
            apiJson(ctx.apiBase("/api-accounts/" + accountId + "/logs" + qs), "GET"),
            apiJson(ctx.apiBase("/api-accounts/" + accountId + "/versions" + qs), "GET"),
        ]);
        const insData = insRes.ok && insRes.body ? insRes.body.data : null;
        if (!insData) {
            ctx.showFeedback("Unable to load compiled API inspector.", true);
            return;
        }
        renderInspectorDom(
            ctx.R,
            accountId,
            tier,
            qs,
            ctx.apiBase,
            insData,
            logRes.body ? logRes.body.data : null,
            verRes.body ? verRes.body.data : null
        );
    }

    async function handleRowAction(ctx, action, id, secretMode) {
        if (action === "inspect") {
            await openStudioInspector(ctx, id);
            return;
        }
        const qs = "?tier=" + encodeURIComponent(ctx.currentTier());
        if (action === "rotate") {
            const mode = secretMode || "keep";
            const url = ctx.apiBase("/api-accounts/" + id + "/rotate-secret" + qs);
            const r = await apiJson(url, "POST", {
                secret_mode: mode,
                rotate_client_secret: mode === "rotate",
            });
            if (r.ok && r.body && r.body.data) {
                openIssuedCredentialModal(r.body.data);
                await loadStudioTierData(ctx);
                return;
            }
            ctx.showFeedback((r.body && r.body.message) || "Failed to rotate credentials.", true);
            return;
        }
        if (action === "delete") {
            const d = await apiJson(ctx.apiBase("/api-accounts/" + id + qs), "DELETE");
            ctx.showFeedback(
                d.ok ? ("API account #" + id + " revoked.") : ((d.body && d.body.message) || "Cannot revoke account."),
                !d.ok
            );
            if (d.ok) {
                await loadStudioTierData(ctx);
            }
        }
    }

    function bindProvisionAndRebuild(ctx) {
        const rebuildBtn = document.getElementById("btn-system-api-rebuild");
        if (rebuildBtn) {
            rebuildBtn.addEventListener("click", async function () {
                const tier = ctx.currentTier();
                const res = await apiJson(
                    ctx.apiBase("/api-compiler/rebuild?tier=" + encodeURIComponent(tier)),
                    "POST",
                    {}
                );
                const ok = Boolean(res.ok && res.body && res.body.data);
                const msg = ok
                    ? ("Rebuilt " + tier + " API manifest (epoch " + res.body.data.epoch + ").")
                    : ((res.body && res.body.message) || "Step-up sudo confirmation required.");
                ctx.showFeedback(msg, !ok);
            });
        }
        const form = document.getElementById("form-system-api-provision");
        if (form) {
            form.addEventListener("submit", async function (ev) {
                ev.preventDefault();
                const qs = "?tier=" + encodeURIComponent(ctx.currentTier());
                const payload = buildProvisionPayload(new FormData(form));
                const res = await apiJson(ctx.apiBase("/api-accounts" + qs), "POST", payload);
                if (res.ok && res.body && res.body.data) {
                    hideModalById("modal-system-api-provision");
                    form.reset();
                    openIssuedCredentialModal(res.body.data);
                    await loadStudioTierData(ctx);
                    return;
                }
                ctx.showFeedback((res.body && res.body.message) || "Failed to provision API account.", true);
            });
        }
    }

    function bindDelegatedActions(ctx) {
        if (ctx.tbody) {
            ctx.tbody.addEventListener("click", function (ev) {
                const btn = ev.target.closest("button[data-action]");
                if (btn) {
                    handleRowAction(ctx, btn.dataset.action, btn.dataset.id, btn.dataset.secretMode);
                }
            });
        }
        const verTbody = document.getElementById("inspector-versions-tbody");
        if (verTbody) {
            verTbody.addEventListener("click", async function (ev) {
                const btn = ev.target.closest('button[data-action="rollback-version"]');
                if (!btn || !ctx.inspectedAccountId) {
                    return;
                }
                const verNo = Number(btn.dataset.versionNo || 0);
                const qs = "?tier=" + encodeURIComponent(ctx.currentTier());
                const url = ctx.apiBase("/api-accounts/" + ctx.inspectedAccountId + "/rollback" + qs);
                const r = await apiJson(url, "POST", { version_no: verNo });
                if (r.ok) {
                    ctx.showFeedback("Restored account #" + ctx.inspectedAccountId + " to v" + verNo + ".", false);
                    await openStudioInspector(ctx, ctx.inspectedAccountId);
                    await loadStudioTierData(ctx);
                    return;
                }
                ctx.showFeedback((r.body && r.body.message) || "Rollback failed.", true);
            });
        }
    }

    function bindCopyButtons() {
        ["btn-copy-issued-key", "btn-copy-issued-secret"].forEach(function (btnId) {
            const copyBtn = document.getElementById(btnId);
            if (!copyBtn) {
                return;
            }
            copyBtn.addEventListener("click", function () {
                const targetId = btnId === "btn-copy-issued-key" ? "issued-raw-api-key" : "issued-raw-secret";
                const inp = document.getElementById(targetId);
                if (inp && navigator.clipboard) {
                    navigator.clipboard.writeText(inp.value);
                }
            });
        });
    }

    function initSystemApiStudio() {
        const container = document.getElementById("view-tree-container-system_api");
        if (!container || !root.SystemApiManagerRenderers) {
            return;
        }
        const ctx = createStudioContext(container, root.SystemApiManagerRenderers);
        if (ctx.planeFilter) {
            ctx.planeFilter.addEventListener("change", function () { renderStudioAccounts(ctx); });
        }
        if (ctx.searchInput) {
            ctx.searchInput.addEventListener("input", function () { renderStudioAccounts(ctx); });
        }
        const refreshBtn = document.getElementById("btn-system-api-refresh");
        if (refreshBtn) {
            refreshBtn.addEventListener("click", function () { loadStudioTierData(ctx); });
        }
        bindProvisionAndRebuild(ctx);
        bindDelegatedActions(ctx);
        bindCopyButtons();
        loadStudioTierData(ctx);
    }

    root.SystemApiStudio = {
        initSystemApiStudio: initSystemApiStudio,
        filterAccountsList: filterAccountsList,
        buildProvisionPayload: buildProvisionPayload,
    };
    if (typeof document !== "undefined") {
        if (document.readyState === "loading") {
            document.addEventListener("DOMContentLoaded", initSystemApiStudio);
        } else {
            initSystemApiStudio();
        }
    }
})(globalThis);
