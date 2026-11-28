/** @license For full copyright and license information, please see the LICENSE.md file. */
"use strict";

/**
 * Progressive enhancement for unified Storefront Customer Tickets (`/shop/account/tickets/create`).
 * Dynamically toggles category-specific return IBAN and RMA resolution fields without inline scripts.
 */
(function initShopCustomerTicketsForm() {
  function syncCategorySections(form) {
    const categorySelect = form.querySelector("[data-shop-ticket-category]");
    if (!categorySelect) {
      return;
    }
    const category = String(categorySelect.value || "other").toLowerCase();
    const returnBlock = form.querySelector("[data-shop-ticket-section='return']");
    const resolutionBlock = form.querySelector("[data-shop-ticket-section='resolution']");
    const orderHint = form.querySelector("[data-shop-ticket-order-hint]");

    if (returnBlock) {
      returnBlock.classList.toggle("d-none", category !== "return");
    }
    if (resolutionBlock) {
      const showResolution = category === "return" || category === "complaint";
      resolutionBlock.classList.toggle("d-none", !showResolution);
    }
    if (orderHint) {
      const needsOrder = category === "return" || category === "complaint" || category === "order_support";
      orderHint.classList.toggle("d-none", !needsOrder);
    }
  }

  function boot() {
    const form = document.querySelector("[data-shop-ticket-form]");
    if (!form) {
      return;
    }
    const categorySelect = form.querySelector("[data-shop-ticket-category]");
    if (categorySelect) {
      categorySelect.addEventListener("change", function onCategoryChange() {
        syncCategorySections(form);
      });
    }
    syncCategorySections(form);
  }

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", boot);
  } else {
    boot();
  }
})();
