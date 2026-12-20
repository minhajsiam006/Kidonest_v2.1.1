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
  const categorySearch = document.getElementById("categorySearch");
  const searchWrap = categorySearch.closest(".category-global-search");
  const statusFilter = document.getElementById("categoryStatusFilter");
  const parentFilter = document.getElementById("parentFilter");
  const sortCategories = document.getElementById("sortCategories");
  const categoryTableBody = document.getElementById("categoryTableBody");
  const categoryPagination = document.getElementById("categoryPagination");
  const categoryModal = document.getElementById("categoryModal");
  const detailsModal = document.getElementById("categoryDetailsModal");
  const categoryForm = document.getElementById("categoryForm");
  const formFeedback = document.getElementById("categoryFormFeedback");
  const toastRegion = document.getElementById("toastRegion");
  const pageSize = 6;
  const categories = [];
  let parentOptions = [];
  let summary = { total: 0, active: 0, subcategories: 0, assignedProducts: 0 };
  let totalCategories = 0;
  let totalPages = 1;
  let currentPage = 1;
  let currentEditId = null;
  let detailsCategoryId = null;
  let modalOpener = null;
  let slugEdited = false;
  let requestSequence = 0;
  let searchTimer = 0;

  if (window.lucide) window.lucide.createIcons();

  const makeElement = (tagName, className, text) => {
    const element = document.createElement(tagName);
    if (className) element.className = className;
    if (text !== undefined) element.textContent = text;
    return element;
  };

  const makeIconButton = (action, label, icon, extraClass) => {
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

  const updateSummary = () => {
    document.getElementById("totalCategoriesValue").textContent = String(summary.total);
    document.getElementById("activeCategoriesValue").textContent = String(summary.active);
    document.getElementById("subcategoryCountValue").textContent = String(summary.subcategories);
    document.getElementById("assignedProductsValue").textContent = String(summary.assignedProducts);
  };

  const updateParentOptions = () => {
    const parentSelection = parentFilter.value;
    [...parentFilter.options].slice(2).forEach((option) => option.remove());
    parentOptions.forEach((parent) => {
      parentFilter.add(new Option(parent.name, String(parent.id)));
    });
    parentFilter.value = parentSelection === "root"
      || parentOptions.some((parent) => String(parent.id) === parentSelection)
      ? parentSelection
      : "";
  };

  const updateFormParentOptions = (category) => {
    const select = document.getElementById("categoryParent");
    select.replaceChildren(new Option("No parent (main category)", ""));
    parentOptions
      .filter((parent) => String(parent.id) !== String(category?.id || ""))
      .forEach((parent) => select.add(new Option(parent.name, String(parent.id))));
    if (category?.parentId) select.value = String(category.parentId);
  };

  const renderCategoryRow = (category) => {
    const row = makeElement("tr");
    row.dataset.categoryId = String(category.id);

    const categoryCell = makeElement("td");
    const categoryWrap = makeElement("div", "category-cell");
    const placeholder = makeElement("span", "category-placeholder");
    placeholder.append(makeElement("i"));
    placeholder.firstElementChild.setAttribute("data-lucide", "shapes");
    categoryWrap.append(placeholder);
    const copy = makeElement("span", "category-copy");
    copy.append(
      makeElement("strong", "", category.name),
      makeElement("small", "", category.parentId ? "Subcategory" : "Main category")
    );
    categoryWrap.append(copy);
    categoryCell.append(categoryWrap);

    const slugCell = makeElement("td");
    slugCell.append(makeElement("span", "category-slug", category.slug));
    const parentCell = makeElement(
      "td",
      "",
      category.parentName || "—"
    );
    const productCountCell = makeElement("td");
    productCountCell.append(
      makeElement("span", "category-product-count", String(category.productCount))
    );
    const statusCell = makeElement("td");
    const status = category.status === "active" ? "Active" : "Inactive";
    const statusButton = makeElement(
      "button",
      `category-status ${category.status}`,
      status
    );
    statusButton.type = "button";
    statusButton.dataset.action = "toggle-status";
    statusButton.setAttribute(
      "aria-label",
      `${category.status === "active" ? "Deactivate" : "Activate"} ${category.name}`
    );
    statusCell.append(statusButton);

    const actionsCell = makeElement("td");
    const actions = makeElement("span", "category-actions");
    actions.append(
      makeIconButton("view", `View ${category.name}`, "eye"),
      makeIconButton("edit", `Edit ${category.name}`, "pencil"),
      makeIconButton("delete", `Delete ${category.name}`, "trash-2", "delete")
    );
    actionsCell.append(actions);
    row.append(categoryCell, slugCell, parentCell, productCountCell, statusCell, actionsCell);
    return row;
  };

  const renderPagination = () => {
    categoryPagination.replaceChildren();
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
        loadCategories();
      });
      categoryPagination.append(button);
    };

    addButton("‹", Math.max(1, currentPage - 1), currentPage <= 1, "Previous page");
    for (let page = 1; page <= totalPages; page += 1) {
      addButton(String(page), page, false, `Page ${page}`);
    }
    addButton("›", Math.min(totalPages, currentPage + 1), currentPage >= totalPages, "Next page");

    const start = totalCategories ? (currentPage - 1) * pageSize + 1 : 0;
    const end = Math.min(currentPage * pageSize, totalCategories);
    document.getElementById("categoryPageCount").textContent = totalCategories
      ? `Showing ${start}–${end} of ${totalCategories} categories`
      : "No categories to show";
    if (window.lucide) window.lucide.createIcons({ nodes: [categoryPagination] });
  };

  const render = () => {
    updateSummary();
    updateParentOptions();
    document.getElementById("categoryResultCount").textContent = String(totalCategories);
    categoryTableBody.replaceChildren();
    if (categories.length) {
      categories.forEach((category) => {
        categoryTableBody.append(renderCategoryRow(category));
      });
    } else {
      const row = makeElement("tr");
      const cell = makeElement("td");
      cell.colSpan = 6;
      const empty = makeElement("div", "category-empty");
      empty.append(
        makeElement("strong", "", "No categories found"),
        makeElement("p", "", "Add a category or adjust your search and filters.")
      );
      const clearButton = makeElement("button", "secondary-button", "Clear filters");
      clearButton.type = "button";
      clearButton.dataset.action = "clear-filters";
      empty.append(clearButton);
      cell.append(empty);
      row.append(cell);
      categoryTableBody.append(row);
    }
    renderPagination();
    if (window.lucide) window.lucide.createIcons({ nodes: [categoryTableBody] });
  };

  const showLoadError = (message) => {
    categoryTableBody.replaceChildren();
    const row = makeElement("tr");
    const cell = makeElement("td");
    cell.colSpan = 6;
    const error = makeElement("div", "category-empty");
    error.append(
      makeElement("strong", "", "Categories are unavailable"),
      makeElement("p", "", message)
    );
    const retryButton = makeElement("button", "secondary-button", "Try again");
    retryButton.type = "button";
    retryButton.addEventListener("click", loadCategories);
    error.append(retryButton);
    cell.append(error);
    row.append(cell);
    categoryTableBody.append(row);
  };

  const showLoading = () => {
    const row = makeElement("tr");
    const cell = makeElement("td");
    cell.colSpan = 6;
    cell.append(makeElement("div", "category-empty", "Loading categories…"));
    row.append(cell);
    categoryTableBody.replaceChildren(row);
  };

  const loadCategories = async () => {
    const requestId = ++requestSequence;
    const query = new URLSearchParams({
      page: String(currentPage),
      limit: String(pageSize),
      q: categorySearch.value.trim(),
      status: statusFilter.value,
      parent: parentFilter.value,
      sort: sortCategories.value
    });
    categoryTableBody.setAttribute("aria-busy", "true");
    showLoading();
    try {
      const response = await window.KidoNestAdminApi.request(`admin/categories?${query}`);
      const result = await response.json();
      if (!response.ok || !result?.data) {
        throw new Error(result?.error?.message || "Categories could not be loaded.");
      }
      if (requestId !== requestSequence) return;
      categories.splice(0, categories.length, ...(result.data.categories || []));
      parentOptions = result.data.parentOptions || [];
      summary = result.data.summary || summary;
      totalCategories = Number(result.data.pagination?.total || 0);
      totalPages = Math.max(1, Number(result.data.pagination?.totalPages || 1));
      currentPage = Number(result.data.pagination?.page || currentPage);
      render();
    } catch (error) {
      if (requestId !== requestSequence) return;
      showLoadError(error.message || "Check the backend connection and try again.");
    } finally {
      if (requestId === requestSequence) categoryTableBody.removeAttribute("aria-busy");
    }
  };

  const closeCategoryModal = () => {
    categoryModal.hidden = true;
    body.classList.remove("modal-open");
    categoryForm.reset();
    formFeedback.textContent = "";
    categoryForm.querySelectorAll(".form-control").forEach((control) => {
      control.disabled = false;
      control.setCustomValidity("");
    });
    document.getElementById("saveCategoryButton").disabled = false;
    currentEditId = null;
    slugEdited = false;
    if (modalOpener) modalOpener.focus();
  };

  const slugify = (value) => value.normalize("NFKD").replace(/[\u0300-\u036f]/g, "")
    .toLowerCase().trim().replace(/[^a-z0-9]+/g, "-").replace(/^-+|-+$/g, "");

  const openCategoryModal = (category, opener) => {
    categoryForm.reset();
    formFeedback.textContent = "";
    currentEditId = category ? Number(category.id) : null;
    modalOpener = opener || document.activeElement;
    slugEdited = Boolean(category);
    document.getElementById("categoryModalTitle").textContent =
      category ? "Edit category" : "Add category";
    document.getElementById("categoryModalSubtitle").textContent = category
      ? "Update this catalogue collection."
      : "Add a collection to your catalogue.";
    document.getElementById("saveCategoryButton").innerHTML = category
      ? '<i data-lucide="check"></i>Save changes'
      : '<i data-lucide="check"></i>Save category';
    updateFormParentOptions(category);
    if (category) {
      document.getElementById("categoryName").value = category.name;
      document.getElementById("categorySlug").value = category.slug;
      document.getElementById("categoryDescription").value = category.description;
      document.getElementById("categoryStatus").value = category.status;
    }
    categoryModal.hidden = false;
    body.classList.add("modal-open");
    if (window.lucide) window.lucide.createIcons({ nodes: [categoryModal] });
    document.getElementById("categoryName").focus();
  };

  const appendDetail = (container, label, value, fullWidth) => {
    const item = makeElement("div", `details-item${fullWidth ? " full-width" : ""}`);
    item.append(makeElement("small", "", label), makeElement("strong", "", value));
    container.append(item);
  };

  const openDetailsModal = (category, opener) => {
    detailsCategoryId = Number(category.id);
    modalOpener = opener || document.activeElement;
    const content = document.getElementById("categoryDetailsContent");
    content.replaceChildren();
    const heading = makeElement("div", "category-details-heading");
    const placeholder = makeElement("span", "category-details-placeholder");
    placeholder.append(makeElement("i"));
    placeholder.firstElementChild.setAttribute("data-lucide", "shapes");
    heading.append(placeholder);
    const copy = makeElement("div");
    copy.append(makeElement("h3", "", category.name), makeElement("p", "", category.slug));
    heading.append(copy);
    const grid = makeElement("div", "details-grid");
    appendDetail(grid, "Parent category", category.parentName || "Main category", false);
    appendDetail(grid, "Products", String(category.productCount), false);
    appendDetail(grid, "Status", category.status === "active" ? "Active" : "Inactive", false);
    appendDetail(grid, "Description", category.description || "No description added.", true);
    content.append(heading, grid);
    detailsModal.hidden = false;
    body.classList.add("modal-open");
    if (window.lucide) window.lucide.createIcons({ nodes: [detailsModal] });
    detailsModal.querySelector("[data-close-category-details]").focus();
  };

  const closeDetailsModal = () => {
    detailsModal.hidden = true;
    body.classList.remove("modal-open");
    detailsCategoryId = null;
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
      categorySearch.focus();
    }
    if (event.key === "Escape") {
      closePopovers();
      closeMobileMenu();
      if (!categoryModal.hidden) closeCategoryModal();
      if (!detailsModal.hidden) closeDetailsModal();
      if (window.matchMedia("(max-width: 600px)").matches && !categorySearch.value.trim()) {
        searchWrap.classList.remove("search-expanded");
      }
    }
  });
  document.querySelectorAll(".placeholder-link").forEach((link) => {
    link.addEventListener("click", (event) => {
      event.preventDefault();
      showToast(`${link.dataset.module} is not available in this phase.`);
      closeMobileMenu();
    });
  });
  document.querySelectorAll("[data-toast]").forEach((button) => {
    button.addEventListener("click", () => {
      showToast(button.dataset.toast);
      closePopovers();
    });
  });

  document.getElementById("addCategoryButton").addEventListener("click", (event) => {
    openCategoryModal(null, event.currentTarget);
  });
  document.querySelectorAll("[data-close-category-modal]").forEach((button) => {
    button.addEventListener("click", closeCategoryModal);
  });
  document.querySelectorAll("[data-close-category-details]").forEach((button) => {
    button.addEventListener("click", closeDetailsModal);
  });
  categoryModal.addEventListener("click", (event) => {
    if (event.target === categoryModal) closeCategoryModal();
  });
  detailsModal.addEventListener("click", (event) => {
    if (event.target === detailsModal) closeDetailsModal();
  });
  document.getElementById("editCategoryFromDetails").addEventListener("click", (event) => {
    const category = categories.find((item) => Number(item.id) === detailsCategoryId);
    if (!category) {
      closeDetailsModal();
      showToast("This category is no longer available.");
      return;
    }
    const opener = modalOpener;
    detailsModal.hidden = true;
    body.classList.remove("modal-open");
    openCategoryModal(category, opener || event.currentTarget);
  });

  categorySearch.addEventListener("input", () => {
    currentPage = 1;
    window.clearTimeout(searchTimer);
    searchTimer = window.setTimeout(loadCategories, 250);
  });
  searchWrap.addEventListener("click", (event) => {
    if (window.matchMedia("(max-width: 600px)").matches
      && !searchWrap.classList.contains("search-expanded")) {
      event.preventDefault();
      searchWrap.classList.add("search-expanded");
      categorySearch.focus();
    }
  });
  categorySearch.addEventListener("blur", () => {
    if (!categorySearch.value.trim()) searchWrap.classList.remove("search-expanded");
  });
  [statusFilter, parentFilter, sortCategories].forEach((control) => {
    control.addEventListener("change", () => {
      currentPage = 1;
      loadCategories();
    });
  });
  document.getElementById("categoryName").addEventListener("input", (event) => {
    if (!slugEdited) document.getElementById("categorySlug").value = slugify(event.currentTarget.value);
    formFeedback.textContent = "";
  });
  document.getElementById("categorySlug").addEventListener("input", () => {
    slugEdited = true;
    formFeedback.textContent = "";
  });
  categoryForm.addEventListener("input", () => {
    formFeedback.textContent = "";
    document.getElementById("categoryName").setCustomValidity("");
    document.getElementById("categorySlug").setCustomValidity("");
  });

  categoryForm.addEventListener("submit", async (event) => {
    event.preventDefault();
    const nameField = document.getElementById("categoryName");
    const slugField = document.getElementById("categorySlug");
    nameField.setCustomValidity("");
    slugField.setCustomValidity("");
    formFeedback.textContent = "";
    if (!categoryForm.reportValidity()) {
      formFeedback.textContent = "Check the required fields and correct any highlighted values.";
      return;
    }

    const existing = categories.find((item) => Number(item.id) === currentEditId);
    const parentValue = document.getElementById("categoryParent").value;
    const parentId = parentValue ? Number(parentValue) : null;
    if (existing && !existing.parentId && parentId
      && categories.some((item) => Number(item.parentId) === Number(existing.id))) {
      formFeedback.textContent = "Move this category’s subcategories before making it a subcategory.";
      return;
    }
    const payload = {
      name: nameField.value.trim(),
      slug: slugField.value.trim(),
      description: document.getElementById("categoryDescription").value.trim(),
      status: document.getElementById("categoryStatus").value,
      parentId
    };

    const saveButton = document.getElementById("saveCategoryButton");
    saveButton.disabled = true;
    try {
      const path = currentEditId
        ? `admin/categories/${encodeURIComponent(currentEditId)}`
        : "admin/categories";
      const response = await window.KidoNestAdminApi.request(path, {
        method: currentEditId ? "PATCH" : "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify(payload)
      });
      const result = await response.json();
      if (!response.ok || !result?.data?.category) {
        const message = result?.error?.message || "The category could not be saved.";
        if (response.status === 409) {
          formFeedback.textContent = message;
          if (message.toLowerCase().includes("slug")) {
            slugField.setCustomValidity(message);
            slugField.reportValidity();
          } else {
            nameField.setCustomValidity(message);
            nameField.reportValidity();
          }
          return;
        }
        throw new Error(message);
      }

      const wasEditing = Boolean(currentEditId);
      currentPage = 1;
      closeCategoryModal();
      await loadCategories();
      showToast(wasEditing ? "Category updated." : "Category created.");
    } catch (error) {
      formFeedback.textContent = error.message || "The category could not be saved.";
    } finally {
      saveButton.disabled = false;
    }
  });

  categoryTableBody.addEventListener("click", async (event) => {
    const actionButton = event.target.closest("[data-action]");
    if (!actionButton) return;
    if (actionButton.dataset.action === "clear-filters") {
      categorySearch.value = "";
      statusFilter.value = "";
      parentFilter.value = "";
      sortCategories.value = "name-asc";
      currentPage = 1;
      loadCategories();
      return;
    }
    const row = actionButton.closest("[data-category-id]");
    const category = categories.find((item) => String(item.id) === row?.dataset.categoryId);
    if (!category) return;
    if (actionButton.dataset.action === "view") openDetailsModal(category, actionButton);
    if (actionButton.dataset.action === "edit") openCategoryModal(category, actionButton);

    if (actionButton.dataset.action === "toggle-status") {
      actionButton.disabled = true;
      const nextStatus = category.status === "active" ? "inactive" : "active";
      try {
        const response = await window.KidoNestAdminApi.request(
          `admin/categories/${encodeURIComponent(category.id)}`,
          {
            method: "PATCH",
            headers: { "Content-Type": "application/json" },
            body: JSON.stringify({ status: nextStatus })
          }
        );
        const result = await response.json();
        if (!response.ok || !result?.data?.category) {
          throw new Error(result?.error?.message || "Category status could not be updated.");
        }
        await loadCategories();
        showToast(`${category.name} is now ${nextStatus}.`);
      } catch (error) {
        actionButton.disabled = false;
        showToast(error.message || "Category status could not be updated.");
      }
    }

    if (actionButton.dataset.action === "delete") {
      if (!window.confirm(`Delete “${category.name}” from categories? This cannot be undone.`)) return;
      actionButton.disabled = true;
      try {
        const response = await window.KidoNestAdminApi.request(
          `admin/categories/${encodeURIComponent(category.id)}`,
          { method: "DELETE" }
        );
        const result = await response.json();
        if (!response.ok || !result?.data?.deleted) {
          throw new Error(result?.error?.message || "The category could not be deleted.");
        }
        if (currentPage > 1 && categories.length === 1) currentPage -= 1;
        await loadCategories();
        showToast("Category deleted.");
      } catch (error) {
        actionButton.disabled = false;
        showToast(error.message || "The category could not be deleted.");
      }
    }
  });

  window.addEventListener("resize", () => {
    if (window.innerWidth > 600) closeMobileMenu();
  });
  if (sidebar) {
    sidebar.addEventListener("click", (event) => {
      if (event.target.closest(".nav-link.active")) closeMobileMenu();
    });
  }
  loadCategories();
})();
