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
  const dateRangeToggle = document.getElementById("dateRangeToggle");
  const dateRangeMenu = document.getElementById("dateRangeMenu");
  const dateRangeLabel = document.getElementById("dateRangeLabel");
  const searchInput = document.getElementById("globalSearch");
  let orderRows = [];
  const ordersTableBody = document.getElementById("ordersTableBody");
  const topProductsList = document.getElementById("topProductsList");
  const dashboardStatus = document.querySelector("[data-dashboard-status]");
  const emptySearch = document.getElementById("emptySearch");
  const visibleOrderCount = document.getElementById("visibleOrderCount");
  const toastRegion = document.getElementById("toastRegion");
  const popovers = [notificationMenu, profileMenu, dateRangeMenu];

  if (window.lucide) {
    window.lucide.createIcons();
  }

  const setPopover = (button, popover, open) => {
    popover.hidden = !open;
    button.setAttribute("aria-expanded", String(open));
  };

  const closePopovers = (except) => {
    popovers.forEach((popover) => {
      if (popover !== except && !popover.hidden) {
        popover.hidden = true;
        const button = {
          notificationMenu: notificationToggle,
          profileMenu: profileToggle,
          dateRangeMenu: dateRangeToggle
        }[popover.id];
        button.setAttribute("aria-expanded", "false");
      }
    });
  };

  const showToast = (message) => {
    const toast = document.createElement("div");
    toast.className = "toast";
    toast.textContent = message;
    toastRegion.append(toast);
    window.setTimeout(() => toast.remove(), 3200);
  };

  const makeElement = (tagName, className, text) => {
    const element = document.createElement(tagName);
    if (className) element.className = className;
    if (text !== undefined) element.textContent = text;
    return element;
  };

  const formatMoney = (value) => `৳${Number(value || 0).toLocaleString("en-BD", {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2
  })}`;

  const formatDate = (value) => new Date(value).toLocaleDateString("en-BD", {
    month: "short",
    day: "2-digit",
    year: "numeric"
  });

  const adminRequest = async (path) => {
    const response = await window.KidoNestAdminApi.request(path, {
      headers: { Accept: "application/json" }
    });
    const result = await response.json().catch(() => ({}));
    if (!response.ok || !result?.data) {
      throw new Error(result?.error?.message || "Dashboard data could not be loaded.");
    }
    return result.data;
  };

  const renderTopProducts = (products) => {
    topProductsList.replaceChildren();
    if (!products.length) {
      topProductsList.append(makeElement("p", "product-empty-state", "No sales recorded yet."));
      return;
    }
    products.forEach((product, index) => {
      const row = makeElement("div", "product-row");
      const marker = makeElement("span", `product-rank avatar-${["lilac", "peach", "mint", "blue"][index % 4]}`, String(index + 1));
      const info = makeElement("div", "product-info");
      info.append(
        makeElement("strong", "", product.name),
        makeElement("small", "", `${product.unitsSold} unit${product.unitsSold === 1 ? "" : "s"} sold`)
      );
      row.append(marker, info, makeElement("strong", "product-revenue", formatMoney(product.revenue)));
      topProductsList.append(row);
    });
  };

  const renderRecentOrders = (orders) => {
    ordersTableBody.replaceChildren();
    orders.forEach((order, index) => {
      const row = document.createElement("tr");
      const customerName = order.customerName || "Customer";
      const initials = customerName.split(/\s+/).filter(Boolean).slice(0, 2)
        .map((part) => part[0].toUpperCase()).join("");
      const status = String(order.status || "").toLowerCase();
      const productLabel = order.itemCount > 1
        ? `${order.firstProduct || "Order items"} + ${order.itemCount - 1} more`
        : (order.firstProduct || "—");
      row.dataset.search = `${order.orderNumber} ${customerName} ${productLabel} ${status}`.toLowerCase();
      row.append(makeElement("td", "", `#${order.orderNumber}`));
      const customerCell = makeElement("td");
      const customer = makeElement("span", "customer-cell");
      customer.append(
        makeElement("span", `customer-avatar avatar-${["lilac", "peach", "mint", "blue", "yellow"][index % 5]}`, initials),
        document.createTextNode(customerName)
      );
      customerCell.append(customer);
      row.append(customerCell);
      row.append(
        makeElement("td", "", formatDate(order.createdAt)),
        makeElement("td", "", productLabel),
        makeElement("td", "amount-cell", formatMoney(order.grandTotal))
      );
      const statusCell = makeElement("td");
      const badge = makeElement("span", `status-badge status-${status}`);
      badge.append(makeElement("span"));
      badge.append(document.createTextNode(status ? status[0].toUpperCase() + status.slice(1) : "Unknown"));
      statusCell.append(badge);
      row.append(statusCell);
      ordersTableBody.append(row);
    });
    orderRows = Array.from(ordersTableBody.querySelectorAll("tr"));
    visibleOrderCount.textContent = String(orderRows.length);
    applyOrderSearch();
  };

  const applyOrderSearch = () => {
    const query = searchInput.value.trim().toLowerCase();
    let visibleCount = 0;
    orderRows.forEach((row) => {
      const matches = !query || row.dataset.search.includes(query);
      row.hidden = !matches;
      if (matches) visibleCount += 1;
    });
    emptySearch.textContent = query ? "No recent orders match your search." : "No recent orders yet.";
    emptySearch.hidden = visibleCount > 0;
    visibleOrderCount.textContent = String(visibleCount);
  };

  const closeMobileMenu = () => {
    body.classList.remove("mobile-menu-open");
    mobileMenuToggle.setAttribute("aria-expanded", "false");
    mobileMenuToggle.setAttribute("aria-label", "Open navigation menu");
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

  dateRangeToggle.addEventListener("click", (event) => {
    event.stopPropagation();
    const open = dateRangeMenu.hidden;
    closePopovers(dateRangeMenu);
    setPopover(dateRangeToggle, dateRangeMenu, open);
  });

  document.addEventListener("click", (event) => {
    if (!event.target.closest(".popover-wrap") && !event.target.closest(".date-range-button") && !event.target.closest(".date-popover")) {
      closePopovers();
    }
  });

  document.addEventListener("keydown", (event) => {
    if ((event.metaKey || event.ctrlKey) && event.key.toLowerCase() === "k") {
      event.preventDefault();
      searchInput.focus();
    }
    if (event.key === "Escape") {
      closePopovers();
      closeMobileMenu();
    }
  });

  document.querySelectorAll(".placeholder-link").forEach((link) => {
    link.addEventListener("click", (event) => {
      event.preventDefault();
      showToast(`${link.dataset.module} is a visual placeholder in Phase 1.`);
      closeMobileMenu();
    });
  });

  document.querySelectorAll("[data-toast]").forEach((button) => {
    button.addEventListener("click", () => {
      showToast(button.dataset.toast);
      closePopovers();
    });
  });

  searchInput.addEventListener("input", () => {
    applyOrderSearch();
  });

  let salesChart = null;
  const renderChart = (sales) => {
    const canvas = document.getElementById("salesChart");
    document.getElementById("chartTotal").textContent = formatMoney(
      sales.reduce((total, point) => total + Number(point.revenue || 0), 0)
    );
    const fallback = canvas.parentElement.querySelector(".chart-fallback");
    if (!window.Chart) {
      if (!fallback) {
        canvas.insertAdjacentElement("afterend", makeElement("div", "chart-fallback", "The chart library is unavailable."));
      }
      canvas.hidden = true;
      return;
    }
    if (fallback) fallback.remove();
    canvas.hidden = false;
    if (salesChart) salesChart.destroy();

    const context = canvas.getContext("2d");
    const fill = context.createLinearGradient(0, 0, 0, 190);
    fill.addColorStop(0, "rgba(200, 118, 94, 0.18)");
    fill.addColorStop(1, "rgba(200, 118, 94, 0.015)");
    salesChart = new window.Chart(context, {
      type: "line",
      data: {
        labels: sales.map((point) => point.label),
        datasets: [{
          label: "Revenue",
          data: sales.map((point) => Number(point.revenue)),
          borderColor: "#c8765e",
          backgroundColor: fill,
          borderWidth: 2,
          fill: true,
          tension: 0.38,
          pointRadius: 0,
          pointHoverRadius: 4,
          pointHoverBackgroundColor: "#c8765e",
          pointHoverBorderColor: "#fff",
          pointHoverBorderWidth: 2
        }]
      },
      options: {
        responsive: true,
        maintainAspectRatio: false,
        interaction: { intersect: false, mode: "index" },
        plugins: {
          legend: { display: false },
          tooltip: {
            backgroundColor: "#302d2c",
            padding: 9,
            displayColors: false,
            titleFont: { family: "DM Sans", size: 9, weight: "500" },
            bodyFont: { family: "DM Sans", size: 10, weight: "700" },
            callbacks: { label: (contextItem) => ` ${formatMoney(contextItem.parsed.y)} revenue` }
          }
        },
        scales: {
          x: {
            grid: { display: false, drawTicks: false },
            border: { display: false },
            ticks: { color: "#a09da0", font: { family: "DM Sans", size: 8 }, maxRotation: 0, autoSkip: true, maxTicksLimit: 7, padding: 8 }
          },
          y: {
            beginAtZero: true,
            grid: { color: "#f1efed", drawTicks: false },
            border: { display: false, dash: [3, 4] },
            ticks: {
              color: "#a09da0",
              font: { family: "DM Sans", size: 8 },
              padding: 8,
              maxTicksLimit: 5,
              callback: (value) => `৳${Number(value) >= 1000 ? `${Number(value) / 1000}k` : value}`
            }
          }
        }
      }
    });
  };

  const loadDashboard = async (days) => {
    dashboardStatus.textContent = "Loading live store metrics…";
    try {
      const data = await adminRequest(`admin/dashboard?days=${days}`);
      const summary = data.summary;
      document.getElementById("dashboardSalesValue").textContent = formatMoney(summary.sales);
      document.getElementById("dashboardOrdersValue").textContent = Number(summary.orders).toLocaleString("en-BD");
      document.getElementById("dashboardProductsValue").textContent = Number(summary.products).toLocaleString("en-BD");
      document.getElementById("dashboardCategoriesValue").textContent = `${Number(summary.categories).toLocaleString("en-BD")} categories`;
      document.getElementById("dashboardCustomersValue").textContent = Number(summary.customers).toLocaleString("en-BD");
      document.getElementById("dashboardSalesPeriod").textContent = `Last ${days} days`;
      renderChart(data.sales);
      renderTopProducts(data.topProducts);
      renderRecentOrders(data.recentOrders);
      dashboardStatus.textContent = "Live store metrics loaded from the KidoNest database.";
      dashboardStatus.closest(".sample-notice").classList.remove("notice-error");
    } catch (error) {
      dashboardStatus.textContent = error.message || "Dashboard data could not be loaded.";
      dashboardStatus.closest(".sample-notice").classList.add("notice-error");
      showToast(dashboardStatus.textContent);
    }
  };

  dateRangeMenu.querySelectorAll("[data-range]").forEach((button) => {
    button.addEventListener("click", () => {
      const range = button.dataset.range;
      dateRangeLabel.textContent = button.textContent;
      setPopover(dateRangeToggle, dateRangeMenu, false);
      loadDashboard(range);
    });
  });

  document.getElementById("chartMetricToggle").hidden = true;
  loadDashboard(7);

  window.addEventListener("resize", () => {
    if (window.innerWidth > 600) closeMobileMenu();
  });

  if (sidebar) {
    sidebar.addEventListener("click", (event) => {
      if (event.target.closest(".nav-link.active")) closeMobileMenu();
    });
  }
})();
