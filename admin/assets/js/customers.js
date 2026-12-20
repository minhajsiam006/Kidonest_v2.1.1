(() => {
  const body = document.body;
  const mobileMenuToggle = document.getElementById("mobileMenuToggle");
  const mobileScrim = document.getElementById("mobileScrim");
  const sidebarToggle = document.getElementById("sidebarToggle");
  const notificationToggle = document.getElementById("notificationToggle");
  const profileToggle = document.getElementById("profileToggle");
  const notificationMenu = document.getElementById("notificationMenu");
  const profileMenu = document.getElementById("profileMenu");
  const popovers = [notificationMenu, profileMenu];
  const customerSearch = document.getElementById("customerSearch");
  const searchWrap = customerSearch.closest(".customers-global-search");
  const statusFilter = document.getElementById("customerStatusFilter");
  const sortControl = document.getElementById("customersSort");
  const tableBody = document.getElementById("customersTableBody");
  const pagination = document.getElementById("customersPagination");
  const detailsModal = document.getElementById("customerDetailsModal");
  const toastRegion = document.getElementById("toastRegion");
  const pageSize = 6;

  let customers = [];
  let summary = { totalCustomers: 0, activeCustomers: 0, inactiveCustomers: 0, lifetimeValue: 0 };
  let totalItems = 0;
  let totalPages = 1;
  let requestSequence = 0;
  let searchTimer = 0;
  let loadError = "";

  let currentPage = 1;
  let modalOpener = null;

  if (window.lucide) window.lucide.createIcons();

  const makeElement = (tagName, className, text) => {
    const element = document.createElement(tagName);
    if (className) element.className = className;
    if (text !== undefined) element.textContent = text;
    return element;
  };

  const makeIconButton = (action, label, icon) => {
    const button = makeElement("button", "product-action-button");
    button.type = "button";
    button.dataset.action = action;
    button.setAttribute("aria-label", label);
    button.title = label;
    const iconElement = makeElement("i");
    iconElement.setAttribute("data-lucide", icon);
    button.append(iconElement);
    return button;
  };

  const formatMoney = (value) => `৳${Number(value || 0).toLocaleString("en-BD", { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
  const formatDate = (dateString) => new Date(`${dateString}T00:00:00`).toLocaleDateString("en-US", { month: "short", day: "numeric", year: "numeric" });
  const statusClass = (status) => status.toLowerCase();

  const showToast = (message) => {
    const toast = makeElement("div", "toast", message);
    toastRegion.append(toast);
    window.setTimeout(() => toast.remove(), 3200);
  };

  const apiRequest = async (path, options = {}) => {
    const response = await window.KidoNestAdminApi.request(path, {
      ...options,
      headers: {
        Accept: "application/json",
        ...(options.body ? { "Content-Type": "application/json" } : {}),
        ...(options.headers || {})
      }
    });
    const result = await response.json().catch(() => ({}));
    if (!response.ok || !result?.data) {
      throw new Error(result?.error?.message || "Customer data could not be loaded.");
    }
    return result.data;
  };

  const mapCustomer = (customer) => ({
    id: String(customer.id),
    name: customer.name,
    email: customer.email || "—",
    phone: customer.phone,
    orders: Number(customer.orderCount || 0),
    spent: Number(customer.totalSpent || 0),
    registered: String(customer.createdAt).slice(0, 10),
    status: customer.status === "active" ? "Active" : "Inactive",
    city: [customer.district, customer.area].filter(Boolean).join(", "),
    history: (customer.orders || []).map((order) => ({
      id: order.orderNumber,
      date: String(order.createdAt).slice(0, 10),
      items: `${order.itemCount} item${order.itemCount === 1 ? "" : "s"}`,
      total: Number(order.grandTotal || 0),
      status: order.status
    }))
  });

  const loadCustomers = async () => {
    const requestId = ++requestSequence;
    const query = new URLSearchParams({
      page: String(currentPage),
      limit: String(pageSize),
      q: customerSearch.value.trim(),
      status: statusFilter.value,
      sort: sortControl.value
    });
    loadError = "";
    try {
      const result = await apiRequest(`admin/customers?${query}`);
      if (requestId !== requestSequence) return;
      customers = (result.customers || []).map(mapCustomer);
      summary = result.summary || summary;
      totalItems = Number(result.pagination?.total || 0);
      totalPages = Math.max(1, Number(result.pagination?.totalPages || 1));
      render();
    } catch (error) {
      if (requestId !== requestSequence) return;
      customers = [];
      totalItems = 0;
      loadError = error.message || "Customer data could not be loaded.";
      render();
    }
  };

  const setPopover = (button, popover, open) => {
    popover.hidden = !open;
    button.setAttribute("aria-expanded", String(open));
  };

  const closePopovers = (except) => {
    popovers.forEach((popover) => {
      if (popover !== except && !popover.hidden) {
        popover.hidden = true;
        (popover === notificationMenu ? notificationToggle : profileToggle).setAttribute("aria-expanded", "false");
      }
    });
  };

  const closeMobileMenu = () => {
    body.classList.remove("mobile-menu-open");
    mobileMenuToggle.setAttribute("aria-expanded", "false");
    mobileMenuToggle.setAttribute("aria-label", "Open navigation menu");
  };

  const updateSummary = () => {
    document.getElementById("totalCustomersValue").textContent = String(summary.totalCustomers);
    document.getElementById("activeCustomersValue").textContent = String(summary.activeCustomers);
    document.getElementById("inactiveCustomersValue").textContent = String(summary.inactiveCustomers);
    document.getElementById("customerLifetimeValue").textContent = formatMoney(summary.lifetimeValue);
  };

  const getFilteredCustomers = () => {
    return customers;
  };

  const renderCustomerRow = (customer) => {
    const row = makeElement("tr");
    row.dataset.customerId = customer.id;
    const initials = customer.name.split(/\s+/).map((part) => part[0]).slice(0, 2).join("").toUpperCase();
    const tones = ["", "peach", "mint", "blue", "yellow", "rose"];
    const tone = tones[customers.indexOf(customer) % tones.length];

    row.append(makeElement("td", "customer-id", customer.id));
    const identityCell = makeElement("td");
    const identity = makeElement("div", "customer-table-cell");
    identity.append(makeElement("span", `customer-table-avatar ${tone}`, initials));
    const copy = makeElement("span", "customer-table-copy");
    copy.append(makeElement("strong", "", customer.name));
    identity.append(copy);
    identityCell.append(identity);
    row.append(identityCell, makeElement("td", "", customer.email), makeElement("td", "", customer.phone), makeElement("td", "", String(customer.orders)), makeElement("td", "customer-order-total", formatMoney(customer.spent)), makeElement("td", "", formatDate(customer.registered)));

    const statusCell = makeElement("td");
    const statusButton = makeElement("button", `customer-status-toggle status-${statusClass(customer.status)}`, customer.status);
    statusButton.type = "button";
    statusButton.dataset.action = "toggle-status";
    statusButton.dataset.customerId = customer.id;
    statusButton.setAttribute("aria-label", `Set ${customer.name} to ${customer.status === "Active" ? "inactive" : "active"}`);
    statusCell.append(statusButton);
    row.append(statusCell);

    const actionsCell = makeElement("td");
    const actions = makeElement("span", "customer-actions");
    actions.append(makeIconButton("view", `View ${customer.name}`, "eye"));
    actionsCell.append(actions);
    row.append(actionsCell);
    return row;
  };

  const renderPagination = (totalItems, totalPages) => {
    pagination.replaceChildren();
    const addButton = (label, page, disabled, ariaLabel) => {
      const button = makeElement("button", "pagination-button", label);
      button.type = "button";
      button.disabled = disabled;
      button.setAttribute("aria-label", ariaLabel);
      if (page === currentPage && label !== "‹" && label !== "›") button.setAttribute("aria-current", "page");
      button.addEventListener("click", () => {
        currentPage = page;
        void loadCustomers();
      });
      pagination.append(button);
    };
    addButton("‹", Math.max(1, currentPage - 1), currentPage <= 1, "Previous page");
    for (let page = 1; page <= totalPages; page += 1) addButton(String(page), page, false, `Page ${page}`);
    addButton("›", Math.min(totalPages || 1, currentPage + 1), currentPage >= totalPages, "Next page");
    const start = totalItems ? (currentPage - 1) * pageSize + 1 : 0;
    const end = Math.min(currentPage * pageSize, totalItems);
    document.getElementById("customersPageCount").textContent = totalItems
      ? `Showing ${start}–${end} of ${totalItems} customers`
      : "No customers to show";
    if (window.lucide) window.lucide.createIcons({ nodes: [pagination] });
  };

  const render = () => {
    updateSummary();
    const filtered = getFilteredCustomers();
    currentPage = Math.min(currentPage, totalPages);
    const pageCustomers = filtered;
    document.getElementById("customersResultCount").textContent = String(totalItems);
    tableBody.replaceChildren();
    if (pageCustomers.length) {
      pageCustomers.forEach((customer) => tableBody.append(renderCustomerRow(customer)));
    } else {
      const row = makeElement("tr");
      const cell = makeElement("td");
      cell.colSpan = 9;
      const empty = makeElement("div", "customers-empty");
      empty.append(
        makeElement("strong", "", loadError ? "Customer data is unavailable" : "No customers match your search"),
        makeElement("p", "", loadError || "Try changing the status filter or search terms.")
      );
      if (!loadError) {
        const clearButton = makeElement("button", "secondary-button", "Clear filters");
        clearButton.type = "button";
        clearButton.dataset.action = "clear-filters";
        empty.append(clearButton);
      }
      cell.append(empty);
      row.append(cell);
      tableBody.append(row);
    }
    renderPagination(totalItems, totalPages);
    if (window.lucide) window.lucide.createIcons({ nodes: [tableBody] });
  };

  const openDetails = async (customer, opener) => {
    modalOpener = opener || document.activeElement;
    try {
      const result = await apiRequest(`admin/customers/${encodeURIComponent(customer.id)}`);
      customer = mapCustomer(result.customer);
    } catch (error) {
      showToast(error.message || "Customer details could not be loaded.");
      return;
    }
    document.getElementById("customerDetailsTitle").textContent = customer.name;
    document.getElementById("customerDetailsSubtitle").textContent = `${customer.id} · Joined ${formatDate(customer.registered)}`;
    const content = document.getElementById("customerDetailsContent");
    content.replaceChildren();

    const summary = makeElement("div", "customer-profile-summary");
    const initials = customer.name.split(/\s+/).map((part) => part[0]).slice(0, 2).join("").toUpperCase();
    const avatar = makeElement("span", "customer-profile-avatar", initials);
    const identity = makeElement("div");
    identity.append(makeElement("strong", "", customer.name), makeElement("small", "", `${customer.orders} order${customer.orders === 1 ? "" : "s"} · ${formatMoney(customer.spent)} total spent`));
    const status = makeElement("span", `customer-status-badge customer-profile-status status-${statusClass(customer.status)}`, customer.status);
    summary.append(avatar, identity, status);

    const detailsGrid = makeElement("div", "customer-details-grid");
    const contactCard = makeElement("section", "customer-detail-card");
    contactCard.append(makeElement("h3", "", "Contact information"));
    contactCard.append(makeElement("p", "", customer.email), makeElement("p", "", customer.phone));
    const accountCard = makeElement("section", "customer-detail-card");
    accountCard.append(makeElement("h3", "", "Account overview"));
    accountCard.append(makeElement("p", "", `Customer ID: ${customer.id}`), makeElement("p", "", `Registered: ${formatDate(customer.registered)}`), makeElement("p", "", `Location: ${customer.city}`));
    detailsGrid.append(contactCard, accountCard);

    const historySection = makeElement("section", "customer-history-section");
    historySection.append(makeElement("h3", "", "Order history"));
    if (customer.history.length) {
      const historyTable = makeElement("table", "customer-history-table");
      const head = document.createElement("thead");
      const headRow = document.createElement("tr");
      ["ORDER ID", "DATE", "ITEMS", "TOTAL", "STATUS"].forEach((label) => headRow.append(makeElement("th", "", label)));
      head.append(headRow);
      const tableRows = document.createElement("tbody");
      customer.history.forEach((order) => {
        const row = document.createElement("tr");
        row.append(makeElement("td", "customer-history-id", `#${order.id}`), makeElement("td", "", formatDate(order.date)), makeElement("td", "", order.items), makeElement("td", "", formatMoney(order.total)), makeElement("td", "", ""));
        const statusCell = row.lastElementChild;
        statusCell.append(makeElement("span", `customer-history-status status-${statusClass(order.status)}`, order.status));
        tableRows.append(row);
      });
      historyTable.append(head, tableRows);
      historySection.append(historyTable);
    } else {
      historySection.append(makeElement("p", "customer-history-empty", "No orders are linked to this customer yet."));
    }

    content.append(summary, detailsGrid, historySection);
    detailsModal.hidden = false;
    body.classList.add("modal-open");
    if (window.lucide) window.lucide.createIcons({ nodes: [detailsModal] });
    detailsModal.querySelector("[data-close-customer-details]").focus();
  };

  const closeDetails = () => {
    detailsModal.hidden = true;
    body.classList.remove("modal-open");
    if (modalOpener) modalOpener.focus();
  };

  sidebarToggle.addEventListener("click", () => {
    if (window.matchMedia("(max-width: 600px)").matches) {
      closeMobileMenu();
      return;
    }
    const collapsed = body.classList.toggle("sidebar-collapsed");
    sidebarToggle.setAttribute("aria-label", collapsed ? "Expand sidebar" : "Collapse sidebar");
    sidebarToggle.title = collapsed ? "Expand sidebar" : "Collapse sidebar";
  });
  mobileMenuToggle.addEventListener("click", () => {
    const open = body.classList.toggle("mobile-menu-open");
    mobileMenuToggle.setAttribute("aria-expanded", String(open));
    mobileMenuToggle.setAttribute("aria-label", open ? "Close navigation menu" : "Open navigation menu");
  });
  mobileScrim.addEventListener("click", closeMobileMenu);

  notificationToggle.addEventListener("click", (event) => {
    event.stopPropagation();
    const open = notificationMenu.hidden;
    closePopovers(notificationMenu);
    setPopover(notificationToggle, notificationMenu, open);
  });
  profileToggle.addEventListener("click", (event) => {
    event.stopPropagation();
    const open = profileMenu.hidden;
    closePopovers(profileMenu);
    setPopover(profileToggle, profileMenu, open);
  });
  document.addEventListener("click", (event) => {
    if (!event.target.closest(".popover-wrap")) closePopovers();
  });
  document.addEventListener("keydown", (event) => {
    if ((event.metaKey || event.ctrlKey) && event.key.toLowerCase() === "k") {
      event.preventDefault();
      customerSearch.focus();
    }
    if (event.key === "Escape") {
      closePopovers();
      closeMobileMenu();
      if (!detailsModal.hidden) closeDetails();
      if (window.matchMedia("(max-width: 600px)").matches && !customerSearch.value.trim()) searchWrap.classList.remove("search-expanded");
    }
  });
  document.querySelectorAll(".placeholder-link").forEach((link) => {
    link.addEventListener("click", (event) => {
      event.preventDefault();
      showToast(`${link.dataset.module} is a visual placeholder in this preview.`);
      closeMobileMenu();
    });
  });
  document.querySelectorAll("[data-toast]").forEach((button) => {
    button.addEventListener("click", () => {
      showToast(button.dataset.toast);
      closePopovers();
    });
  });

  customerSearch.addEventListener("input", () => {
    currentPage = 1;
    window.clearTimeout(searchTimer);
    searchTimer = window.setTimeout(() => void loadCustomers(), 250);
  });
  searchWrap.addEventListener("click", (event) => {
    if (window.matchMedia("(max-width: 600px)").matches && !searchWrap.classList.contains("search-expanded")) {
      event.preventDefault();
      searchWrap.classList.add("search-expanded");
      customerSearch.focus();
    }
  });
  customerSearch.addEventListener("blur", () => {
    if (!customerSearch.value.trim()) searchWrap.classList.remove("search-expanded");
  });
  [statusFilter, sortControl].forEach((control) => {
    control.addEventListener("change", () => {
      currentPage = 1;
      void loadCustomers();
    });
  });

  tableBody.addEventListener("click", async (event) => {
    const actionButton = event.target.closest("[data-action]");
    if (!actionButton) return;
    const customer = customers.find((item) => item.id === actionButton.dataset.customerId || item.id === actionButton.closest("[data-customer-id]")?.dataset.customerId);
    if (actionButton.dataset.action === "clear-filters") {
      customerSearch.value = "";
      statusFilter.value = "";
      sortControl.value = "name-asc";
      currentPage = 1;
      void loadCustomers();
      return;
    }
    if (!customer) return;
    if (actionButton.dataset.action === "view") {
      void openDetails(customer, actionButton);
      return;
    }
    if (actionButton.dataset.action === "toggle-status") {
      const nextStatus = customer.status === "Active" ? "Inactive" : "Active";
      if (!window.confirm(`Set ${customer.name}'s status to ${nextStatus.toLowerCase()}?`)) return;
      actionButton.disabled = true;
      try {
        await apiRequest(`admin/customers/${encodeURIComponent(customer.id)}`, {
          method: "PATCH",
          body: JSON.stringify({ status: nextStatus.toLowerCase() })
        });
        showToast(`${customer.name} is now ${nextStatus.toLowerCase()}.`);
        await loadCustomers();
      } catch (error) {
        showToast(error.message || "Customer status could not be updated.");
        actionButton.disabled = false;
      }
    }
  });

  document.querySelectorAll("[data-close-customer-details]").forEach((button) => button.addEventListener("click", closeDetails));
  detailsModal.addEventListener("click", (event) => {
    if (event.target === detailsModal) closeDetails();
  });

  void loadCustomers();
})();
