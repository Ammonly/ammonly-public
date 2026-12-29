/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file engine-uitype-attendees.js
 * @description Interactive Attendees picker, live contact search autocomplete, and permissions for calendar events.
 * @module Form/UiTypeAttendees
 */

(function (root) {
    function clearDomNode(n) {
        if (!n) return;
        if (globalThis.AmmonlyDom?.clear) globalThis.AmmonlyDom.clear(n);
        else if (n.replaceChildren) n.replaceChildren();
        else n.textContent = "";
    }
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const dom = globalThis.AmmonlyDom;
    function syncAttendeesWidget(widget) {
        if (!widget) return;
        const hiddenInp = widget.querySelector(".engine-attendees-json");
        if (!hiddenInp) return;

        const items = widget.querySelectorAll(".engine-attendee-item");
        const list = [];

        items.forEach((item) => {
            const contactId = Number.parseInt(item.dataset.contactId, 10) || 0;
            const name = item.dataset.name || "";
            const email = item.dataset.email || "";

            const permChecks = item.querySelectorAll(".engine-perm-check");
            const perms = {
                can_view: true,
                can_edit: false,
                can_delete: false,
                can_invite: false,
            };

            permChecks.forEach((cb) => {
                const action = cb.dataset.action;
                if (action && perms.hasOwnProperty(action)) {
                    perms[action] = Boolean(cb.checked);
                }
            });

            list.push({ contact_id: contactId, name, email, ...perms });
        });

        hiddenInp.value = JSON.stringify(list);
    }

    function addAttendeeToWidget(widget, data) {
        if (!widget || !data) return;
        const listEl = widget.querySelector(".engine-attendees-list");
        const searchInp = widget.querySelector(".engine-attendee-search-input");
        const menu = widget.querySelector(".engine-attendee-autocomplete-menu");
        if (!listEl) return;

        const contactId = data.contactId || 0;
        const name = (data.name || "").trim() || __t("Guest");
        const email = (data.email || "").trim();
        const initial = name.slice(0, 1).toUpperCase();
        const emailNode = email
            ? dom.el("span", "small text-secondary font-monospace text-truncate", [email])
            : null;
        const mkPermCheck = (action, labelText, mbCls) => dom.el("label", `form-check form-check-sm ${mbCls}`, [
            dom.el("input", {
                type: "checkbox",
                className: "form-check-input engine-perm-check",
                dataset: { action },
            }),
            dom.el("span", "form-check-label small", [labelText]),
        ]);

        const row = document.createElement("div");
        row.className = "engine-attendee-item card p-2 bg-body-tertiary border-0 shadow-none";
        row.dataset.contactId = String(contactId);
        row.dataset.name = name;
        row.dataset.email = email;

        dom.setChildren(row, [
            dom.el("div", "d-flex align-items-center justify-content-between gap-2", [
                dom.el("div", "d-flex align-items-center gap-2 overflow-hidden", [
                    dom.el(
                        "span",
                        "avatar avatar-xs rounded-circle bg-primary-subtle text-primary flex-shrink-0",
                        [initial]
                    ),
                    dom.el("div", "d-flex flex-column overflow-hidden", [
                        dom.el("span", "small fw-semibold text-truncate text-body", [name]),
                        emailNode,
                    ]),
                ]),
                dom.el("div", "d-flex align-items-center gap-2 flex-shrink-0", [
                    dom.el("div", "dropdown", [
                        dom.el("button", {
                            type: "button",
                            className: "btn btn-sm btn-ghost-secondary p-1",
                            "data-bs-toggle": "dropdown",
                            "aria-expanded": "false",
                            title: __t("Permissions"),
                            "aria-label": __t("Permissions"),
                        }, [dom.icon("bi bi-shield-lock")]),
                        dom.el("div", {
                            className: "dropdown-menu dropdown-menu-end p-2",
                            style: "min-width: 170px;",
                        }, [
                            mkPermCheck("can_edit", __t("Edit"), "mb-1"),
                            mkPermCheck("can_delete", __t("Delete"), "mb-1"),
                            mkPermCheck("can_invite", __t("Invite"), "m-0"),
                        ]),
                    ]),
                    dom.el("button", {
                        type: "button",
                        className: "btn btn-sm btn-ghost-danger p-1 engine-remove-attendee-btn",
                        title: __t("Remove attendee"),
                        "aria-label": __t("Remove attendee"),
                    }, [dom.icon("bi bi-x-lg")]),
                ]),
            ]),
        ]);

        listEl.appendChild(row);
        if (searchInp) searchInp.value = "";
        if (menu) {
            clearDomNode(menu);
            menu.classList.add("d-none");
        }
        syncAttendeesWidget(widget);
    }

    function addAttendeeFromRawInput(widget, rawText) {
        const text = (rawText || "").trim();
        if (!widget || text === "") return;
        const isEmail = text.includes("@");
        const name = isEmail ? text.split("@")[0] : text;
        const email = isEmail ? text : "";
        addAttendeeToWidget(widget, { contactId: 0, name, email });
    }

    function handleAttendeeDocumentClick(e) {
        const addBtn = e.target.closest(".engine-add-attendee-btn");
        if (addBtn) {
            e.preventDefault();
            const widget = addBtn.closest(".engine-attendees-widget");
            const searchInp = widget?.querySelector(".engine-attendee-search-input");
            if (searchInp) addAttendeeFromRawInput(widget, searchInp.value);
            return;
        }

        const suggestItem = e.target.closest(".engine-attendee-suggest-item");
        if (suggestItem) {
            e.preventDefault();
            const widget = suggestItem.closest(".engine-attendees-widget");
            if (widget) {
                addAttendeeToWidget(widget, {
                    contactId: suggestItem.dataset.contactId,
                    name: suggestItem.dataset.name,
                    email: suggestItem.dataset.email,
                });
            }
            return;
        }

        const removeBtn = e.target.closest(".engine-remove-attendee-btn");
        if (removeBtn) {
            e.preventDefault();
            removeBtn.closest(".engine-attendee-item")?.remove();
            const widget = removeBtn.closest(".engine-attendees-widget");
            if (widget) syncAttendeesWidget(widget);
            return;
        }

        if (!e.target.closest(".engine-attendees-widget")) {
            document.querySelectorAll(".engine-attendee-autocomplete-menu").forEach((m) => {
                m.classList.add("d-none");
            });
        }
    }

    function registerScopedKeydown(scopeId, handler) {
        if (globalThis.AmmonlyKeyboardManager?.registerScoped) {
            globalThis.AmmonlyKeyboardManager.registerScoped(scopeId, handler);
            return;
        }
        const docRef = globalThis.document;
        docRef?.addEventListener?.("keydown", handler);
    }

    function initAttendeesListeners() {
        document.addEventListener("click", handleAttendeeDocumentClick);

        registerScopedKeydown("engine_uitype_attendees", function (e) {
            const searchInp = e.target?.closest?.(".engine-attendee-search-input");
            if (!searchInp || e.key !== "Enter") return;
            e.preventDefault();
            e.stopPropagation();
            addAttendeeFromRawInput(searchInp.closest(".engine-attendees-widget"), searchInp.value);
        });

        let attendeeSearchTimer = null;
        document.addEventListener("input", function (e) {
            const searchInp = e.target.closest(".engine-attendee-search-input");
            if (!searchInp) return;
            const widget = searchInp.closest(".engine-attendees-widget");
            const menu = widget ? widget.querySelector(".engine-attendee-autocomplete-menu") : null;
            if (!widget || !menu) return;

            const q = (searchInp.value || "").trim();
            if (attendeeSearchTimer) clearTimeout(attendeeSearchTimer);

            if (q.length < 2) {
                clearDomNode(menu);
                menu.classList.add("d-none");
                return;
            }

            attendeeSearchTimer = setTimeout(async () => {
                try {
                    const qParam = encodeURIComponent(q);
                    const url = `/api/v1/engine/calendar/relation-options?field_key=contact_id&query=${qParam}`;
                    const res = await globalThis.AmmonlyApiClient.raw(url, {
                        credentials: "same-origin",
                        headers: { Accept: "application/json" }
                    });
                    if (!res.ok) return;
                    const data = await res.json();
                    const options = Array.isArray(data) ? data : (data.options || []);

                    if (options.length === 0) {
                        dom.setChildren(menu, [
                            dom.el("div", "p-2 text-secondary small fst-italic", ["No matches found"]),
                        ]);
                        menu.classList.remove("d-none");
                        return;
                    }

                    clearDomNode(menu);
                    options.forEach((opt) => {
                        const optName = String(opt.label || opt.text || opt.name || `${__t("Contact #")}${opt.value}`);
                        const optEmail = String(opt.email || "");
                        const optId = opt.value || opt.id || 0;
                        const initial = optName.slice(0, 1).toUpperCase();
                        const optEmailNode = optEmail
                            ? dom.el("span", "text-secondary small font-monospace text-truncate", [optEmail])
                            : null;

                        const btn = document.createElement("button");
                        btn.type = "button";
                        btn.className = "dropdown-item d-flex align-items-center gap-2 p-1.5 " +
                            "engine-attendee-suggest-item";
                        btn.dataset.contactId = String(optId);
                        btn.dataset.name = optName;
                        btn.dataset.email = optEmail;
                        dom.setChildren(btn, [
                            dom.el(
                                "span",
                                "avatar avatar-xs rounded-circle bg-primary-subtle text-primary flex-shrink-0",
                                [initial]
                            ),
                            dom.el("div", "d-flex flex-column text-truncate", [
                                dom.el("span", "small fw-semibold text-truncate", [optName]),
                                optEmailNode,
                            ]),
                        ]);
                        menu.appendChild(btn);
                    });
                    menu.classList.remove("d-none");
                } catch (err) {
                    console.error("[AmmonlyAttendees] Autocomplete error:", err);
                }
            }, 250);
        });

        document.addEventListener("change", function (e) {
            const widget = e.target.closest(".engine-attendees-widget");
            if (widget && e.target.classList.contains("engine-perm-check")) {
                syncAttendeesWidget(widget);
            }
        });
    }

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", initAttendeesListeners);
    } else {
        initAttendeesListeners();
    }

    root.AmmonlyAttendeesUiType = {
        syncAttendeesWidget,
        addAttendeeToWidget
    };
})(globalThis);
