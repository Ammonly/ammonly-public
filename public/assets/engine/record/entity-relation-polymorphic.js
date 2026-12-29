/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file entity-relation-polymorphic.js
 * @description Polymorphic relation module dropdown switching, cascading values, and auto-resize.
 * @module Record/RelationPolymorphic
 */

(function () {
    function updatePolymorphicButtonState(group, item, fieldKey) {
        const newMod = item.dataset.moduleName || '';
        const newLabel = item.dataset.moduleLabel || newMod;
        const allItems = group.querySelectorAll('.engine-polymorphic-module-item');
        allItems.forEach((btn) => {
            btn.classList.toggle('active', btn === item);
        });

        const btnText = group.querySelector('.engine-poly-btn-text');
        if (btnText) {
            btnText.textContent = newLabel;
        }

        const newIcon = item.dataset.moduleIcon || '';
        if (newIcon && fieldKey) {
            const polyIcon = document.getElementById(`poly-icon-${fieldKey}`);
            if (polyIcon) {
                polyIcon.className = `${newIcon} opacity-75 fs-4`;
            }
        }
    }

    function updatePolymorphicSelectTarget(group, newMod, fieldKey) {
        const selectEl = group.querySelector('.engine-entity-relation-select');
        if (selectEl) {
            selectEl.dataset.targetModule = newMod;
            const formMod = selectEl.closest('form')?.dataset.module
                || document.querySelector('[data-module]')?.dataset.module
                || 'work_time';
            const sourceMod = selectEl.dataset.sourceModule || formMod;
            const newUrl = `/api/v1/engine/${sourceMod}/relation-options?field_key=${fieldKey}&target_module=${newMod}`;
            selectEl.dataset.autocompleteUrl = newUrl;

            const ts = selectEl.tomselect || selectEl._tomSelectInstance;
            if (ts) {
                ts.clear();
                ts.clearOptions();
                ts.setTextboxValue('');
            } else {
                selectEl.value = '';
            }
        }

        const pickerBtn = group.querySelector('.btn-entity-relation-picker');
        if (pickerBtn) {
            pickerBtn.dataset.targetModule = newMod;
        }

        const createBtn = group.querySelector('.btn-entity-relation-create');
        if (createBtn) {
            createBtn.dataset.targetModule = newMod;
        }
        const createItem = group.querySelector('.js-poly-create-action-item');
        const activeBtn = group.querySelector(`.engine-polymorphic-module-item[data-module-name="${newMod}"]`);
        if (createItem && activeBtn && activeBtn.dataset.canCreate !== undefined) {
            createItem.classList.toggle('d-none', activeBtn.dataset.canCreate !== '1');
        }
    }

    function handlePolymorphicModuleSelect(item) {
        const group = item.closest('.engine-polymorphic-group');
        if (!group) return;

        const newMod = item.dataset.moduleName || '';
        const fieldKey = group.dataset.fieldKey || '';

        updatePolymorphicButtonState(group, item, fieldKey);

        const polyModInput = group.querySelector('.engine-polymorphic-module-select');
        if (polyModInput) {
            polyModInput.value = newMod;
        }

        updatePolymorphicSelectTarget(group, newMod, fieldKey);
        if (fieldKey === 'catalog_item_ref') {
            syncSoldItemTypeFromCatalogModule(group, newMod);
        }

        const hiddenInput = group.querySelector(`input[name="${fieldKey}"]`)
            || group.querySelector('input:not(.engine-polymorphic-module-select)[type="hidden"]');
        if (hiddenInput) {
            hiddenInput.value = '';
            hiddenInput.dispatchEvent(new Event('change', { bubbles: true }));
        }

        const dropdownToggle = group.querySelector('.dropdown-toggle');
        const DropdownApi = globalThis.bootstrap?.Dropdown
            || globalThis.tabler?.bootstrap?.Dropdown
            || globalThis.tabler?.Dropdown;
        if (dropdownToggle && DropdownApi) {
            const dd = DropdownApi.getInstance(dropdownToggle);
            if (dd) dd.hide();
        }
    }

    function handlePolymorphicModuleSearch(searchInput) {
        const menu = searchInput.closest('.engine-polymorphic-module-menu');
        if (!menu) return;
        const query = searchInput.value.trim().toLowerCase();
        const items = menu.querySelectorAll('.engine-polymorphic-module-item');

        items.forEach(item => {
            const label = (item.dataset.moduleLabel || item.textContent || '').toLowerCase();
            const matches = !query || label.includes(query);
            item.style.display = matches ? '' : 'none';
        });
    }

    function setPolymorphicGroupValue(group, targetModule, recordId, label) {
        if (!group || !targetModule || !recordId) return;
        const fieldKey = group.dataset.fieldKey || '';
        const moduleBtn = group.querySelector(
            `.engine-polymorphic-module-item[data-module-name="${targetModule}"]`
        );
        if (moduleBtn) {
            handlePolymorphicModuleSelect(moduleBtn);
        }

        const selectEl = group.querySelector('.engine-entity-relation-select');
        const hiddenInput = group.querySelector(`input[name="${fieldKey}"]`)
            || group.querySelector('input:not(.engine-polymorphic-module-select)[type="hidden"]');

        const displayLabel = label || `#${recordId}`;
        const ts = selectEl?.tomselect || selectEl?._tomSelectInstance;
        if (ts) {
            ts.addOption({ value: recordId, text: displayLabel, sublabel: '' });
            ts.setValue(recordId, true);
            ts.setTextboxValue('');
            ts.blur();
            ts.close();
        } else if (selectEl) {
            let opt = selectEl.querySelector(`option[value="${recordId}"]`);
            if (!opt) {
                opt = document.createElement('option');
                opt.value = recordId;
                opt.textContent = displayLabel;
                selectEl.appendChild(opt);
            }
            selectEl.value = recordId;
        }

        if (hiddenInput) {
            hiddenInput.value = `${targetModule}:${recordId}`;
            hiddenInput.dispatchEvent(new Event('change', { bubbles: true }));
        }
    }

    function fillCompanyFromId(companyId) {
        const partyGroup = document.querySelector(
            '.engine-polymorphic-group[data-field-key="related_party_ref"]'
        );
        if (!partyGroup || !companyId) return;
        globalThis.AmmonlyApiClient.raw(`/api/v1/engine/companies/${companyId}`, {
            headers: { 'Accept': 'application/json' }
        })
            .then(res => res.json())
            .then(res => {
                const rec = res.data?.record || res.data || {};
                const name = rec.company_name || rec.name || `#${companyId}`;
                setPolymorphicGroupValue(partyGroup, 'companies', companyId, name);
            })
            .catch(err => {
                console.warn('Failed to cascade company prefill', err);
            });
    }

    function fetchEngineRecordJson(apiMod, recordId) {
        return globalThis.AmmonlyApiClient.raw(`/api/v1/engine/${apiMod}/${recordId}`, {
            headers: { 'Accept': 'application/json' }
        })
            .then(res => res.json())
            .then(res => res.data?.record || res.data || {});
    }

    function cascadeProjectFromTask(projectId) {
        if (!projectId) return;
        const procGroup = document.querySelector('.engine-polymorphic-group[data-field-key="process_ref"]');
        fetchEngineRecordJson('projects', projectId)
            .then(prj => {
                const pName = prj.project_name || prj.name || `#${projectId}`;
                if (procGroup) {
                    setPolymorphicGroupValue(procGroup, 'projects', projectId, pName);
                }
                if (prj.company_id) {
                    fillCompanyFromId(prj.company_id);
                }
            })
            .catch(err => console.warn('Failed to cascade project', err));
    }

    function cascadeCompanyFromProjectRecord(prj) {
        if (prj?.company_id) {
            fillCompanyFromId(prj.company_id);
        }
    }

    function syncSoldItemTypeFromCatalogModule(sourceGroup, moduleName) {
        const form = sourceGroup?.closest('form') || document;
        const typeSelect = form.querySelector('[name="item_type"]');
        if (!typeSelect) return;
        const typeMap = { services: 'service', digitals: 'digital' };
        const mappedType = typeMap[moduleName] || 'product';
        if (typeSelect.value !== mappedType) {
            typeSelect.value = mappedType;
            if (typeSelect.tomselect) {
                typeSelect.tomselect.setValue(mappedType, true);
            }
            typeSelect.dispatchEvent(new Event('change', { bubbles: true }));
        }
    }

    function prefillSoldItemNameFromSelection(sourceGroup, recordId) {
        const form = sourceGroup?.closest('form') || document;
        const nameInput = form.querySelector('input[name="sold_item_name"]');
        if (!nameInput || nameInput.value.trim() !== '') return;
        const selectEl = sourceGroup.querySelector('.engine-entity-relation-select');
        const ts = selectEl?.tomselect || selectEl?._tomSelectInstance;
        const label = ts?.options?.[recordId]?.text
            || selectEl?.querySelector(`option[value="${recordId}"]`)?.textContent?.trim()
            || '';
        if (label && !label.startsWith('#')) {
            nameInput.value = label;
            nameInput.dispatchEvent(new Event('input', { bubbles: true }));
        }
    }

    function cascadePolymorphicClientFill(sourceGroup, moduleName, recordId) {
        if (!sourceGroup || !moduleName || !recordId) return;
        const fieldKey = sourceGroup.dataset.fieldKey || '';

        if (fieldKey === 'catalog_item_ref') {
            syncSoldItemTypeFromCatalogModule(sourceGroup, moduleName);
            prefillSoldItemNameFromSelection(sourceGroup, recordId);
            return;
        }

        if (fieldKey === 'subprocess_ref' && (moduleName === 'tasks' || moduleName === 'project_tasks')) {
            const apiMod = moduleName === 'tasks' ? 'project_tasks' : moduleName;
            fetchEngineRecordJson(apiMod, recordId)
                .then(task => cascadeProjectFromTask(task.project_id))
                .catch(err => console.warn('Failed to cascade task', err));
            return;
        }
        if (fieldKey === 'process_ref' && moduleName === 'projects') {
            fetchEngineRecordJson('projects', recordId)
                .then(cascadeCompanyFromProjectRecord)
                .catch(err => console.warn('Failed to cascade project to company', err));
        }
    }

    let sharedPolyResizeObserver = null;

    function initPolymorphicGroups(root = document) {
        if (!root || typeof root.querySelectorAll !== 'function') return;
        const polyGroups = root.querySelectorAll('.engine-polymorphic-group');
        if (polyGroups.length === 0) return;

        if (!sharedPolyResizeObserver && globalThis.ResizeObserver) {
            sharedPolyResizeObserver = new ResizeObserver(entries => {
                entries.forEach(entry => {
                    const width = entry.contentRect.width;
                    entry.target.classList.toggle('engine-poly-compact', width < 440);
                });
            });
        }

        polyGroups.forEach(group => {
            const width = group.getBoundingClientRect().width;
            group.classList.toggle('engine-poly-compact', width > 0 && width < 440);
            if (sharedPolyResizeObserver && group.dataset.polyObserved !== '1') {
                group.dataset.polyObserved = '1';
                sharedPolyResizeObserver.observe(group);
            }
        });
    }

    if (typeof document !== 'undefined' && typeof document.addEventListener === 'function') {
        document.addEventListener('htmx:beforeCleanupElement', event => {
            const elt = event?.detail?.elt || event?.target;
            if (!elt || !sharedPolyResizeObserver) return;
            if (elt === document.body) {
                sharedPolyResizeObserver.disconnect();
                sharedPolyResizeObserver = null;
                return;
            }
            const groups = [
                ...(elt.classList?.contains('engine-polymorphic-group') ? [elt] : []),
                ...(typeof elt.querySelectorAll === 'function'
                    ? elt.querySelectorAll('.engine-polymorphic-group')
                    : []),
            ];
            groups.forEach(g => {
                sharedPolyResizeObserver?.unobserve(g);
                delete g.dataset.polyObserved;
            });
        });
    }

    globalThis.AmmonlyRelationPolymorphic = {
        handlePolymorphicModuleSelect,
        handlePolymorphicModuleSearch,
        setPolymorphicGroupValue,
        cascadePolymorphicClientFill,
        initPolymorphicGroups
    };
})();
