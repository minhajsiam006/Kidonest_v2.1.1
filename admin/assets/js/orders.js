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
  const ordersSearch = document.getElementById("ordersSearch");
  const searchWrap = ordersSearch.closest(".orders-global-search");
  const orderStatusFilter = document.getElementById("orderStatusFilter");
  const paymentStatusFilter = document.getElementById("paymentStatusFilter");
  const ordersSort = document.getElementById("ordersSort");
  const ordersTableBody = document.getElementById("ordersTableBody");
  const ordersPagination = document.getElementById("ordersPagination");
  const detailsModal = document.getElementById("orderDetailsModal");
  const toastRegion = document.getElementById("toastRegion");
  const pageSize = 10;
  let orders = [];
  let summary = { total: 0, pending: 0, processing: 0, paidRevenue: 0 };
  let pagination = { page: 1, total: 0, totalPages: 0 };
  let currentPage = 1;
  let modalOpener = null;
  let searchTimer = null;

  if (window.lucide) window.lucide.createIcons();

  const makeElement = (tagName, className, text) => {
    const element = document.createElement(tagName);
    if (className) element.className = className;
    if (text !== undefined) element.textContent = text;
    return element;
  };

  const formatMoney = (value) => `৳${new Intl.NumberFormat("en-BD", {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2
  }).format(Number(value || 0))}`;

  const formatDate = (dateString) => new Date(dateString).toLocaleDateString("en-BD", {
    month: "short",
    day: "numeric",
    year: "numeric"
  });

  const slug = (value) => String(value || "").toLowerCase().replace(/\s+/g, "-");
  const titleCase = (value) => String(value || "").replace(/\b\w/g, (letter) => letter.toUpperCase());

  const apiRequest = async (path, options = {}) => {
    const response = await window.KidoNestAdminApi.request(path, options);
    const result = await response.json().catch(() => ({}));
    if (!response.ok || !result?.data) {
      throw new Error(result?.error?.message || "The order request could not be completed.");
    }
    return result.data;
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
    [[notificationMenu, notificationToggle], [profileMenu, profileToggle]].forEach(([popover, button]) => {
      if (popover !== except && !popover.hidden) {
        popover.hidden = true;
        button.setAttribute("aria-expanded", "false");
      }
    });
  };

  const closeMobileMenu = () => {
    body.classList.remove("mobile-menu-open");
    mobileMenuToggle.setAttribute("aria-expanded", "false");
    mobileMenuToggle.setAttribute("aria-label", "Open navigation menu");
  };

  const updateSummary = () => {
    document.getElementById("totalOrdersValue").textContent = Number(summary.total).toLocaleString("en-BD");
    document.getElementById("pendingOrdersValue").textContent = Number(summary.pending).toLocaleString("en-BD");
    document.getElementById("processingOrdersValue").textContent = Number(summary.processing).toLocaleString("en-BD");
    document.getElementById("paidRevenueValue").textContent = formatMoney(summary.paidRevenue);
  };

  const renderOrderRow = (order) => {
    const row = makeElement("tr");
    row.dataset.orderId = String(order.id);

    const numberCell = makeElement("td");
    numberCell.append(makeElement("span", "management-order-number", `#${order.orderNumber}`));
    const customerCell = makeElement("td");
    const customer = makeElement("div", "customer-order-cell");
    const initials = String(order.customer.name || "Customer").split(/\s+/).filter(Boolean)
      .slice(0, 2).map((part) => part[0].toUpperCase()).join("");
    customer.append(makeElement("span", "customer-order-avatar", initials));
    const customerCopy = makeElement("span", "customer-order-copy");
    customerCopy.append(
      makeElement("strong", "", order.customer.name || "Customer"),
      makeElement("small", "", order.customer.email || order.customer.phone || "")
    );
    customer.append(customerCopy);
    customerCell.append(customer);

    const itemCount = order.items.reduce((count, item) => count + Number(item.quantity || 0), 0);
    const paymentStatus = titleCase(order.paymentStatus);
    const status = titleCase(order.status);
    const paymentCell = makeElement("td");
    const methodKey = String(order.paymentMethod || "").toLowerCase().replace(/_/g, " ");
    const isCod = ["cod", "cash on delivery"].includes(methodKey);
    if (!isCod || slug(paymentStatus) === "refunded") {
      paymentCell.append(makeElement("span", `payment-badge payment-${slug(paymentStatus)}`, paymentStatus));
    } else {
      const paymentControl = makeElement(
        "select",
        `payment-status-select payment-${slug(paymentStatus)}`
      );
      paymentControl.dataset.orderPaymentStatusId = String(order.id);
      paymentControl.setAttribute("aria-label", `Update COD payment status for order ${order.orderNumber}`);
      ["Pending", "Paid"].forEach((value) => {
        const option = makeElement("option", "", value);
        option.value = value.toLowerCase();
        option.selected = value === paymentStatus;
        paymentControl.append(option);
      });
      paymentCell.append(paymentControl);
    }
    const statusSelect = makeElement("select", `order-status-select status-${slug(status)}`);
    statusSelect.dataset.orderStatusId = String(order.id);
    statusSelect.setAttribute("aria-label", `Update status for order ${order.orderNumber}`);
    ["Pending", "Processing", "Shipped", "Delivered", "Cancelled"].forEach((value) => {
      const option = makeElement("option", "", value);
      option.value = value.toLowerCase();
      option.selected = value === status;
      statusSelect.append(option);
    });
    const statusCell = makeElement("td");
    statusCell.append(statusSelect);
    const actions = makeElement("span", "order-actions");
    const view = makeElement("button", "product-action-button");
    view.type = "button";
    view.dataset.action = "view";
    view.setAttribute("aria-label", `View order ${order.orderNumber}`);
    view.title = "View order details";
    view.append(makeElement("i"));
    view.querySelector("i").setAttribute("data-lucide", "eye");
    const actionsCell = makeElement("td");
    actions.append(view);
    actionsCell.append(actions);

    row.append(
      numberCell,
      customerCell,
      makeElement("td", "order-date", formatDate(order.createdAt)),
      makeElement("td", "order-items-count", `${itemCount} item${itemCount === 1 ? "" : "s"}`),
      makeElement("td", "order-total", formatMoney(order.grandTotal)),
      paymentCell,
      statusCell,
      actionsCell
    );
    return row;
  };

  const renderPagination = () => {
    ordersPagination.replaceChildren();
    const totalPages = Number(pagination.totalPages || 0);
    const addButton = (label, page, disabled, ariaLabel) => {
      const button = makeElement("button", "pagination-button", label);
      button.type = "button";
      button.disabled = disabled;
      button.setAttribute("aria-label", ariaLabel);
      if (page === currentPage && label !== "‹" && label !== "›") button.setAttribute("aria-current", "page");
      button.addEventListener("click", () => {
        currentPage = page;
        loadOrders();
      });
      ordersPagination.append(button);
    };
    if (totalPages > 1) {
      addButton("‹", Math.max(1, currentPage - 1), currentPage <= 1, "Previous page");
      for (let page = 1; page <= totalPages; page += 1) addButton(String(page), page, false, `Page ${page}`);
      addButton("›", Math.min(totalPages, currentPage + 1), currentPage >= totalPages, "Next page");
    }
    const start = pagination.total ? (currentPage - 1) * pageSize + 1 : 0;
    const end = Math.min(currentPage * pageSize, pagination.total);
    document.getElementById("ordersPageCount").textContent = pagination.total
      ? `Showing ${start}–${end} of ${pagination.total} orders`
      : "No orders to show";
    document.getElementById("ordersResultCount").textContent = Number(pagination.total).toLocaleString("en-BD");
    if (window.lucide) window.lucide.createIcons({ nodes: [ordersPagination] });
  };

  const render = () => {
    updateSummary();
    ordersTableBody.replaceChildren();
    if (orders.length) {
      orders.forEach((order) => ordersTableBody.append(renderOrderRow(order)));
    } else {
      const row = makeElement("tr");
      const cell = makeElement("td");
      cell.colSpan = 8;
      const empty = makeElement("div", "orders-empty");
      empty.append(
        makeElement("strong", "", "No orders found"),
        makeElement("p", "", "Orders matching the selected filters will appear here.")
      );
      cell.append(empty);
      row.append(cell);
      ordersTableBody.append(row);
    }
    renderPagination();
    if (window.lucide) window.lucide.createIcons({ nodes: [ordersTableBody] });
  };

  const selectedSort = () => ({
    "date-desc": "date_desc",
    "date-asc": "date_asc",
    "total-desc": "total_desc",
    "total-asc": "total_asc",
    "customer-asc": "customer_asc"
  })[ordersSort.value] || "date_desc";

  const loadOrders = async () => {
    ordersTableBody.setAttribute("aria-busy", "true");
    const query = new URLSearchParams({
      page: String(currentPage),
      limit: String(pageSize),
      status: orderStatusFilter.value.toLowerCase(),
      payment_status: paymentStatusFilter.value.toLowerCase(),
      sort: selectedSort(),
      q: ordersSearch.value.trim()
    });
    try {
      const data = await apiRequest(`admin/orders?${query}`);
      orders = Array.isArray(data.orders) ? data.orders : [];
      summary = data.summary || summary;
      pagination = data.pagination || pagination;
      currentPage = Number(pagination.page || currentPage);
      render();
    } catch (error) {
      orders = [];
      pagination = { page: 1, total: 0, totalPages: 0 };
      render();
      showToast(error.message || "Orders could not be loaded.");
    } finally {
      ordersTableBody.removeAttribute("aria-busy");
    }
  };

  const appendDetailLine = (container, label, value, className) => {
    const line = makeElement("div", `order-total-line${className ? ` ${className}` : ""}`);
    line.append(makeElement("span", "", label), makeElement("strong", "", value));
    container.append(line);
  };

  const openDetails = (order, opener) => {
    modalOpener = opener || document.activeElement;
    const itemCount = order.items.reduce((sum, item) => sum + Number(item.quantity), 0);
    document.getElementById("orderDetailsTitle").textContent = `Order #${order.orderNumber}`;
    document.getElementById("orderDetailsSubtitle").textContent = `Placed ${formatDate(order.createdAt)} · ${itemCount} item${itemCount === 1 ? "" : "s"}`;
    const content = document.getElementById("orderDetailsContent");
    content.replaceChildren();

    const summaryBlock = makeElement("div", "order-details-summary");
    const orderCopy = makeElement("div");
    orderCopy.append(
      makeElement("strong", "", `Order #${order.orderNumber}`),
      makeElement("small", "", `Order date · ${formatDate(order.createdAt)}`)
    );
    const statuses = makeElement("div", "order-details-statuses");
    statuses.append(
      makeElement("span", `order-status-badge status-${slug(order.status)}`, titleCase(order.status)),
      makeElement("span", `payment-badge payment-${slug(order.paymentStatus)}`, titleCase(order.paymentStatus))
    );
    summaryBlock.append(orderCopy, statuses);

    const infoGrid = makeElement("div", "order-details-grid");
    const customerCard = makeElement("section", "order-detail-card");
    customerCard.append(makeElement("h3", "", "Customer information"));
    customerCard.append(
      makeElement("p", "", order.customer.name),
      makeElement("p", "", order.customer.email),
      makeElement("p", "", order.customer.phone)
    );
    const shipping = order.shipping;
    const addressCard = makeElement("section", "order-detail-card");
    addressCard.append(makeElement("h3", "", "Delivery address"));
    [
      shipping.addressLine1,
      [shipping.area, shipping.district].filter(Boolean).join(", "),
      shipping.postalCode,
      shipping.zoneName ? `Shipping zone: ${shipping.zoneName}` : ""
    ].filter(Boolean).forEach((line) => addressCard.append(makeElement("p", "", line)));
    infoGrid.append(customerCard, addressCard);

    const itemSection = makeElement("section", "order-items-section");
    itemSection.append(makeElement("h3", "", "Ordered products"));
    const itemTable = makeElement("table", "order-detail-items");
    const itemHead = document.createElement("thead");
    const itemHeadRow = document.createElement("tr");
    ["PRODUCT", "QTY", "PRICE", "TOTAL"].forEach((label) => itemHeadRow.append(makeElement("th", "", label)));
    itemHead.append(itemHeadRow);
    const itemBody = document.createElement("tbody");
    order.items.forEach((item) => {
      const row = document.createElement("tr");
      const product = makeElement("td");
      product.append(makeElement("span", "order-item-product", item.productName));
      row.append(
        product,
        makeElement("td", "", String(item.quantity)),
        makeElement("td", "", formatMoney(item.unitPrice)),
        makeElement("td", "", formatMoney(item.lineTotal))
      );
      itemBody.append(row);
    });
    itemTable.append(itemHead, itemBody);
    itemSection.append(itemTable);

    const detailGrid = makeElement("div", "order-details-grid");
    const paymentCard = makeElement("section", "order-detail-card");
    paymentCard.append(makeElement("h3", "", "Payment details"));
    const methodKey = String(order.paymentMethod).toLowerCase().replace(/_/g, " ");
    const methodName = ["cod", "cash on delivery"].includes(methodKey)
      ? "Cash on Delivery"
      : titleCase(methodKey);
    paymentCard.append(
      makeElement("p", "", `Method: ${methodName}`),
      makeElement("p", "", `Payment status: ${titleCase(order.paymentStatus)}`)
    );
    const totalsCard = makeElement("section", "order-detail-card");
    totalsCard.append(makeElement("h3", "", "Order totals"));
    const totalsList = makeElement("div", "order-totals");
    appendDetailLine(totalsList, "Subtotal", formatMoney(order.subtotal));
    appendDetailLine(totalsList, "Delivery", formatMoney(shipping.deliveryCharge));
    if (Number(order.discountTotal) > 0) {
      appendDetailLine(totalsList, `Discount${order.couponCode ? ` (${order.couponCode})` : ""}`, `−${formatMoney(order.discountTotal)}`, "discount");
    }
    appendDetailLine(totalsList, "Grand total", formatMoney(order.grandTotal), "grand-total");
    totalsCard.append(totalsList);
    detailGrid.append(paymentCard, totalsCard);

    content.append(summaryBlock, infoGrid, itemSection, detailGrid);
    if (Array.isArray(order.history) && order.history.length) {
      const history = makeElement("section", "order-items-section");
      history.append(makeElement("h3", "", "Status history"));
      order.history.forEach((entry) => {
        history.append(makeElement("p", "", `${titleCase(entry.status)} · ${formatDate(entry.createdAt)}`));
      });
      content.append(history);
    }
    detailsModal.hidden = false;
    body.classList.add("modal-open");
    if (window.lucide) window.lucide.createIcons({ nodes: [detailsModal] });
    detailsModal.querySelector("[data-close-order-details]").focus();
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
      ordersSearch.focus();
    }
    if (event.key === "Escape") {
      closePopovers();
      closeMobileMenu();
      if (!detailsModal.hidden) closeDetails();
      if (window.matchMedia("(max-width: 600px)").matches && !ordersSearch.value.trim()) searchWrap.classList.remove("search-expanded");
    }
  });

  ordersSearch.addEventListener("input", () => {
    window.clearTimeout(searchTimer);
    searchTimer = window.setTimeout(() => {
      currentPage = 1;
      loadOrders();
    }, 250);
  });
  searchWrap.addEventListener("click", (event) => {
    if (window.matchMedia("(max-width: 600px)").matches && !searchWrap.classList.contains("search-expanded")) {
      event.preventDefault();
      searchWrap.classList.add("search-expanded");
      ordersSearch.focus();
    }
  });
  ordersSearch.addEventListener("blur", () => {
    if (!ordersSearch.value.trim()) searchWrap.classList.remove("search-expanded");
  });
  [orderStatusFilter, paymentStatusFilter, ordersSort].forEach((control) => {
    control.addEventListener("change", () => {
      currentPage = 1;
      loadOrders();
    });
  });

  ordersTableBody.addEventListener("click", async (event) => {
    const actionButton = event.target.closest('[data-action="view"]');
    if (!actionButton) return;
    const row = actionButton.closest("[data-order-id]");
    if (!row) return;
    actionButton.disabled = true;
    try {
      const data = await apiRequest(`admin/orders/${encodeURIComponent(row.dataset.orderId)}`);
      if (!data.order) throw new Error("Order details were not returned.");
      openDetails(data.order, actionButton);
    } catch (error) {
      showToast(error.message || "Order details could not be loaded.");
    } finally {
      actionButton.disabled = false;
    }
  });

  ordersTableBody.addEventListener("change", async (event) => {
    const statusSelect = event.target.closest("[data-order-status-id]");
    if (!statusSelect) return;
    const order = orders.find((item) => String(item.id) === statusSelect.dataset.orderStatusId);
    if (!order) return;
    const previousStatus = String(order.status).toLowerCase();
    const nextStatus = statusSelect.value;
    if (nextStatus === previousStatus) return;
    if (!window.confirm(`Update order #${order.orderNumber} from ${titleCase(previousStatus)} to ${titleCase(nextStatus)}?`)) {
      statusSelect.value = previousStatus;
      return;
    }
    statusSelect.disabled = true;
    try {
      await apiRequest(`admin/orders/${encodeURIComponent(order.id)}`, {
        method: "PATCH",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({ status: nextStatus })
      });

      ordersTableBody.addEventListener("change", async (event) => {
        const paymentSelect = event.target.closest("[data-order-payment-status-id]");
        if (!paymentSelect) return;
        const order = orders.find((item) => String(item.id) === paymentSelect.dataset.orderPaymentStatusId);
        if (!order) return;
        const previousStatus = String(order.paymentStatus).toLowerCase();
        const nextStatus = paymentSelect.value;
        if (nextStatus === previousStatus) return;
        if (!window.confirm(`Mark order #${order.orderNumber} payment as ${titleCase(nextStatus)}?`)) {
          paymentSelect.value = previousStatus;
          return;
        }
        paymentSelect.disabled = true;
        try {
          await apiRequest(`admin/orders/${encodeURIComponent(order.id)}/payment`, {
            method: "PATCH",
            headers: { "Content-Type": "application/json" },
            body: JSON.stringify({ paymentStatus: nextStatus })
          });
          showToast(`Order #${order.orderNumber} payment marked ${nextStatus}.`);
          await loadOrders();
        } catch (error) {
          showToast(error.message || "COD payment status could not be updated.");
          paymentSelect.value = previousStatus;
          paymentSelect.disabled = false;
        }
      });
      showToast(`Order #${order.orderNumber} status updated.`);
      await loadOrders();
    } catch (error) {
      showToast(error.message || "Order status could not be updated.");
      statusSelect.value = previousStatus;
      statusSelect.disabled = false;
    }
  });

  document.querySelectorAll("[data-close-order-details]").forEach((button) => button.addEventListener("click", closeDetails));
  detailsModal.addEventListener("click", (event) => {
    if (event.target === detailsModal) closeDetails();
  });

  window.addEventListener("resize", () => {
    if (window.innerWidth > 600) closeMobileMenu();
  });
  if (sidebar) {
    sidebar.addEventListener("click", (event) => {
      if (event.target.closest(".nav-link.active")) closeMobileMenu();
    });
  }

  loadOrders();
})();
