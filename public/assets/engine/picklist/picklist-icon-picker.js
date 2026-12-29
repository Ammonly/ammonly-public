/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file picklist-icon-picker.js
 * @description Picklist Color Swatches and Icon Picker modal logic.
 * @module EnginePicklist/IconPicker
 */

(function () {
    function clearDomNode(n) {
        if (!n) return;
        if (globalThis.AmmonlyDom?.clear) globalThis.AmmonlyDom.clear(n);
        else if (n.replaceChildren) n.replaceChildren();
        else n.textContent = "";
    }
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const COLOR_PALETTE = [
        { name: 'primary',   label: 'Blue',       badgeClass: 'bg-primary-lt' },
        { name: 'success',   label: 'Green',      badgeClass: 'bg-success-lt' },
        { name: 'danger',    label: 'Red',        badgeClass: 'bg-danger-lt' },
        { name: 'warning',   label: 'Yellow',     badgeClass: 'bg-warning-lt' },
        { name: 'info',      label: 'Light blue', badgeClass: 'bg-info-lt' },
        { name: 'azure',     label: 'Azure',      badgeClass: 'bg-azure-lt' },
        { name: 'indigo',    label: 'Indigo',     badgeClass: 'bg-indigo-lt' },
        { name: 'purple',    label: 'Purple',     badgeClass: 'bg-purple-lt' },
        { name: 'pink',      label: 'Pink',       badgeClass: 'bg-pink-lt' },
        { name: 'teal',      label: 'Teal',       badgeClass: 'bg-teal-lt' },
        { name: 'orange',    label: 'Orange',     badgeClass: 'bg-orange-lt' },
        { name: 'secondary', label: 'Gray',       badgeClass: 'bg-secondary-lt' },
        { name: 'dark',      label: 'Dark',       badgeClass: 'bg-dark-lt' }
    ];

    function renderColorSwatches(onSelect) {
        const container = document.getElementById('val-color-swatches');
        if (!container) return;

        clearDomNode(container);
        const noneBtn = document.createElement('button');
        noneBtn.type = 'button';
        noneBtn.className = 'btn btn-outline-secondary btn-sm color-swatch active';
        noneBtn.dataset.color = '';
        noneBtn.textContent = 'None';
        noneBtn.addEventListener('click', () => selectColor('', onSelect));
        container.appendChild(noneBtn);

        COLOR_PALETTE.forEach(item => {
            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = `btn btn-sm color-swatch ${item.badgeClass} border`;
            btn.dataset.color = item.name;
            const dot = document.createElement('i');
            dot.className = 'bi bi-circle-fill';
            btn.appendChild(dot);
            btn.appendChild(document.createTextNode(' ' + item.name));
            btn.addEventListener('click', () => selectColor(item.name, onSelect));
            container.appendChild(btn);
        });
    }

    function selectColor(color, onSelect) {
        const colorInput = document.getElementById('val-modal-color');
        if (colorInput) {
            colorInput.value = color;
        }

        const swatches = document.querySelectorAll('.color-swatch');
        swatches.forEach(sw => {
            if (sw.dataset.color === color) {
                sw.classList.add('active', 'border-primary', 'shadow-sm');
            } else {
                sw.classList.remove('active', 'border-primary', 'shadow-sm');
            }
        });

        if (typeof onSelect === 'function') {
            onSelect();
        }
    }

    function selectIcon(iconClass, onSelect) {
        const iconInput = document.getElementById('val-modal-icon');
        const iconDisplay = document.getElementById('val-modal-icon-display');
        if (iconInput) {
            iconInput.value = iconClass;
        }
        if (iconDisplay) {
            iconDisplay.className = iconClass || 'bi bi-app';
        }

        const modalEl = document.getElementById('modal-picklist-icon-picker');
        if (modalEl && globalThis.bootstrap) {
            const modal = globalThis.bootstrap.Modal.getInstance(modalEl);
            if (modal) {
                modal.hide();
            }
        }

        if (typeof onSelect === 'function') {
            onSelect();
        }
    }

    function clearSelectedIcon(onSelect) {
        selectIcon('', onSelect);
    }

    function openIconPickerModal(onSelect) {
        const modalEl = document.getElementById('modal-picklist-icon-picker');
        if (!modalEl || !globalThis.bootstrap) {
            return;
        }

        renderIconGrid('', onSelect);
        const modal = new globalThis.bootstrap.Modal(modalEl);
        modal.show();
    }

    function renderIconGrid(filterText, onSelect) {
        const grid = document.getElementById('icon-picker-grid');
        if (!grid) return;

        const icons = globalThis.AMMONLY_BOOTSTRAP_ICONS || [];
        const filter = (filterText || '').toLowerCase().trim();
        const filtered = filter === ''
            ? icons.slice(0, 150)
            : icons.filter(i => i.value.toLowerCase().includes(filter) || i.text.toLowerCase().includes(filter));

        clearDomNode(grid);

        if (filtered.length === 0) {
            globalThis.AmmonlyDom.emptyState(grid, {
                message: __t("No icons found."),
                className: "col-12 text-center text-secondary py-4",
            });
            return;
        }

        filtered.forEach(icon => {
            const col = document.createElement('div');
            col.className = 'col-3 col-sm-2 col-md-2 text-center';

            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'btn btn-outline-secondary btn-sm w-100 p-2 d-flex flex-column align-items-center gap-1';
            btn.title = icon.value;
            btn.setAttribute('aria-label', icon.text || icon.value);
            const iconEl = document.createElement('i');
            iconEl.className = `${icon.value || ''} fs-3`;
            const labelEl = document.createElement('span');
            labelEl.className = 'small text-truncate w-100';
            labelEl.style.fontSize = '0.65rem';
            labelEl.textContent = icon.text || '';
            btn.append(iconEl, labelEl);
            btn.addEventListener('click', () => selectIcon(icon.value, onSelect));

            col.appendChild(btn);
            grid.appendChild(col);
        });
    }

    function getBadgeClass(color) {
        const found = COLOR_PALETTE.find(c => c.name === color);
        return found ? found.badgeClass : 'bg-secondary-lt';
    }

    globalThis.AmmonlyPicklistIconPicker = {
        COLOR_PALETTE,
        renderColorSwatches,
        selectColor,
        selectIcon,
        clearSelectedIcon,
        openIconPickerModal,
        renderIconGrid,
        getBadgeClass,
    };
})();
