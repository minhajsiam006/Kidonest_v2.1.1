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
  const couponSearch = document.getElementById("couponSearch");
  const searchWrap = couponSearch.closest(".coupons-global-search");
  const statusFilter = document.getElementById("couponStatusFilter");
  const typeFilter = document.getElementById("couponTypeFilter");
  const sortControl = document.getElementById("couponsSort");
  const tableBody = document.getElementById("couponsTableBody");
  const pagination = document.getElementById("couponsPagination");
  const modal = document.getElementById("couponModal");
  const form = document.getElementById("couponForm");
  const errorRegion = document.getElementById("couponFormError");
  const toastRegion = document.getElementById("toastRegion");
  const pageSize = 6;

  let coupons = [];
  let summary = { total: 0, active: 0, redemptions: 0, expiring: 0 };
  let totalItems = 0;
  let totalPages = 1;
  let requestSequence = 0;
  let searchTimer = 0;
  let loadError = "";
  let currentPage = 1;
  let editingCouponId = null;
  let modalOpener = null;

  if (window.lucide) window.lucide.createIcons();

  const makeElement = (tagName, className, text) => {
    const element = document.createElement(tagName);
    if (className) element.className = className;
    if (text !== undefined) element.textContent = text;
    return element;
  };

  const makeActionButton = (action, label, icon, extraClass = "") => {
    const button = makeElement("button", `product-action-button${extraClass ? ` ${extraClass}` : ""}`);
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
  const todayString = () => {
    const today = new Date();
    return `${today.getFullYear()}-${String(today.getMonth() + 1).padStart(2, "0")}-${String(today.getDate()).padStart(2, "0")}`;
  };
  const typeLabel = (type) => type === "percentage" ? "Percentage" : "Fixed amount";
  const valueLabel = (coupon) => coupon.type === "percentage" ? `${coupon.value}%` : formatMoney(coupon.value);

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
      throw new Error(result?.error?.message || "Coupon data could not be loaded.");
    }
    return result.data;
  };

  const mapCoupon = (coupon) => ({
    id: Number(coupon.id),
    code: coupon.code,
    type: coupon.discountType,
    value: Number(coupon.discountValue),
    minimum: Number(coupon.minimumSubtotal),
    usageLimit: Number(coupon.usageLimit || 0),
    usedCount: Number(coupon.usageCount || 0),
    startsAt: String(coupon.startsAt).slice(0, 10),
    expiry: String(coupon.expiresAt).slice(0, 10),
    status: coupon.status === "active" ? "Active" : "Inactive"
  });

  const loadCoupons = async () => {
    const requestId = ++requestSequence;
    const query = new URLSearchParams({
      page: String(currentPage),
      limit: String(pageSize),
      q: couponSearch.value.trim(),
      status: statusFilter.value.toLowerCase(),
      discountType: typeFilter.value,
      sort: sortControl.value
    });
    loadError = "";
    try {
      const result = await apiRequest(`admin/coupons?${query}`);
      if (requestId !== requestSequence) return;
      coupons = (result.coupons || []).map(mapCoupon);
      summary = result.summary || summary;
      totalItems = Number(result.pagination?.total || 0);
      totalPages = Math.max(1, Number(result.pagination?.totalPages || 1));
      render();
    } catch (error) {
      if (requestId !== requestSequence) return;
      coupons = [];
      totalItems = 0;
      loadError = error.message || "Coupon data could not be loaded.";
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
    document.getElementById("totalCouponsValue").textContent = String(summary.total);
    document.getElementById("activeCouponsValue").textContent = String(summary.active);
    document.getElementById("couponRedemptionsValue").textContent = String(summary.redemptions);
    document.getElementById("couponsExpiringValue").textContent = String(summary.expiring);
  };

  const getFilteredCoupons = () => {
    return coupons;
  };

  const renderCouponRow = (coupon) => {
    const row = makeElement("tr");
    row.dataset.couponId = String(coupon.id);
    row.append(
      makeElement("td", "", ""),
      makeElement("td", "coupon-type-label", typeLabel(coupon.type)),
      makeElement("td", "coupon-discount-value", valueLabel(coupon)),
      makeElement("td", "", coupon.minimum === 0 ? "No minimum" : formatMoney(coupon.minimum)),
      makeElement("td", "", coupon.usageLimit === 0 ? "Unlimited" : coupon.usageLimit.toLocaleString("en-US")),
      makeElement("td", "coupon-usage-count", coupon.usedCount.toLocaleString("en-US")),
      makeElement("td", "", formatDate(coupon.expiry))
    );
    row.firstElementChild.append(makeElement("span", "coupon-code", coupon.code));

    const statusCell = makeElement("td");
    const statusButton = makeElement("button", `coupon-status-toggle status-${coupon.status.toLowerCase()}`, coupon.status);
    statusButton.type = "button";
    statusButton.dataset.action = "toggle-status";
    statusButton.setAttribute("aria-label", `${coupon.status === "Active" ? "Deactivate" : "Activate"} coupon ${coupon.code}`);
    statusCell.append(statusButton);
    row.append(statusCell);

    const actionsCell = makeElement("td");
    const actions = makeElement("span", "coupon-actions");
    actions.append(
      makeActionButton("edit", `Edit coupon ${coupon.code}`, "pencil"),
      makeActionButton("delete", `Delete coupon ${coupon.code}`, "trash-2", "delete-coupon-button")
    );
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
        void loadCoupons();
      });
      pagination.append(button);
    };
    addButton("‹", Math.max(1, currentPage - 1), currentPage <= 1, "Previous page");
    for (let page = 1; page <= totalPages; page += 1) addButton(String(page), page, false, `Page ${page}`);
    addButton("›", Math.min(totalPages || 1, currentPage + 1), currentPage >= totalPages, "Next page");
    const start = totalItems ? (currentPage - 1) * pageSize + 1 : 0;
    const end = Math.min(currentPage * pageSize, totalItems);
    document.getElementById("couponsPageCount").textContent = totalItems
      ? `Showing ${start}–${end} of ${totalItems} coupons`
      : "No coupons to show";
    if (window.lucide) window.lucide.createIcons({ nodes: [pagination] });
  };

  const render = () => {
    updateSummary();
    const filtered = getFilteredCoupons();
    currentPage = Math.min(currentPage, totalPages);
    const pageCoupons = filtered;
    document.getElementById("couponsResultCount").textContent = String(totalItems);
    tableBody.replaceChildren();
    if (pageCoupons.length) {
      pageCoupons.forEach((coupon) => tableBody.append(renderCouponRow(coupon)));
    } else {
      const row = makeElement("tr");
      const cell = makeElement("td");
      cell.colSpan = 9;
      const empty = makeElement("div", "coupons-empty");
      empty.append(
        makeElement("strong", "", loadError ? "Coupon data is unavailable" : "No coupons match your search"),
        makeElement("p", "", loadError || "Try changing the filters or searching for another coupon code.")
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

  const setValueLabel = () => {
    const isPercentage = document.getElementById("couponType").value === "percentage";
    const label = document.getElementById("couponValueLabel");
    label.replaceChildren(document.createTextNode(`Discount value (${isPercentage ? "%" : "৳"}) `), makeElement("b", "", "*"));
    document.getElementById("couponValue").placeholder = isPercentage ? "15" : "10.00";
    document.getElementById("couponValue").max = isPercentage ? "100" : "";
  };

  const closeModal = () => {
    modal.hidden = true;
    body.classList.remove("modal-open");
    editingCouponId = null;
    errorRegion.hidden = true;
    form.reset();
    document.getElementById("couponUsedCount").value = "0";
    if (modalOpener) modalOpener.focus();
  };

  const openModal = (coupon, opener) => {
    editingCouponId = coupon ? coupon.id : null;
    modalOpener = opener || document.activeElement;
    errorRegion.hidden = true;
    form.reset();
    document.getElementById("couponModalTitle").textContent = coupon ? "Edit coupon" : "Add coupon";
    document.getElementById("couponModalSubtitle").textContent = coupon
      ? `Update the details for ${coupon.code}.`
      : "Configure a promotion for eligible customer orders.";
    document.getElementById("saveCouponButton").textContent = coupon ? "Save changes" : "Save coupon";
    document.getElementById("couponCode").value = coupon ? coupon.code : "";
    document.getElementById("couponType").value = coupon ? coupon.type : "percentage";
    document.getElementById("couponValue").value = coupon ? String(coupon.value) : "";
    document.getElementById("couponMinimum").value = coupon ? String(coupon.minimum) : "0";
    document.getElementById("couponUsageLimit").value = coupon ? String(coupon.usageLimit) : "0";
    document.getElementById("couponUsedCount").value = coupon ? String(coupon.usedCount) : "0";
    document.getElementById("couponExpiry").value = coupon ? coupon.expiry : "";
    document.getElementById("couponStatus").value = coupon ? coupon.status : "Active";
    setValueLabel();
    modal.hidden = false;
    body.classList.add("modal-open");
    if (window.lucide) window.lucide.createIcons({ nodes: [modal] });
    document.getElementById("couponCode").focus();
  };

  const validateCoupon = (coupon) => {
    const code = document.getElementById("couponCode").value.trim().toUpperCase();
    const type = document.getElementById("couponType").value;
    const value = Number(document.getElementById("couponValue").value);
    const minimum = Number(document.getElementById("couponMinimum").value || 0);
    const usageLimit = Number(document.getElementById("couponUsageLimit").value || 0);
    const usedCount = coupon ? coupon.usedCount : 0;
    const expiry = document.getElementById("couponExpiry").value;
    const status = document.getElementById("couponStatus").value;
    if (!/^[A-Z0-9][A-Z0-9_-]{2,19}$/.test(code)) return { error: "Enter a unique code with 3–20 letters, numbers, hyphens, or underscores." };
    if (coupons.some((item) => item.code === code && item.id !== coupon?.id)) return { error: "That coupon code is already in use." };
    if (!Number.isFinite(value) || value <= 0 || (type === "percentage" && value > 100)) return { error: type === "percentage" ? "Percentage discounts must be greater than 0 and no more than 100%." : "Enter a fixed discount greater than 0." };
    if (!Number.isFinite(minimum) || minimum < 0) return { error: "Minimum order amount cannot be negative." };
    if (!Number.isInteger(usageLimit) || usageLimit < 0) return { error: "Usage limit must be a whole number of 0 or more." };
    if (usageLimit > 0 && usageLimit < usedCount) return { error: "Usage limit cannot be lower than the coupon's used count." };
    if (!expiry || !/^\d{4}-\d{2}-\d{2}$/.test(expiry) || Number.isNaN(new Date(`${expiry}T00:00:00`).getTime())) return { error: "Choose a valid expiry date." };
    if (status === "Active" && expiry < todayString()) return { error: "An active coupon must expire today or later." };
    return { coupon: { code, type, value, minimum, usageLimit, usedCount, expiry, status } };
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
      couponSearch.focus();
    }
    if (event.key === "Escape") {
      closePopovers();
      closeMobileMenu();
      if (!modal.hidden) closeModal();
      if (window.matchMedia("(max-width: 600px)").matches && !couponSearch.value.trim()) searchWrap.classList.remove("search-expanded");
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

  couponSearch.addEventListener("input", () => {
    currentPage = 1;
    window.clearTimeout(searchTimer);
    searchTimer = window.setTimeout(() => void loadCoupons(), 250);
  });
  searchWrap.addEventListener("click", (event) => {
    if (window.matchMedia("(max-width: 600px)").matches && !searchWrap.classList.contains("search-expanded")) {
      event.preventDefault();
      searchWrap.classList.add("search-expanded");
      couponSearch.focus();
    }
  });
  couponSearch.addEventListener("blur", () => {
    if (!couponSearch.value.trim()) searchWrap.classList.remove("search-expanded");
  });
  [statusFilter, typeFilter, sortControl].forEach((control) => {
    control.addEventListener("change", () => {
      currentPage = 1;
      void loadCoupons();
    });
  });

  document.getElementById("addCouponButton").addEventListener("click", (event) => openModal(null, event.currentTarget));
  document.getElementById("couponType").addEventListener("change", setValueLabel);
  document.querySelectorAll("[data-close-coupon-modal]").forEach((button) => button.addEventListener("click", closeModal));
  modal.addEventListener("click", (event) => {
    if (event.target === modal) closeModal();
  });
  tableBody.addEventListener("click", async (event) => {
    const button = event.target.closest("[data-action]");
    if (!button) return;
    if (button.dataset.action === "clear-filters") {
      couponSearch.value = "";
      statusFilter.value = "";
      typeFilter.value = "";
      sortControl.value = "code-asc";
      currentPage = 1;
      void loadCoupons();
      return;
    }
    const row = button.closest("[data-coupon-id]");
    const coupon = coupons.find((item) => String(item.id) === row?.dataset.couponId);
    if (!coupon) return;
    if (button.dataset.action === "edit") {
      openModal(coupon, button);
      return;
    }
    if (button.dataset.action === "toggle-status") {
      const nextStatus = coupon.status === "Active" ? "Inactive" : "Active";
      if (nextStatus === "Active" && coupon.expiry < todayString()) {
        showToast(`Update the expiry date before activating ${coupon.code}.`);
        return;
      }
      if (!window.confirm(`${nextStatus === "Active" ? "Activate" : "Deactivate"} coupon ${coupon.code}?`)) return;
      button.disabled = true;
      try {
        await apiRequest(`admin/coupons/${coupon.id}/status`, {
          method: "PATCH",
          body: JSON.stringify({ status: nextStatus.toLowerCase() })
        });
        showToast(`${coupon.code} is now ${nextStatus.toLowerCase()}.`);
        await loadCoupons();
      } catch (error) {
        showToast(error.message || "Coupon status could not be updated.");
        button.disabled = false;
      }
      return;
    }
    if (button.dataset.action === "delete") {
      if (!window.confirm(`Delete coupon ${coupon.code}? This action cannot be undone.`)) return;
      button.disabled = true;
      try {
        await apiRequest(`admin/coupons/${coupon.id}`, { method: "DELETE" });
        showToast(`${coupon.code} was deleted.`);
        await loadCoupons();
      } catch (error) {
        showToast(error.message || "Coupon could not be deleted.");
        button.disabled = false;
      }
    }
  });

  form.addEventListener("submit", async (event) => {
    event.preventDefault();
    const coupon = coupons.find((item) => item.id === editingCouponId);
    const result = validateCoupon(coupon);
    if (result.error) {
      errorRegion.textContent = result.error;
      errorRegion.hidden = false;
      showToast(result.error);
      return;
    }
    const formData = new FormData(form);
    const payload = {
      code: String(formData.get("code") || "").trim().toUpperCase(),
      discountType: String(formData.get("type") || ""),
      discountValue: String(formData.get("value") || ""),
      minimumSubtotal: String(formData.get("minimum") || "0"),
      usageLimit: Number(formData.get("usageLimit") || 0) || null,
      startsAt: coupon?.startsAt || todayString(),
      expiresAt: String(formData.get("expiry") || ""),
      status: String(formData.get("status") || "Inactive").toLowerCase()
    };
    const saveButton = document.getElementById("saveCouponButton");
    saveButton.disabled = true;
    try {
      await apiRequest(
        coupon ? `admin/coupons/${coupon.id}` : "admin/coupons",
        {
          method: coupon ? "PATCH" : "POST",
          body: JSON.stringify(payload)
        }
      );
      showToast(coupon ? `${coupon.code} was updated.` : `${payload.code} was created.`);
      currentPage = 1;
      closeModal();
      await loadCoupons();
    } catch (error) {
      errorRegion.textContent = error.message || "Coupon could not be saved.";
      errorRegion.hidden = false;
    } finally {
      saveButton.disabled = false;
    }
  });

  void loadCoupons();
})();
