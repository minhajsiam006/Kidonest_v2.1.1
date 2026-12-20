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
  const shippingSearch = document.getElementById("shippingSearch");
  const searchWrap = shippingSearch.closest(".shipping-global-search");
  const statusFilter = document.getElementById("zoneStatusFilter");
  const sortControl = document.getElementById("zonesSort");
  const tableBody = document.getElementById("zonesTableBody");
  const pagination = document.getElementById("zonesPagination");
  const modal = document.getElementById("zoneModal");
  const form = document.getElementById("zoneForm");
  const errorRegion = document.getElementById("zoneFormError");
  const toastRegion = document.getElementById("toastRegion");
  const pageSize = 6;

  let zones = [];

  let currentPage = 1;
  let nextId = 1;
  let editingZoneId = null;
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

  const formatMoney = (value) => `৳${new Intl.NumberFormat("en-BD", {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2
  }).format(Number(value || 0))}`;
  const hasMoreThanTwoDecimals = (value) => Math.abs(value * 100 - Math.round(value * 100)) > 0.0001;
  const formatDeliveryTime = (zone) => zone.minDays === zone.maxDays
    ? `${zone.minDays} business day${zone.minDays === 1 ? "" : "s"}`
    : `${zone.minDays}–${zone.maxDays} business days`;

  const apiRequest = async (path, options = {}) => {
    const response = await window.KidoNestAdminApi.request(path, {
      ...options,
      headers: {
        Accept: "application/json",
        ...(options.body ? { "Content-Type": "application/json" } : {}),
        ...(options.headers || {}),
      },
    });
    const payload = await response.json().catch(() => ({}));
    if (!response.ok) throw new Error(payload.error?.message || "The shipping request failed.");
    return payload.data || {};
  };

  const loadZones = async () => {
    try {
      const result = await apiRequest("admin/shipping-zones?limit=100");
      zones = result.zones || [];
      nextId = zones.reduce((maximum, zone) => Math.max(maximum, zone.id), 0) + 1;
      document.querySelector(".sample-notice").innerHTML =
        '<i data-lucide="info"></i><span><strong>Live shipping configuration.</strong> Changes are saved to the KidoNest database.</span>';
      render();
    } catch (error) {
      showToast(error.message || "Shipping zones could not be loaded.");
    }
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
    document.getElementById("totalZonesValue").textContent = String(zones.length);
    document.getElementById("activeZonesValue").textContent = String(zones.filter((zone) => zone.status === "Active").length);
    document.getElementById("thresholdZonesValue").textContent = String(zones.filter((zone) => zone.threshold > 0).length);
    const average = zones.length ? zones.reduce((sum, zone) => sum + zone.charge, 0) / zones.length : 0;
    document.getElementById("averageChargeValue").textContent = formatMoney(average);
  };

  const getFilteredZones = () => {
    const query = shippingSearch.value.trim().toLowerCase();
    const status = statusFilter.value;
    const filtered = zones.filter((zone) => {
      const searchable = `${zone.name} ${zone.areas.join(" ")}`.toLowerCase();
      return (!query || searchable.includes(query)) && (!status || zone.status === status);
    });
    const sorters = {
      "name-asc": (a, b) => a.name.localeCompare(b.name),
      "name-desc": (a, b) => b.name.localeCompare(a.name),
      "charge-asc": (a, b) => a.charge - b.charge || a.name.localeCompare(b.name),
      "charge-desc": (a, b) => b.charge - a.charge || a.name.localeCompare(b.name),
      "delivery-asc": (a, b) => a.minDays - b.minDays || a.maxDays - b.maxDays || a.name.localeCompare(b.name),
      "delivery-desc": (a, b) => b.maxDays - a.maxDays || b.minDays - a.minDays || a.name.localeCompare(b.name),
      "threshold-asc": (a, b) => a.threshold - b.threshold || a.name.localeCompare(b.name)
    };
    filtered.sort(sorters[sortControl.value] || sorters["name-asc"]);
    return filtered;
  };

  const renderZoneRow = (zone) => {
    const row = makeElement("tr");
    row.dataset.zoneId = String(zone.id);
    const nameCell = makeElement("td");
    nameCell.append(makeElement("strong", "shipping-zone-name", zone.name), makeElement("small", "shipping-zone-note", `${zone.areas.length} service areas`));
    row.append(nameCell, makeElement("td", "shipping-areas", zone.areas.join(", ")), makeElement("td", "shipping-charge", zone.charge === 0 ? "Free" : formatMoney(zone.charge)), makeElement("td", "shipping-delivery-time", formatDeliveryTime(zone)), makeElement("td", "shipping-threshold", zone.threshold === 0 ? "Not available" : `Orders over ${formatMoney(zone.threshold)}`));

    const statusCell = makeElement("td");
    const statusButton = makeElement("button", `shipping-status-toggle status-${zone.status.toLowerCase()}`, zone.status);
    statusButton.type = "button";
    statusButton.dataset.action = "toggle-status";
    statusButton.setAttribute("aria-label", `${zone.status === "Active" ? "Deactivate" : "Activate"} shipping zone ${zone.name}`);
    statusCell.append(statusButton);
    row.append(statusCell);

    const actionsCell = makeElement("td");
    const actions = makeElement("span", "shipping-actions");
    actions.append(
      makeActionButton("edit", `Edit shipping zone ${zone.name}`, "pencil"),
      makeActionButton("delete", `Delete shipping zone ${zone.name}`, "trash-2", "delete-zone-button")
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
        render();
      });
      pagination.append(button);
    };
    addButton("‹", Math.max(1, currentPage - 1), currentPage <= 1, "Previous page");
    for (let page = 1; page <= totalPages; page += 1) addButton(String(page), page, false, `Page ${page}`);
    addButton("›", Math.min(totalPages || 1, currentPage + 1), currentPage >= totalPages, "Next page");
    const start = totalItems ? (currentPage - 1) * pageSize + 1 : 0;
    const end = Math.min(currentPage * pageSize, totalItems);
    document.getElementById("zonesPageCount").textContent = totalItems
      ? `Showing ${start}–${end} of ${totalItems} zones`
      : "No zones to show";
    if (window.lucide) window.lucide.createIcons({ nodes: [pagination] });
  };

  const render = () => {
    updateSummary();
    const filtered = getFilteredZones();
    const totalPages = Math.ceil(filtered.length / pageSize);
    currentPage = totalPages ? Math.min(currentPage, totalPages) : 1;
    const pageZones = filtered.slice((currentPage - 1) * pageSize, currentPage * pageSize);
    document.getElementById("zonesResultCount").textContent = String(filtered.length);
    tableBody.replaceChildren();
    if (filtered.length) {
      pageZones.forEach((zone) => tableBody.append(renderZoneRow(zone)));
    } else {
      const row = makeElement("tr");
      const cell = makeElement("td");
      cell.colSpan = 7;
      const empty = makeElement("div", "shipping-empty");
      empty.append(makeElement("strong", "", "No shipping zones match your search"), makeElement("p", "", "Try changing the status filter or searching for another zone or area."));
      const clearButton = makeElement("button", "secondary-button", "Clear filters");
      clearButton.type = "button";
      clearButton.dataset.action = "clear-filters";
      empty.append(clearButton);
      cell.append(empty);
      row.append(cell);
      tableBody.append(row);
    }
    renderPagination(filtered.length, totalPages);
    if (window.lucide) window.lucide.createIcons({ nodes: [tableBody] });
  };

  const closeModal = () => {
    modal.hidden = true;
    body.classList.remove("modal-open");
    editingZoneId = null;
    errorRegion.hidden = true;
    form.reset();
    if (modalOpener) modalOpener.focus();
  };

  const openModal = (zone, opener) => {
    editingZoneId = zone ? zone.id : null;
    modalOpener = opener || document.activeElement;
    errorRegion.hidden = true;
    form.reset();
    document.getElementById("zoneModalTitle").textContent = zone ? "Edit shipping zone" : "Add shipping zone";
    document.getElementById("zoneModalSubtitle").textContent = zone
      ? `Update the delivery details for ${zone.name}.`
      : "Define a delivery area, charge, and estimated arrival window.";
    document.getElementById("saveZoneButton").textContent = zone ? "Save changes" : "Save zone";
    document.getElementById("zoneName").value = zone ? zone.name : "";
    document.getElementById("zoneAreas").value = zone ? zone.areas.join(", ") : "";
    document.getElementById("zoneCharge").value = zone ? String(zone.charge) : "";
    document.getElementById("zoneMinDays").value = zone ? String(zone.minDays) : "";
    document.getElementById("zoneMaxDays").value = zone ? String(zone.maxDays) : "";
    document.getElementById("zoneThreshold").value = zone ? String(zone.threshold) : "0";
    document.getElementById("zoneStatus").value = zone ? zone.status : "Active";
    modal.hidden = false;
    body.classList.add("modal-open");
    if (window.lucide) window.lucide.createIcons({ nodes: [modal] });
    document.getElementById("zoneName").focus();
  };

  const validateZone = (zone) => {
    const name = document.getElementById("zoneName").value.trim();
    const rawAreas = document.getElementById("zoneAreas").value.split(",");
    const areas = [...new Set(rawAreas.map((area) => area.trim()).filter(Boolean))];
    const chargeValue = document.getElementById("zoneCharge").value.trim();
    const charge = Number(chargeValue);
    const minDays = Number(document.getElementById("zoneMinDays").value);
    const maxDays = Number(document.getElementById("zoneMaxDays").value);
    const thresholdValue = document.getElementById("zoneThreshold").value.trim();
    const threshold = Number(thresholdValue || 0);
    const status = document.getElementById("zoneStatus").value;
    if (!name) return { error: "Enter a zone name." };
    if (zones.some((item) => item.name.toLowerCase() === name.toLowerCase() && item.id !== zone?.id)) return { error: "A shipping zone with that name already exists." };
    if (!areas.length) return { error: "Enter at least one service area, separated by commas." };
    if (areas.some((area) => area.length > 50)) return { error: "Each service area must be 50 characters or fewer." };
    if (!chargeValue || !Number.isFinite(charge) || charge < 0 || hasMoreThanTwoDecimals(charge)) return { error: "Enter a delivery charge of zero or greater, with up to two decimal places." };
    if (!Number.isInteger(minDays) || minDays < 1 || !Number.isInteger(maxDays) || maxDays < 1) return { error: "Delivery time must use whole business days of at least 1." };
    if (maxDays < minDays) return { error: "Maximum delivery days must be at least the minimum." };
    if (!Number.isFinite(threshold) || threshold < 0 || hasMoreThanTwoDecimals(threshold)) return { error: "Free-shipping threshold must be zero or greater, with up to two decimal places." };
    if (!["Active", "Inactive"].includes(status)) return { error: "Choose a valid zone status." };
    return { zone: { id: zone ? zone.id : nextId, name, areas, charge: Math.round(charge * 100) / 100, minDays, maxDays, threshold: Math.round(threshold * 100) / 100, status } };
  };

  const closeModalOnEscape = (event) => {
    if (event.key === "Escape" && !modal.hidden) closeModal();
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
      shippingSearch.focus();
    }
    if (event.key === "Escape") {
      closePopovers();
      closeMobileMenu();
      closeModalOnEscape(event);
      if (window.matchMedia("(max-width: 600px)").matches && !shippingSearch.value.trim()) searchWrap.classList.remove("search-expanded");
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

  shippingSearch.addEventListener("input", () => {
    currentPage = 1;
    render();
  });
  searchWrap.addEventListener("click", (event) => {
    if (window.matchMedia("(max-width: 600px)").matches && !searchWrap.classList.contains("search-expanded")) {
      event.preventDefault();
      searchWrap.classList.add("search-expanded");
      shippingSearch.focus();
    }
  });
  shippingSearch.addEventListener("blur", () => {
    if (!shippingSearch.value.trim()) searchWrap.classList.remove("search-expanded");
  });
  [statusFilter, sortControl].forEach((control) => {
    control.addEventListener("change", () => {
      currentPage = 1;
      render();
    });
  });

  document.getElementById("addZoneButton").addEventListener("click", (event) => openModal(null, event.currentTarget));
  document.querySelectorAll("[data-close-zone-modal]").forEach((button) => button.addEventListener("click", closeModal));
  modal.addEventListener("click", (event) => {
    if (event.target === modal) closeModal();
  });
  tableBody.addEventListener("click", (event) => {
    const button = event.target.closest("[data-action]");
    if (!button) return;
    if (button.dataset.action === "clear-filters") {
      shippingSearch.value = "";
      statusFilter.value = "";
      sortControl.value = "name-asc";
      currentPage = 1;
      render();
      return;
    }
    const row = button.closest("[data-zone-id]");
    const zone = zones.find((item) => String(item.id) === row?.dataset.zoneId);
    if (!zone) return;
    if (button.dataset.action === "edit") {
      openModal(zone, button);
      return;
    }
    if (button.dataset.action === "toggle-status") {
      const nextStatus = zone.status === "Active" ? "Inactive" : "Active";
      if (!window.confirm(`${nextStatus === "Active" ? "Activate" : "Deactivate"} shipping zone ${zone.name}?`)) return;
      void apiRequest(`admin/shipping-zones/${zone.id}`, {
        method: "PATCH",
        body: JSON.stringify({
          name: zone.name,
          areas: zone.areas,
          charge: zone.charge,
          threshold: zone.threshold,
          minDays: zone.minDays,
          maxDays: zone.maxDays,
          status: nextStatus,
        }),
      }).then((result) => {
        Object.assign(zone, result.zone);
        render();
        showToast(`${zone.name} is now ${nextStatus.toLowerCase()}.`);
      }).catch((error) => showToast(error.message));
      return;
    }
    if (button.dataset.action === "delete") {
      if (!window.confirm(`Delete shipping zone ${zone.name}? This action cannot be undone.`)) return;
      void apiRequest(`admin/shipping-zones/${zone.id}`, { method: "DELETE" })
        .then(() => {
          zones.splice(zones.indexOf(zone), 1);
          render();
          showToast(`${zone.name} was deleted.`);
        })
        .catch((error) => showToast(error.message));
    }
  });

  form.addEventListener("submit", (event) => {
    event.preventDefault();
    const zone = zones.find((item) => item.id === editingZoneId);
    const result = validateZone(zone);
    if (result.error) {
      errorRegion.textContent = result.error;
      errorRegion.hidden = false;
      showToast(result.error);
      return;
    }
    const payload = {
      name: result.zone.name,
      areas: result.zone.areas,
      charge: result.zone.charge,
      threshold: result.zone.threshold,
      minDays: result.zone.minDays,
      maxDays: result.zone.maxDays,
      status: result.zone.status,
    };
    const request = zone
      ? apiRequest(`admin/shipping-zones/${zone.id}`, { method: "PATCH", body: JSON.stringify(payload) })
      : apiRequest("admin/shipping-zones", { method: "POST", body: JSON.stringify(payload) });
    void request.then((response) => {
      if (zone) Object.assign(zone, response.zone);
      else zones.push(response.zone);
      nextId += 1;
      currentPage = 1;
      closeModal();
      render();
      showToast(zone ? `${zone.name} was updated.` : `${response.zone.name} was created.`);
    }).catch((error) => {
      errorRegion.textContent = error.message;
      errorRegion.hidden = false;
      showToast(error.message);
    });
  });
  render();
  void loadZones();
})();
