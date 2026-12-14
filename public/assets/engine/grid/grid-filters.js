/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file grid-filters.js
 * @description Column filter inputs, debounce handlers, and TomSelect integrations for DataGrid.
 * @module EngineGrid/Filters
 */

(function () {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const prefixPath = (u) => (globalThis.AmmonlyUtils?.prefixPath ? globalThis.AmmonlyUtils.prefixPath(u) : u);
    /**
     * Creates a change handler callback for TomSelect elements in grid column filters.
     *
     * @param {Object} state Grid state.
     * @param {HTMLElement} el Select DOM element.
     * @param {Function} fetchFn Data fetch trigger function.
     * @returns {Function} Change handler callback.
     */
    function createTomSelectHandler(state, el, fetchFn) {
        return function (values) {
            const fieldKey = el.dataset.field;
            if (fieldKey) {
                state.filters[fieldKey] = Array.isArray(values) ? values.join(',') : String(values);
                state.page = 1;
                clearTimeout(el._debounceTimer);
                el._debounceTimer = setTimeout(() => {
                    fetchFn();
                }, 300);
            }
        };
    }

    /**
     * Initializes TomSelect plugin on multi-select engine dropdowns.
     *
     * @param {Object} state Grid state.
     * @param {Function} fetchFn Data fetch trigger function.
     * @returns {void}
     */
    function initTomSelects(state, fetchFn) {
        if (globalThis.TomSelect === undefined) {
            return;
        }

        const selector = 'select.engine-tom-select:not(.tomselected), select.engine-filter-select:not(.tomselected)';
        document.querySelectorAll(selector).forEach(el => {
            if (el?.tagName !== 'SELECT' || el.tomselect || el.classList.contains('tomselected')) {
                return;
            }
            try {
                el._ammonlyTomSelect = new globalThis.TomSelect(el, {
                    plugins: ['remove_button', 'clear_button'],
                    maxOptions: 500,
                    searchField: ['text', 'value'],
                    placeholder: el.dataset.placeholder || __t('Select...'),
                    optgroupHeaderClass: 'ts-optgroup-header fw-bold text-uppercase fs-7 text-secondary px-2 py-1',
                    onChange: createTomSelectHandler(state, el, fetchFn)
                });
            } catch (err) {
                console.warn('TomSelect initialization warning:', err);
            }
        });
    }

    /**
     * Loads remote user autocomplete options for TomSelect.
     *
     * @param {string} autocompleteUrl Remote API URL.
     * @param {string} query Search term.
     * @param {Function} callback Result callback.
     * @returns {Promise<void>}
     */
    async function loadRemoteUsers(autocompleteUrl, query, callback) {
        try {
            const res = await globalThis.AmmonlyApiClient.raw(
                `${autocompleteUrl}?q=${encodeURIComponent(query || '')}&limit=20`,
                { headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' } }
            );
            const json = await res.json();
            callback(json?.status && Array.isArray(json?.data) ? json.data : []);
        } catch {
            callback();
        }
    }

    /**
     * Initializes TomSelect controls inside a container (e.g. modals).
     *
     * @param {HTMLElement} container Parent DOM element.
     * @returns {void}
     */
    function initModalTomSelects(container) {
        if (globalThis.TomSelect === undefined) {
            return;
        }

        container.querySelectorAll('select.engine-tom-select:not(.tomselected)').forEach(el => {
            if (el?.tagName !== 'SELECT' || el.tomselect || el.classList.contains('tomselected')) {
                return;
            }
            try {
                const isRequired = el.required || el.hasAttribute('required') || el.dataset.required === '1';
                const selectPlugins = el.multiple ? ['remove_button'] : [];
                el._ammonlyTomSelect = new globalThis.TomSelect(el, {
                    dropdownParent: 'body',
                    plugins: selectPlugins,
                    maxOptions: 200,
                    placeholder: el.dataset.placeholder || __t('Select...'),
                    allowEmptyOption: !isRequired,
                });
            } catch (err) {
                console.warn('Modal TomSelect error:', err);
            }
        });

        container.querySelectorAll('select.engine-user-tomselect:not(.tomselected)').forEach(el => {
            if (el?.tagName !== 'SELECT' || el.tomselect || el.classList.contains('tomselected')) {
                return;
            }
            const autocompleteUrl = prefixPath(el.dataset.autocompleteUrl || '/api/v1/users/autocomplete');
            try {
                const isRequired = el.required || el.hasAttribute('required') || el.dataset.required === '1';
                let selectPlugins = ['clear_button'];
                if (el.multiple) {
                    selectPlugins = ['remove_button'];
                } else if (isRequired) {
                    selectPlugins = [];
                }
                el._ammonlyTomSelect = new globalThis.TomSelect(el, {
                    dropdownParent: 'body',
                    valueField: 'id',
                    labelField: 'username',
                    searchField: ['username', 'email'],
                    optgroups: [
                        { value: 'Superusers', label: __t('Superusers') },
                        { value: 'Administrators', label: __t('Administrators') }
                    ],
                    optgroupField: 'group',
                    plugins: selectPlugins,
                    maxOptions: 50,
                    placeholder: el.dataset.placeholder || __t('Select user...'),
                    allowEmptyOption: !isRequired,
                    loadThrottle: 250,
                    preload: 'focus',
                    load: function (query, callback) {
                        loadRemoteUsers(autocompleteUrl, query, callback);
                    },
                    render: {
                        optgroup_header: function (data, escape) {
                            const label = escape(data.label || data.value || '');
                            return '<div class="optgroup-header">' + label + '</div>';
                        },
                        option: function (data, escape) {
                            const rawVal = String(data.id || data.value || '');
                            const name = escape(data.username || data.label || data.text || '');
                            if (rawVal === '' || name === '' || name === '--' || name.startsWith('--')) {
                                return '<div class="d-none"></div>';
                            }
                            const email = data.email
                                ? '<span class="text-secondary small opacity-75">' + escape(data.email) + '</span>'
                                : '';
                            return '<div class="d-flex align-items-center justify-content-between px-2 py-1.5 gap-2">' +
                                '<div class="d-flex align-items-center gap-1.5 text-nowrap">' +
                                '<i class="bi bi-person-circle text-secondary" aria-hidden="true"></i>' +
                                '<span class="fw-medium text-body">' + name + '</span></div>' +
                                email + '</div>';
                        },
                        item: function (data, escape) {
                            const rawVal = String(data.id || data.value || '');
                            const label = escape(data.username || data.label || data.text || data.id || '');
                            if (rawVal === '' || !label || label === '--' || label.startsWith('--')) {
                                return '<div class="text-secondary opacity-75 text-nowrap">' +
                                    escape(el.dataset.placeholder || __t("Select...")) + '</div>';
                            }
                            const email = (!el.multiple && data.email)
                                ? ' <span class="text-secondary small opacity-75 ms-1">(' +
                                    escape(data.email) + ')</span>'
                                : '';
                            return '<div class="d-inline-flex align-items-center gap-1.5 text-nowrap">' +
                                '<i class="bi bi-person-circle text-primary" aria-hidden="true"></i>' +
                                '<span class="fw-medium text-body">' + label + '</span>' + email + '</div>';
                        }
                    }
                });
            } catch (err) {
                console.warn('Modal user TomSelect error:', err);
            }
        });

        const iconList = globalThis.AMMONLY_BOOTSTRAP_ICONS || [];
        container.querySelectorAll('select.engine-icon-select:not(.tomselected)').forEach(el => {
            if (el?.tagName !== 'SELECT' || el.tomselect || el.classList.contains('tomselected')) {
                return;
            }
            try {
                const isRequired = el.required || el.hasAttribute('required') || el.dataset.required === '1';
                const ts = new globalThis.TomSelect(el, {
                    valueField: 'value',
                    labelField: 'text',
                    searchField: ['text', 'value'],
                    create: function (input) {
                        const val = input.startsWith('bi ') ? input : ('bi bi-' + input.replace(/^bi-/, ''));
                        return {
                            value: val,
                            text: val.replace('bi ', '').replace('bi-', '').replaceAll('-', ' ')
                        };
                    },
                    plugins: isRequired ? [] : ['clear_button'],
                    maxOptions: 500,
                    placeholder: el.dataset.placeholder || __t('Select icon...'),
                    allowEmptyOption: !isRequired,
                    render: {
                        option: function (data, escape) {
                            return '<div class="d-flex align-items-center gap-2.5 py-1 px-1">' +
                                '<div class="d-flex align-items-center justify-content-center"' +
                                ' style="width: 28px; height: 28px;">' +
                                '<i class="' + escape(data.value) + ' fs-4" aria-hidden="true"></i></div>' +
                                '<span class="text-capitalize fw-normal">' + escape(data.text) + '</span>' +
                                '</div>';
                        },
                        item: function (data, escape) {
                            return '<div class="d-inline-flex align-items-center gap-2">' +
                                '<i class="' + escape(data.value) + ' text-primary fs-5" aria-hidden="true"></i>' +
                                '<span class="fw-medium text-capitalize">' + escape(data.text) + '</span>' +
                                '</div>';
                        }
                    }
                });

                if (iconList.length > 0) {
                    ts.addOptions(iconList);
                }
                if (el.value) {
                    ts.setValue(el.value, true);
                }
            } catch (err) {
                console.warn('Modal icon TomSelect error:', err);
            }
        });
    }

    globalThis.AmmonlyGridFilters = {
        createTomSelectHandler,
        initTomSelects,
        loadRemoteUsers,
        initModalTomSelects,
    };
})();
