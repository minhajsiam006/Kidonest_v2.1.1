(() => {
  const body = document.body;
  const sidebar = document.getElementById("sidebar");
  const mobileMenuToggle = document.getElementById("mobileMenuToggle");
  const mobileScrim = document.getElementById("mobileScrim");
  const sidebarToggle = document.getElementById("sidebarToggle");
  const notificationToggle = document.getElementById("notificationToggle");
  const profileToggle = document.getElementById("profileToggle");
  const notificationMenu = document.getElementById("notificationMenu");
  const profileMenu = document.getElementById("profileMenu");
  const popovers = [notificationMenu, profileMenu];
  const inventorySearch = document.getElementById("inventorySearch");
  const searchWrap = inventorySearch.closest(".inventory-global-search");
  const categoryFilter = document.getElementById("inventoryCategoryFilter");
  const statusFilter = document.getElementById("inventoryStatusFilter");
  const inventorySort = document.getElementById("inventorySort");
  const inventoryTableBody = document.getElementById("inventoryTableBody");
  const inventoryPagination = document.getElementById("inventoryPagination");
  const adjustmentModal = document.getElementById("adjustmentModal");
  const historyModal = document.getElementById("productHistoryModal");
  const adjustmentForm = document.getElementById("adjustmentForm");
  const adjustmentFeedback = document.getElementById("adjustmentFeedback");
  const adjustmentType = document.getElementById("adjustmentType");
  const adjustmentQuantity = document.getElementById("adjustmentQuantity");
  const toastRegion = document.getElementById("toastRegion");
  const pageSize = 10;
  let items = [];
  let currentPage = 1;
  let totalPages = 1;
  let currentItem = null;
  let modalOpener = null;
  let searchTimer = 0;
  let requestSequence = 0;

  if (window.lucide) window.lucide.createIcons();

  const makeElement = (tagName, className, text) => {
    const element = document.createElement(tagName);
    if (className) element.className = className;
    if (text !== undefined) element.textContent = text;
    return element;
  };

  const showToast = (message) => {
    const toast = makeElement("div", "toast", message);
    toastRegion.append(toast);
    window.setTimeout(() => toast.remove(), 3200);
  };

  const setPopover = (button, popover, open) => {
    popover.hidden = !open;
    button.setAttribute("aria-expanded", String(open));
  };

  const closePopovers = (except) => {
    popovers.forEach((popover) => {
      if (popover !== except && !popover.hidden) {
        popover.hidden = true;
        (popover === notificationMenu ? notificationToggle : profileToggle)
          .setAttribute("aria-expanded", "false");
      }
    });
  };

  const closeMobileMenu = () => {
    body.classList.remove("mobile-menu-open");
    mobileMenuToggle.setAttribute("aria-expanded", "false");
    mobileMenuToggle.setAttribute("aria-label", "Open navigation menu");
  };

  const formatMoney = (value) => `৳${new Intl.NumberFormat("en-BD", {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2
  }).format(Number(value || 0))}`;

  const formatDateTime = (dateString) => new Date(dateString).toLocaleString("en-BD", {
    dateStyle: "medium",
    timeStyle: "short"
  });

  const apiJson = async (path, options) => {
    const response = await window.KidoNestAdminApi.request(path, options);
    let result;
    try {
      result = await response.json();
    } catch {
      throw new Error("The server returned an unreadable response.");
    }
    if (!response.ok || !result?.data) {
      throw new Error(result?.error?.message || "The inventory request could not be completed.");
    }
    return result.data;
  };

  const setLoadingRow = (message) => {
    inventoryTableBody.replaceChildren();
    const row = makeElement("tr");
    const cell = makeElement("td");
    cell.colSpan = 7;
    cell.append(makeElement("div", "product-empty-state", message));
    row.append(cell);
    inventoryTableBody.append(row);
  };

  const stockLabel = (state) => ({
    "in-stock": "In stock",
    "low-stock": "Low stock",
    "out-of-stock": "Out of stock"
  }[state] || "Unknown");

  const renderItem = (item) => {
    const row = makeElement("tr");
    row.dataset.itemType = item.itemType;
    row.dataset.itemId = String(item.itemId);

    const productCell = makeElement("td");
    const productWrap = makeElement("div", "inventory-product");
    const placeholder = makeElement("span", "table-product-placeholder");
    const copy = makeElement("span", "inventory-product-copy");
    copy.append(makeElement("strong", "", item.productName));
    const description = [
      item.itemType === "variant" ? "Variant" : "Simple product",
      item.sizeLabel,
      item.colorName
    ].filter(Boolean).join(" · ");
    copy.append(makeElement("small", "", description));
    productWrap.append(placeholder, copy);
    productCell.append(productWrap);

    const skuCell = makeElement("td");
    skuCell.append(makeElement("span", "inventory-sku", item.sku));
    const categoryCell = makeElement("td", "inventory-category", item.categoryName);
    const stockCell = makeElement("td");
    stockCell.append(
      makeElement("span", "inventory-stock", String(item.stock)),
      makeElement("span", "inventory-stock-unit", "units")
    );
    const thresholdCell = makeElement("td", "inventory-threshold", String(item.lowStockThreshold));
    const statusCell = makeElement("td");
    statusCell.append(makeElement(
      "span",
      `stock-status ${item.stockStatus}`,
      stockLabel(item.stockStatus)
    ));

    const actionsCell = makeElement("td");
    const actions = makeElement("span", "inventory-actions");
    const adjustButton = makeElement("button", "product-action-button adjust-action");
    adjustButton.type = "button";
    adjustButton.dataset.action = "adjust";
    adjustButton.setAttribute("aria-label", `Adjust stock for ${item.productName} (${item.sku})`);
    adjustButton.title = "Adjust stock";
    const adjustIcon = makeElement("i");
    adjustIcon.setAttribute("data-lucide", "sliders-horizontal");
    adjustButton.append(adjustIcon, makeElement("span", "", "Adjust"));
    const historyButton = makeElement("button", "product-action-button");
    historyButton.type = "button";
    historyButton.dataset.action = "history";
    historyButton.setAttribute("aria-label", `View stock history for ${item.sku}`);
    historyButton.title = "View stock history";
    const historyIcon = makeElement("i");
    historyIcon.setAttribute("data-lucide", "history");
    historyButton.append(historyIcon);
    actions.append(adjustButton, historyButton);
    actionsCell.append(actions);
    row.append(productCell, skuCell, categoryCell, stockCell, thresholdCell, statusCell, actionsCell);
    return row;
  };

  const renderPagination = (pagination) => {
    inventoryPagination.replaceChildren();
    const addButton = (label, page, disabled, ariaLabel) => {
      const button = makeElement("button", "pagination-button", label);
      button.type = "button";
      button.disabled = disabled;
      button.setAttribute("aria-label", ariaLabel);
      if (page === currentPage && label !== "‹" && label !== "›") {
        button.setAttribute("aria-current", "page");
      }
      button.addEventListener("click", () => {
        currentPage = page;
        loadInventory();
      });
      inventoryPagination.append(button);
    };
    addButton("‹", Math.max(1, currentPage - 1), currentPage <= 1, "Previous page");
    const first = Math.max(1, currentPage - 2);
    const last = Math.min(totalPages, first + 4);
    for (let page = first; page <= last; page += 1) {
      addButton(String(page), page, page === currentPage, `Page ${page}`);
    }
    addButton("›", Math.min(totalPages, currentPage + 1), currentPage >= totalPages, "Next page");
    document.getElementById("inventoryPageCount").textContent =
      pagination.total === 0
        ? "No inventory items found"
        : `Showing ${(currentPage - 1) * pageSize + 1}–${Math.min(
          currentPage * pageSize,
          pagination.total
        )} of ${pagination.total}`;
  };

  const render = (data) => {
    items = data.items || [];
    const summary = data.summary || {};
    document.getElementById("totalStockValue").textContent =
      Number(summary.totalStock || 0).toLocaleString("en-BD");
    document.getElementById("lowStockValue").textContent = String(summary.lowStock || 0);
    document.getElementById("outOfStockValue").textContent = String(summary.outOfStock || 0);
    document.getElementById("inventoryValue").textContent = formatMoney(summary.inventoryValue);
    document.getElementById("inventoryResultCount").textContent =
      Number(data.pagination?.total || 0).toLocaleString("en-BD");
    currentPage = Number(data.pagination?.page || 1);
    totalPages = Math.max(1, Number(data.pagination?.totalPages || 1));
    inventoryTableBody.replaceChildren();
    if (items.length === 0) {
      setLoadingRow("No inventory matches these filters.");
    } else {
      items.forEach((item) => inventoryTableBody.append(renderItem(item)));
    }
    renderPagination(data.pagination || { total: 0 });
    if (window.lucide) window.lucide.createIcons({ nodes: [inventoryTableBody] });
  };

  const loadInventory = async () => {
    const requestId = ++requestSequence;
    const query = new URLSearchParams({
      page: String(currentPage),
      limit: String(pageSize),
      q: inventorySearch.value.trim(),
      category: categoryFilter.value,
      status: statusFilter.value,
      sort: inventorySort.value
    });
    inventoryTableBody.setAttribute("aria-busy", "true");
    try {
      const data = await apiJson(`admin/inventory?${query}`);
      if (requestId === requestSequence) render(data);
    } catch (error) {
      if (requestId !== requestSequence) return;
      setLoadingRow(error.message || "Inventory could not be loaded.");
      document.getElementById("inventoryPageCount").textContent = "";
      inventoryPagination.replaceChildren();
      showToast(error.message || "Inventory could not be loaded.");
    } finally {
      if (requestId === requestSequence) inventoryTableBody.removeAttribute("aria-busy");
    }
  };

  const loadCategories = async () => {
    const categories = [];
    let page = 1;
    let totalPages = 1;
    do {
      const result = await apiJson(`admin/categories?page=${page}&limit=100`);
      categories.push(...(result.categories || []));
      totalPages = Number(result.pagination?.totalPages || 1);
      page += 1;
    } while (page <= totalPages);
    categories.forEach((category) => {
      categoryFilter.add(new Option(category.name, category.slug));
    });
  };

  const loadRecentMovements = async () => {
    const result = await apiJson("admin/inventory/movements?page=1&limit=8");
    renderMovements(result.movements || [], document.getElementById("movementHistoryBody"));
    document.getElementById("movementCount").textContent =
      `${result.pagination?.total || 0} movements`;
  };

  const renderMovements = (movements, target) => {
    target.replaceChildren();
    if (!movements.length) {
      const row = makeElement("tr");
      const cell = makeElement("td", "", "No stock movements recorded.");
      cell.colSpan = 5;
      row.append(cell);
      target.append(row);
      return;
    }
    movements.forEach((movement) => {
      const row = makeElement("tr");
      const date = makeElement("td", "", formatDateTime(movement.createdAt));
      const product = makeElement("td");
      product.append(
        makeElement("strong", "movement-product-name", movement.productName),
        makeElement("small", "movement-product-sku", movement.sku)
      );
      const type = makeElement("td");
      type.append(makeElement(
        "span",
        `movement-type ${movement.type.toLowerCase()}`,
        movement.type
      ));
      const change = movement.quantityChange > 0
        ? `+${movement.quantityChange}`
        : String(movement.quantityChange);
      const changeCell = makeElement("td", "movement-change", change);
      const description = [movement.reason, movement.reference, movement.note]
        .filter(Boolean).join(" · ");
      const reason = makeElement("td", "movement-note", description);
      row.append(date, product, type, changeCell, reason);
      target.append(row);
    });
  };

  const openAdjustment = (item, opener) => {
    currentItem = item;
    modalOpener = opener || document.activeElement;
    adjustmentForm.reset();
    adjustmentFeedback.textContent = "";
    document.getElementById("adjustmentProductSummary").replaceChildren(
      makeElement("strong", "", item.productName),
      makeElement("span", "", `${item.sku} · ${item.stock} units in stock`)
    );
    document.getElementById("adjustmentThreshold").value = item.lowStockThreshold;
    document.getElementById("adjustmentThreshold").dataset.initial =
      String(item.lowStockThreshold);
    document.getElementById("adjustmentQuantity").value = "";
    document.getElementById("newStockPreview").textContent = "Enter a quantity to preview";
    adjustmentModal.hidden = false;
    body.classList.add("modal-open");
    if (window.lucide) window.lucide.createIcons({ nodes: [adjustmentModal] });
    adjustmentQuantity.focus();
  };

  const closeAdjustment = () => {
    adjustmentModal.hidden = true;
    body.classList.remove("modal-open");
    currentItem = null;
    if (modalOpener) modalOpener.focus();
  };

  const openHistory = async (item, opener) => {
    currentItem = item;
    modalOpener = opener || document.activeElement;
    document.getElementById("productHistoryTitle").textContent = "Movement history";
    document.getElementById("productHistorySubtitle").textContent =
      `${item.productName} · ${item.sku}`;
    const content = document.getElementById("productHistoryContent");
    content.replaceChildren(makeElement("p", "field-hint", "Loading movement history…"));
    historyModal.hidden = false;
    body.classList.add("modal-open");
    if (window.lucide) window.lucide.createIcons({ nodes: [historyModal] });
    try {
      const query = new URLSearchParams({
        itemType: item.itemType,
        itemId: String(item.itemId),
        page: "1",
        limit: "100"
      });
      const result = await apiJson(`admin/inventory/movements?${query}`);
      const table = makeElement("div", "history-table-scroll");
      const historyTable = makeElement("table", "movement-table");
      const head = makeElement("thead");
      const header = makeElement("tr");
      ["DATE", "MOVEMENT", "CHANGE", "BEFORE → AFTER", "REASON / NOTE", "ADMIN"]
        .forEach((label) => header.append(makeElement("th", "", label)));
      head.append(header);
      const historyBody = makeElement("tbody");
      if (!result.movements?.length) {
        const row = makeElement("tr");
        const cell = makeElement("td", "", "No stock movements recorded for this item.");
        cell.colSpan = 6;
        row.append(cell);
        historyBody.append(row);
      } else {
        result.movements.forEach((movement) => {
          const row = makeElement("tr");
          row.append(
            makeElement("td", "", formatDateTime(movement.createdAt)),
            makeElement("td", "", movement.type),
            makeElement("td", "movement-change", movement.quantityChange > 0
              ? `+${movement.quantityChange}`
              : String(movement.quantityChange)),
            makeElement("td", "", `${movement.beforeStock} → ${movement.afterStock}`),
            makeElement("td", "movement-note", [
              movement.reason,
              movement.reference,
              movement.note
            ].filter(Boolean).join(" · ")),
            makeElement("td", "", movement.actorName)
          );
          historyBody.append(row);
        });
      }
      historyTable.append(head, historyBody);
      table.append(historyTable);
      content.replaceChildren(table);
    } catch (error) {
      content.replaceChildren(makeElement(
        "p",
        "form-feedback",
        error.message || "Movement history could not be loaded."
      ));
    }
  };

  const closeHistory = () => {
    historyModal.hidden = true;
    body.classList.remove("modal-open");
    currentItem = null;
    if (modalOpener) modalOpener.focus();
  };

  const makeIdempotencyKey = () => {
    const bytes = window.crypto.getRandomValues(new Uint8Array(16));
    bytes[6] = (bytes[6] & 0x0f) | 0x40;
    bytes[8] = (bytes[8] & 0x3f) | 0x80;
    const hex = Array.from(bytes, (byte) => byte.toString(16).padStart(2, "0")).join("");
    return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`;
  };

  const previewStock = () => {
    if (!currentItem || adjustmentQuantity.value === "") {
      document.getElementById("newStockPreview").textContent = "Enter a quantity to preview";
      return;
    }
    const quantity = Number(adjustmentQuantity.value);
    let next = quantity;
    if (adjustmentType.value === "IN") next = currentItem.stock + quantity;
    if (adjustmentType.value === "OUT") next = currentItem.stock - quantity;
    const preview = document.getElementById("newStockPreview");
    if (!Number.isInteger(quantity) || quantity < 0 || next < 0 || next > 2147483647) {
      preview.textContent = "This adjustment is not valid";
      return;
    }
    preview.textContent = `${next.toLocaleString("en-BD")} units`;
  };

  const renderNav = () => {
    if (window.lucide) window.lucide.createIcons();
  };

  mobileMenuToggle.addEventListener("click", () => {
    const open = !body.classList.contains("mobile-menu-open");
    body.classList.toggle("mobile-menu-open", open);
    mobileMenuToggle.setAttribute("aria-expanded", String(open));
    mobileMenuToggle.setAttribute("aria-label", open ? "Close navigation menu" : "Open navigation menu");
  });
  mobileScrim.addEventListener("click", closeMobileMenu);
  sidebarToggle.addEventListener("click", () => body.classList.toggle("sidebar-collapsed"));
  notificationToggle.addEventListener("click", () => {
    const open = notificationMenu.hidden;
    closePopovers(notificationMenu);
    setPopover(notificationToggle, notificationMenu, open);
  });
  profileToggle.addEventListener("click", () => {
    const open = profileMenu.hidden;
    closePopovers(profileMenu);
    setPopover(profileToggle, profileMenu, open);
  });
  document.addEventListener("click", (event) => {
    if (!event.target.closest(".popover-wrap")) closePopovers();
  });
  document.querySelectorAll("[data-toast]").forEach((button) => {
    button.addEventListener("click", () => {
      showToast(button.dataset.toast);
      closePopovers();
    });
  });
  document.querySelectorAll("[data-close-adjustment]").forEach((button) => {
    button.addEventListener("click", closeAdjustment);
  });
  document.querySelectorAll("[data-close-history]").forEach((button) => {
    button.addEventListener("click", closeHistory);
  });
  adjustmentModal.addEventListener("click", (event) => {
    if (event.target === adjustmentModal) closeAdjustment();
  });
  historyModal.addEventListener("click", (event) => {
    if (event.target === historyModal) closeHistory();
  });
  inventoryTableBody.addEventListener("click", (event) => {
    const button = event.target.closest("[data-action]");
    if (!button) return;
    const row = button.closest("[data-item-type]");
    const item = items.find((entry) =>
      entry.itemType === row?.dataset.itemType
      && String(entry.itemId) === row?.dataset.itemId
    );
    if (!item) return;
    if (button.dataset.action === "adjust") openAdjustment(item, button);
    if (button.dataset.action === "history") openHistory(item, button);
  });
  inventorySearch.addEventListener("input", () => {
    currentPage = 1;
    window.clearTimeout(searchTimer);
    searchTimer = window.setTimeout(loadInventory, 250);
  });
  [categoryFilter, statusFilter, inventorySort].forEach((filter) => {
    filter.addEventListener("change", () => {
      currentPage = 1;
      loadInventory();
    });
  });
  adjustmentType.addEventListener("change", () => {
    const adjustment = adjustmentType.value === "ADJUSTMENT";
    document.getElementById("adjustmentQuantityLabel").textContent = adjustment
      ? "New stock level"
      : adjustmentType.value === "OUT" ? "Quantity to remove" : "Quantity to add";
    document.getElementById("adjustmentQuantityHint").textContent = adjustment
      ? "Enter the target stock level, including zero."
      : "Enter a whole number greater than zero.";
    adjustmentQuantity.min = adjustment ? "0" : "1";
    previewStock();
  });
  adjustmentQuantity.addEventListener("input", previewStock);
  adjustmentForm.addEventListener("submit", async (event) => {
    event.preventDefault();
    if (!currentItem || !adjustmentForm.reportValidity()) return;
    adjustmentFeedback.textContent = "";
    const thresholdField = document.getElementById("adjustmentThreshold");
    const payload = {
      itemType: currentItem.itemType,
      itemId: currentItem.itemId,
      type: adjustmentType.value,
      quantity: Number(adjustmentQuantity.value),
      reason: document.getElementById("adjustmentReason").value,
      reference: document.getElementById("adjustmentReference").value.trim(),
      note: document.getElementById("adjustmentNote").value.trim()
    };
    if (thresholdField.value !== ""
      && Number(thresholdField.value) !== Number(thresholdField.dataset.initial)) {
      payload.lowStockThreshold = Number(thresholdField.value);
    }
    const submit = adjustmentForm.querySelector('button[type="submit"]');
    submit.disabled = true;
    try {
      const data = await apiJson("admin/inventory/adjustments", {
        method: "POST",
        headers: {
          "Content-Type": "application/json",
          "Idempotency-Key": makeIdempotencyKey()
        },
        body: JSON.stringify(payload)
      });
      closeAdjustment();
      currentPage = 1;
      await Promise.all([loadInventory(), loadRecentMovements()]);
      showToast(data.replayed ? "This adjustment was already recorded." : "Inventory adjustment saved.");
    } catch (error) {
      adjustmentFeedback.textContent = error.message || "The inventory adjustment could not be saved.";
    } finally {
      submit.disabled = false;
    }
  });
  window.addEventListener("keydown", (event) => {
    if (event.key === "Escape") {
      if (!adjustmentModal.hidden) closeAdjustment();
      else if (!historyModal.hidden) closeHistory();
      else closePopovers();
    }
    if ((event.metaKey || event.ctrlKey) && event.key.toLowerCase() === "k") {
      event.preventDefault();
      inventorySearch.focus();
    }
  });
  window.addEventListener("resize", () => {
    if (window.innerWidth > 600) closeMobileMenu();
  });
  sidebar.addEventListener("click", (event) => {
    if (event.target.closest(".nav-link.active")) closeMobileMenu();
  });

  const initialize = async () => {
    try {
      await loadCategories();
      await Promise.all([
        loadInventory(),
        loadRecentMovements().catch((error) => {
          showToast(error.message || "Movement history could not be loaded.");
        })
      ]);
    } catch (error) {
      showToast(error.message || "Inventory could not be initialized.");
      setLoadingRow(error.message || "Inventory could not be loaded.");
    }
  };

  renderNav();
  initialize();
})();
