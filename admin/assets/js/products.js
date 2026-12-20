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
  const productSearch = document.getElementById("productSearch");
  const productSearchWrap = productSearch.closest(".product-global-search");
  const categoryFilter = document.getElementById("categoryFilter");
  const statusFilter = document.getElementById("statusFilter");
  const stockFilter = document.getElementById("stockFilter");
  const sortProducts = document.getElementById("sortProducts");
  const productTableBody = document.getElementById("productTableBody");
  const productPagination = document.getElementById("productPagination");
  const productModal = document.getElementById("productModal");
  const detailsModal = document.getElementById("detailsModal");
  const productForm = document.getElementById("productForm");
  const variantManagement = document.getElementById("variantManagement");
  const variantList = document.getElementById("variantList");
  const variantEditor = document.getElementById("variantEditor");
  const variantFeedback = document.getElementById("variantFeedback");
  const productImages = document.getElementById("productImages");
  const imagePreviews = document.getElementById("imagePreviews");
  const formFeedback = document.getElementById("formFeedback");
  const toastRegion = document.getElementById("toastRegion");
  const pageSize = 5;
  const products = [];
  const categories = [];
  let summary = { total: 0, published: 0, draft: 0, lowStock: 0 };
  let totalProducts = 0;
  let totalPages = 1;
  let requestSequence = 0;
  let searchTimer = 0;

  let currentPage = 1;
  let currentEditId = null;
  let detailsProductId = null;
  let temporaryImageUrls = [];
  let modalOpener = null;
  let categoriesLoaded = false;
  let editingVariantId = null;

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

  const setPopover = (button, popover, open) => {
    popover.hidden = !open;
    button.setAttribute("aria-expanded", String(open));
  };

  const closePopovers = (except) => {
    popovers.forEach((popover) => {
      if (popover !== except && !popover.hidden) {
        popover.hidden = true;
        const button = popover === notificationMenu ? notificationToggle : profileToggle;
        button.setAttribute("aria-expanded", "false");
      }
    });
  };

  const showToast = (message) => {
    const toast = makeElement("div", "toast", message);
    toastRegion.append(toast);
    window.setTimeout(() => toast.remove(), 3200);
  };

  const closeMobileMenu = () => {
    body.classList.remove("mobile-menu-open");
    mobileMenuToggle.setAttribute("aria-expanded", "false");
    mobileMenuToggle.setAttribute("aria-label", "Open navigation menu");
  };

  const updateSummary = () => {
    document.getElementById("totalProductsValue").textContent = String(summary.total);
    document.getElementById("activeProductsValue").textContent = String(summary.published);
    document.getElementById("draftProductsValue").textContent = String(summary.draft);
    document.getElementById("lowStockProductsValue").textContent = String(summary.lowStock);
  };

  const setCategoryOptions = (currentSlug = "") => {
    const filterValue = categoryFilter.value;
    categoryFilter.replaceChildren(new Option("All categories", ""));
    categories.forEach((category) => {
      categoryFilter.add(new Option(category.name, category.slug));
    });
    categoryFilter.value = categories.some((category) => category.slug === filterValue)
      ? filterValue
      : "";

    const productCategory = document.getElementById("productCategory");
    productCategory.replaceChildren(new Option("Choose a category", ""));
    categories
      .filter((category) => category.status === "active")
      .forEach((category) => {
        productCategory.add(new Option(category.name, category.slug));
      });
    if (currentSlug && !categories.some(
      (category) => category.slug === currentSlug && category.status === "active"
    )) {
      const currentCategory = categories.find((category) => category.slug === currentSlug);
      if (currentCategory) {
        productCategory.add(new Option(`${currentCategory.name} (inactive)`, currentCategory.slug));
      }
    }
    productCategory.value = currentSlug;
  };

  const loadProductCategories = async () => {
    const allCategories = [];
    let page = 1;
    let totalPages = 1;
    try {
      do {
        const query = new URLSearchParams({ page: String(page), limit: "100" });
        const response = await window.KidoNestAdminApi.request(`admin/categories?${query}`);
        const result = await response.json();
        if (!response.ok || !result?.data?.categories || !result.data.pagination) {
          throw new Error(result?.error?.message || "Categories could not be loaded.");
        }
        allCategories.push(...result.data.categories);
        totalPages = Number(result.data.pagination.totalPages || 1);
        page += 1;
      } while (page <= totalPages);

      categories.splice(0, categories.length, ...allCategories);
      categoriesLoaded = true;
      document.getElementById("productCategoryHint").textContent =
        "Only active categories can be assigned to new or updated products.";
      setCategoryOptions();
    } catch (error) {
      const categoryField = document.getElementById("productCategory");
      categoryField.replaceChildren(new Option("Categories unavailable", ""));
      categoryField.disabled = true;
      categoryFilter.disabled = true;
      document.getElementById("productCategoryHint").textContent =
        "Categories could not be loaded. Reload the page after the backend is available.";
      showToast(error.message || "Categories could not be loaded.");
    }
  };

  const formatPrice = (value) => `৳${new Intl.NumberFormat("en-BD", {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2
  }).format(Number(value))}`;

  const formatDate = (dateString) => new Date(`${dateString}T00:00:00`).toLocaleDateString("en-US", {
    month: "short",
    day: "numeric",
    year: "numeric"
  });

  const renderProductRow = (product) => {
    const row = makeElement("tr");
    row.dataset.productId = product.id;

    const productCell = makeElement("td");
    const productCopy = makeElement("span", "table-product-copy");
    const productName = makeElement("strong", "", product.name);
    const productDescription = makeElement("small", "", product.shortDescription);
    productCopy.append(productName, productDescription);
    const productWrap = makeElement("div", "table-product");
    if (product.images.length) {
      const image = makeElement("img", "table-product-image");
      image.src = product.images[0];
      image.crossOrigin = "use-credentials";
      image.alt = "";
      image.loading = "lazy";
      image.addEventListener("error", () => {
        image.replaceWith(makeElement("span", "table-product-placeholder"));
      }, { once: true });
      productWrap.append(image);
    } else {
      productWrap.append(makeElement("span", "table-product-placeholder"));
    }
    productWrap.append(productCopy);
    productCell.append(productWrap);

    const skuCell = makeElement("td");
    skuCell.append(makeElement("span", "product-sku", product.sku));
    const categoryCell = makeElement("td", "", product.category);
    const priceCell = makeElement("td");
    if (product.salePrice !== null) {
      const price = makeElement("span", "product-price", formatPrice(product.salePrice));
      const original = makeElement("del", "product-original-price", formatPrice(product.regularPrice));
      priceCell.append(price, original);
    } else {
      priceCell.append(makeElement("span", "product-price", formatPrice(product.regularPrice)));
    }

    const stockCell = makeElement("td");
    stockCell.append(makeElement("span", "product-stock", String(product.stock)));
    if (product.stock === 0) stockCell.append(makeElement("small", "product-stock-note out", "Out of stock"));
    else if (product.stock <= 10) stockCell.append(makeElement("small", "product-stock-note", "Low stock"));

    const statusCell = makeElement("td");
    const statusSelect = makeElement("select", `product-status-select status-${product.status}`);
    statusSelect.id = `product-status-${product.id}`;
    statusSelect.name = `productStatus-${product.id}`;
    statusSelect.dataset.statusProductId = product.id;
    statusSelect.setAttribute("aria-label", `Change status for ${product.name}`);
    [["published", "Published"], ["draft", "Draft"]].forEach(([status, label]) => {
      const option = makeElement("option", "", label);
      option.value = status;
      option.selected = product.status === status;
      statusSelect.append(option);
    });
    statusCell.append(statusSelect);

    const createdCell = makeElement("td", "", formatDate(product.created));
    const actionsCell = makeElement("td");
    const actions = makeElement("span", "product-actions");
    actions.append(
      makeIconButton("view", `View ${product.name}`, "eye"),
      makeIconButton("edit", `Edit ${product.name}`, "pencil"),
      makeIconButton("delete", `Delete ${product.name}`, "trash-2", "delete")
    );
    actionsCell.append(actions);
    row.append(productCell, skuCell, categoryCell, priceCell, stockCell, statusCell, createdCell, actionsCell);
    return row;
  };

  const renderPagination = (totalItems, pages) => {
    productPagination.replaceChildren();
    const previous = makeElement("button", "pagination-button");
    previous.type = "button";
    previous.setAttribute("aria-label", "Previous page");
    previous.disabled = currentPage <= 1;
    previous.append(makeElement("i"));
    previous.firstElementChild.setAttribute("data-lucide", "chevron-left");
    previous.addEventListener("click", () => {
      if (currentPage > 1) {
        currentPage -= 1;
        loadProducts();
      }
    });
    productPagination.append(previous);

    for (let page = 1; page <= pages; page += 1) {
      const pageButton = makeElement("button", "pagination-button", String(page));
      pageButton.type = "button";
      pageButton.setAttribute("aria-label", `Page ${page}`);
      if (page === currentPage) pageButton.setAttribute("aria-current", "page");
      pageButton.addEventListener("click", () => {
        currentPage = page;
        loadProducts();
      });
      productPagination.append(pageButton);
    }

    const next = makeElement("button", "pagination-button");
    next.type = "button";
    next.setAttribute("aria-label", "Next page");
    next.disabled = currentPage >= pages;
    next.append(makeElement("i"));
    next.firstElementChild.setAttribute("data-lucide", "chevron-right");
    next.addEventListener("click", () => {
      if (currentPage < pages) {
        currentPage += 1;
        loadProducts();
      }
    });
    productPagination.append(next);

    const start = totalItems === 0 ? 0 : (currentPage - 1) * pageSize + 1;
    const end = Math.min(currentPage * pageSize, totalItems);
    document.getElementById("productPageCount").textContent = totalItems
      ? `Showing ${start}–${end} of ${totalItems} products`
      : "No products to show";
    if (window.lucide) window.lucide.createIcons({ nodes: [productPagination] });
  };

  const render = () => {
    updateSummary();
    document.getElementById("productResultCount").textContent = String(totalProducts);
    productTableBody.replaceChildren();
    if (products.length === 0) {
      const row = makeElement("tr");
      const cell = makeElement("td");
      cell.colSpan = 8;
      const empty = makeElement("div", "product-empty-state");
      const icon = makeElement("span", "product-empty-icon");
      const iconElement = makeElement("i");
      iconElement.setAttribute("data-lucide", "search-x");
      icon.append(iconElement);
      empty.append(icon, makeElement("strong", "", "No products found"), makeElement("p", "", "Add a product or adjust your search and filters."));
      const clearButton = makeElement("button", "secondary-button", "Clear filters");
      clearButton.type = "button";
      clearButton.dataset.action = "clear-filters";
      empty.append(clearButton);
      cell.append(empty);
      row.append(cell);
      productTableBody.append(row);
    } else {
      products.forEach((product) => productTableBody.append(renderProductRow(product)));
    }

    renderPagination(totalProducts, totalPages);
    if (window.lucide) window.lucide.createIcons({ nodes: [productTableBody] });
  };

  const mapProduct = (product) => ({
    ...product,
    id: String(product.id),
    created: String(product.created || "").slice(0, 10),
    images: Array.isArray(product.images)
      ? product.images.map((image) => {
        const url = String(image.url || "");
        return url.startsWith("/api/v1")
          ? `${window.KidoNestAdminApi.baseUrl}${url}`
          : url;
      })
      : []
  });

  const loadProducts = async () => {
    const requestId = ++requestSequence;
    const query = new URLSearchParams({
      page: String(currentPage),
      limit: String(pageSize),
      q: productSearch.value.trim(),
      category: categoryFilter.value,
      status: statusFilter.value,
      stock: stockFilter.value,
      sort: sortProducts.value
    });

    productTableBody.setAttribute("aria-busy", "true");
    try {
      const response = await window.KidoNestAdminApi.request(`admin/products?${query}`);
      const result = await response.json();
      if (!response.ok || !result?.data) {
        throw new Error(result?.error?.message || "Products could not be loaded.");
      }
      if (requestId !== requestSequence) return;

      products.splice(0, products.length, ...(result.data.products || []).map(mapProduct));
      summary = result.data.summary || summary;
      totalProducts = Number(result.data.pagination?.total || 0);
      totalPages = Math.max(1, Number(result.data.pagination?.totalPages || 1));
      currentPage = Number(result.data.pagination?.page || currentPage);
      render();
    } catch (error) {
      if (requestId !== requestSequence) return;
      products.splice(0, products.length);
      totalProducts = 0;
      totalPages = 1;
      render();
      productTableBody.replaceChildren();
      const row = makeElement("tr");
      const cell = makeElement("td");
      cell.colSpan = 8;
      const message = makeElement("div", "product-empty-state");
      message.append(
        makeElement("strong", "", "Products are unavailable"),
        makeElement("p", "", error.message || "Check the backend connection and try again.")
      );
      const retryButton = makeElement("button", "secondary-button", "Try again");
      retryButton.type = "button";
      retryButton.addEventListener("click", loadProducts);
      message.append(retryButton);
      cell.append(message);
      row.append(cell);
      productTableBody.append(row);
    } finally {
      if (requestId === requestSequence) productTableBody.removeAttribute("aria-busy");
    }
  };

  const clearTemporaryImages = () => {
    temporaryImageUrls.forEach((url) => URL.revokeObjectURL(url));
    temporaryImageUrls = [];
  };

  const clearVariantEditor = () => {
    editingVariantId = null;
    variantEditor.hidden = true;
    variantFeedback.textContent = "";
    document.getElementById("variantSku").value = "";
    document.getElementById("variantSize").value = "";
    document.getElementById("variantColor").value = "";
    document.getElementById("variantPrice").value = "";
    document.getElementById("variantSalePrice").value = "";
    document.getElementById("variantStock").value = "0";
    document.getElementById("variantStock").disabled = false;
    document.getElementById("variantStatus").value = "active";
    document.getElementById("variantOptions").value = "{}";
    document.getElementById("saveVariantButton").textContent = "Save variant";
  };

  const renderVariants = (product) => {
    const variants = Array.isArray(product?.variants) ? product.variants : [];
    variantList.replaceChildren();
    document.getElementById("variantEmptyState").hidden = variants.length > 0;
    variants.forEach((variant) => {
      const card = makeElement("div", "variant-card");
      const options = Object.entries(variant.optionValues || {})
        .map(([name, value]) => `${name}: ${value}`);
      const dimensions = [
        variant.sizeLabel,
        variant.colorName,
        ...options
      ].filter(Boolean).join(" · ") || "Variant";
      const details = makeElement("div", "variant-card-details");
      details.append(
        makeElement("strong", "", `${variant.sku} · ${dimensions}`),
        makeElement(
          "small",
          "",
          `${variant.stock} in stock · ${variant.status} · ${formatPrice(variant.salePrice ?? variant.price)}`
        )
      );
      const actions = makeElement("div", "variant-card-actions");
      const editButton = makeElement("button", "secondary-button", "Edit");
      editButton.type = "button";
      editButton.dataset.variantAction = "edit";
      editButton.dataset.variantId = String(variant.id);
      const removeButton = makeElement("button", "secondary-button", "Remove");
      removeButton.type = "button";
      removeButton.dataset.variantAction = "delete";
      removeButton.dataset.variantId = String(variant.id);
      actions.append(editButton, removeButton);
      card.append(details, actions);
      variantList.append(card);
    });
  };

  const refreshCurrentProduct = async () => {
    const response = await window.KidoNestAdminApi.request(
      `admin/products/${encodeURIComponent(currentEditId)}`
    );
    const result = await response.json();
    if (!response.ok || !result?.data?.product) {
      throw new Error(result?.error?.message || "Product details could not be refreshed.");
    }
    const refreshed = mapProduct(result.data.product);
    const index = products.findIndex((product) => product.id === refreshed.id);
    if (index >= 0) products[index] = refreshed;
    render();
    renderVariants(refreshed);
    const stockField = document.getElementById("stockQuantity");
    stockField.value = refreshed.baseStock ?? refreshed.stock;
    stockField.disabled = refreshed.variants.length > 0;
    document.getElementById("stockQuantityHint").textContent = refreshed.variants.length
      ? "Variant inventory is managed in the Inventory page."
      : "Set the available stock for this simple product.";
  };

  const renderImagePreviews = (urls) => {
    imagePreviews.replaceChildren();
    urls.forEach((url, index) => {
      const wrap = makeElement("span", "image-preview-wrap");
      const image = makeElement("img", "image-preview");
      image.src = url;
      image.crossOrigin = "use-credentials";
      image.alt = `Product image preview ${index + 1}`;
      wrap.append(image);
      imagePreviews.append(wrap);
    });
  };

  const resetProductForm = () => {
    clearTemporaryImages();
    productForm.reset();
    productImages.value = "";
    imagePreviews.replaceChildren();
    formFeedback.textContent = "";
    productForm.querySelectorAll(".form-control").forEach((control) => {
      control.disabled = false;
      control.setCustomValidity("");
    });
    variantManagement.hidden = true;
    clearVariantEditor();
    variantList.replaceChildren();
  };

  const closeProductModal = () => {
    productModal.hidden = true;
    body.classList.remove("modal-open");
    resetProductForm();
    currentEditId = null;
    if (modalOpener) modalOpener.focus();
  };

  const openProductModal = (product, opener) => {
    resetProductForm();
    if (categoriesLoaded) setCategoryOptions(product?.categorySlug || "");
    modalOpener = opener || document.activeElement;
    currentEditId = product ? product.id : null;
    variantManagement.hidden = !product;
    document.getElementById("productModalTitle").textContent = product ? "Edit product" : "Add new product";
    document.getElementById("productModalSubtitle").textContent = product
      ? "Update this product catalogue item."
      : "Add details for your product catalogue.";
    document.getElementById("saveProductButton").innerHTML = product
      ? '<i data-lucide="check"></i>Save changes'
      : '<i data-lucide="check"></i>Save product';

    if (product) {
      document.getElementById("productName").value = product.name;
      document.getElementById("productSku").value = product.sku;
      document.getElementById("productCategory").value = product.categorySlug;
      document.getElementById("regularPrice").value = product.regularPrice;
      document.getElementById("salePrice").value = product.salePrice ?? "";
      document.getElementById("stockQuantity").value = product.baseStock ?? product.stock;
      document.getElementById("stockQuantity").disabled = product.variants.length > 0;
      document.getElementById("stockQuantityHint").textContent = product.variants.length
        ? "Variant inventory is managed in the Inventory page."
        : "Set the available stock for this simple product.";
      document.getElementById("productStatus").value = product.status;
      document.getElementById("shortDescription").value = product.shortDescription;
      document.getElementById("fullDescription").value = product.description;
      document.getElementById("featuredProduct").checked = product.featured;
      renderImagePreviews(product.images);
      renderVariants(product);
    }

    productModal.hidden = false;
    body.classList.add("modal-open");
    if (window.lucide) window.lucide.createIcons({ nodes: [productModal] });
    document.getElementById("productName").focus();
  };

  const appendDetail = (container, label, value, fullWidth) => {
    const item = makeElement("div", `details-item${fullWidth ? " full-width" : ""}`);
    item.append(makeElement("small", "", label), makeElement("strong", "", value));
    container.append(item);
  };

  const openDetailsModal = (product, opener) => {
    detailsProductId = product.id;
    modalOpener = opener || document.activeElement;
    const content = document.getElementById("detailsContent");
    content.replaceChildren();
    const heading = makeElement("div", "details-product-heading");
    if (product.images.length) {
      const image = makeElement("img");
      image.src = product.images[0];
      image.crossOrigin = "use-credentials";
      image.alt = "";
      heading.append(image);
    }
    const title = makeElement("div");
    title.append(makeElement("h3", "", product.name), makeElement("p", "", `${product.sku} · ${product.category}`));
    heading.append(title);
    const grid = makeElement("div", "details-grid");
    appendDetail(grid, "Status", product.status === "published" ? "Published" : "Draft", false);
    appendDetail(grid, "Stock", `${product.stock} units`, false);
    appendDetail(grid, "Regular price", formatPrice(product.regularPrice), false);
    appendDetail(grid, "Sale price", product.salePrice === null ? "Not on sale" : formatPrice(product.salePrice), false);
    appendDetail(grid, "Created", formatDate(product.created), false);
    appendDetail(grid, "Featured", product.featured ? "Yes" : "No", false);
    const shortDescription = makeElement("div", "details-item full-width");
    shortDescription.append(makeElement("small", "", "Short description"), makeElement("p", "", product.shortDescription));
    grid.append(shortDescription);
    const fullDescription = makeElement("div", "details-item full-width");
    fullDescription.append(makeElement("small", "", "Full description"), makeElement("p", "", product.description || "No full description added."));
    grid.append(fullDescription);
    if (product.images.length > 1) {
      const imageItem = makeElement("div", "details-item full-width");
      imageItem.append(makeElement("small", "", "Product images"));
      const images = makeElement("div", "details-images");
      product.images.forEach((url, index) => {
        const image = makeElement("img");
        image.src = url;
        image.crossOrigin = "use-credentials";
        image.alt = `Product image ${index + 1}`;
        images.append(image);
      });
      imageItem.append(images);
      grid.append(imageItem);
    }
    content.append(heading, grid);
    detailsModal.hidden = false;
    body.classList.add("modal-open");
    if (window.lucide) window.lucide.createIcons({ nodes: [detailsModal] });
    detailsModal.querySelector("[data-close-details-modal]").focus();
  };

  const closeDetailsModal = () => {
    detailsModal.hidden = true;
    body.classList.remove("modal-open");
    detailsProductId = null;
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
      productSearch.focus();
    }
    if (event.key === "Escape") {
      closePopovers();
      closeMobileMenu();
      if (!productModal.hidden) closeProductModal();
      if (!detailsModal.hidden) closeDetailsModal();
      if (window.matchMedia("(max-width: 600px)").matches && !productSearch.value.trim()) productSearchWrap.classList.remove("search-expanded");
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

  document.getElementById("addProductButton").addEventListener("click", (event) => openProductModal(null, event.currentTarget));
  document.querySelectorAll("[data-close-product-modal]").forEach((button) => button.addEventListener("click", closeProductModal));
  document.querySelectorAll("[data-close-details-modal]").forEach((button) => button.addEventListener("click", closeDetailsModal));
  productModal.addEventListener("click", (event) => {
    if (event.target === productModal) closeProductModal();
  });
  detailsModal.addEventListener("click", (event) => {
    if (event.target === detailsModal) closeDetailsModal();
  });

  document.getElementById("editFromDetails").addEventListener("click", (event) => {
    const product = products.find((item) => item.id === detailsProductId);
    if (!product) {
      closeDetailsModal();
      showToast("This product is no longer available.");
      return;
    }
    const opener = modalOpener;
    detailsModal.hidden = true;
    body.classList.remove("modal-open");
    openProductModal(product, opener || event.currentTarget);
  });

  productImages.addEventListener("change", () => {
    clearTemporaryImages();
    const files = Array.from(productImages.files);
    if (files.length > 5) {
      productImages.value = "";
      renderImagePreviews([]);
      formFeedback.textContent = "Choose no more than 5 product images.";
      return;
    }
    const invalidFile = files.find((file) => !file.type.startsWith("image/") || file.size > 5 * 1024 * 1024);
    if (invalidFile) {
      productImages.value = "";
      renderImagePreviews([]);
      formFeedback.textContent = "Select image files no larger than 5 MB each.";
      return;
    }
    formFeedback.textContent = "";
    temporaryImageUrls = files.map((file) => URL.createObjectURL(file));
    const existing = currentEditId ? products.find((product) => product.id === currentEditId)?.images || [] : [];
    renderImagePreviews(temporaryImageUrls.length ? temporaryImageUrls : existing);
  });

  productForm.addEventListener("input", () => {
    formFeedback.textContent = "";
    document.getElementById("productSku").setCustomValidity("");
    document.getElementById("salePrice").setCustomValidity("");
  });

  document.getElementById("addVariantButton").addEventListener("click", () => {
    clearVariantEditor();
    variantEditor.hidden = false;
    document.getElementById("variantSku").focus();
  });

  document.getElementById("cancelVariantButton").addEventListener("click", clearVariantEditor);

  document.getElementById("saveVariantButton").addEventListener("click", async (event) => {
    if (!currentEditId) return;
    const skuField = document.getElementById("variantSku");
    const optionsField = document.getElementById("variantOptions");
    variantFeedback.textContent = "";
    skuField.setCustomValidity(skuField.value.trim() ? "" : "Enter a variant SKU.");
    if (!skuField.reportValidity()) return;

    let optionValues;
    try {
      optionValues = JSON.parse(optionsField.value.trim() || "{}");
      if (!optionValues || Array.isArray(optionValues) || typeof optionValues !== "object") {
        throw new Error("Additional options must be a JSON object.");
      }
    } catch (error) {
      variantFeedback.textContent = error.message || "Additional options must be valid JSON.";
      optionsField.focus();
      return;
    }

    const payload = {
      sku: skuField.value.trim().toUpperCase(),
      sizeLabel: document.getElementById("variantSize").value.trim(),
      colorName: document.getElementById("variantColor").value.trim(),
      optionValues,
      price: document.getElementById("variantPrice").value === ""
        ? null
        : Number(document.getElementById("variantPrice").value),
      salePrice: document.getElementById("variantSalePrice").value === ""
        ? null
        : Number(document.getElementById("variantSalePrice").value),
      status: document.getElementById("variantStatus").value
    };
    if (!editingVariantId) {
      payload.stock = Number(document.getElementById("variantStock").value);
    }
    const saveButton = event.currentTarget;
    const wasEditing = Boolean(editingVariantId);
    saveButton.disabled = true;
    try {
      const variantPath = `admin/products/${encodeURIComponent(currentEditId)}/variants`;
      const response = await window.KidoNestAdminApi.request(
        editingVariantId
          ? `${variantPath}/${encodeURIComponent(editingVariantId)}`
          : variantPath,
        {
          method: editingVariantId ? "PATCH" : "POST",
          headers: { "Content-Type": "application/json" },
          body: JSON.stringify(payload)
        }
      );
      const result = await response.json();
      if (!response.ok || !result?.data?.variant) {
        throw new Error(result?.error?.message || "The variant could not be saved.");
      }
      await refreshCurrentProduct();
      clearVariantEditor();
      showToast(wasEditing ? "Variant updated." : "Variant created.");
    } catch (error) {
      variantFeedback.textContent = error.message || "The variant could not be saved.";
    } finally {
      saveButton.disabled = false;
    }
  });

  variantList.addEventListener("click", async (event) => {
    const button = event.target.closest("[data-variant-action]");
    if (!button || !currentEditId) return;
    const product = products.find((item) => item.id === currentEditId);
    const variantId = Number(button.dataset.variantId);
    const variant = product?.variants.find((item) => Number(item.id) === variantId);
    if (!variant) return;

    if (button.dataset.variantAction === "edit") {
      clearVariantEditor();
      editingVariantId = variantId;
      document.getElementById("variantSku").value = variant.sku;
      document.getElementById("variantSize").value = variant.sizeLabel;
      document.getElementById("variantColor").value = variant.colorName;
      document.getElementById("variantPrice").value = variant.priceOverride ?? "";
      document.getElementById("variantSalePrice").value = variant.salePriceOverride ?? "";
      document.getElementById("variantStock").value = variant.stock;
      document.getElementById("variantStock").disabled = true;
      document.getElementById("variantStatus").value = variant.status;
      document.getElementById("variantOptions").value = JSON.stringify(
        Array.isArray(variant.optionValues) && variant.optionValues.length === 0
          ? {}
          : variant.optionValues || {},
        null,
        2
      );
      document.getElementById("saveVariantButton").textContent = "Save changes";
      variantEditor.hidden = false;
      document.getElementById("variantSku").focus();
      return;
    }

    if (!window.confirm(`Remove variant ${variant.sku}?`)) return;
    button.disabled = true;
    try {
      const response = await window.KidoNestAdminApi.request(
        `admin/products/${encodeURIComponent(currentEditId)}/variants/${encodeURIComponent(variantId)}`,
        { method: "DELETE" }
      );
      const result = await response.json();
      if (!response.ok || !result?.data?.deleted) {
        throw new Error(result?.error?.message || "The variant could not be removed.");
      }
      await refreshCurrentProduct();
      showToast("Variant removed.");
    } catch (error) {
      button.disabled = false;
      showToast(error.message || "The variant could not be removed.");
    }
  });

  productForm.addEventListener("submit", async (event) => {
    event.preventDefault();
    const nameField = document.getElementById("productName");
    const skuField = document.getElementById("productSku");
    const regularPriceField = document.getElementById("regularPrice");
    const salePriceField = document.getElementById("salePrice");
    const stockField = document.getElementById("stockQuantity");
    skuField.setCustomValidity("");
    salePriceField.setCustomValidity("");
    formFeedback.textContent = "";

    const normalizedSku = skuField.value.trim().toUpperCase();
    const regularPrice = Number(regularPriceField.value);
    const salePriceValue = salePriceField.value.trim();
    const salePrice = salePriceValue === "" ? null : Number(salePriceValue);
    if (salePrice !== null && salePrice >= regularPrice) {
      salePriceField.setCustomValidity("Sale price must be lower than the regular price.");
      formFeedback.textContent = "Sale price must be lower than regular price.";
      salePriceField.reportValidity();
      return;
    }

    if (!productForm.reportValidity()) {
      formFeedback.textContent = "Check the required fields and correct any highlighted values.";
      return;
    }

    const productData = {
      name: nameField.value.trim(),
      sku: normalizedSku,
      category: document.getElementById("productCategory").value,
      regularPrice,
      salePrice,
      stock: Number(stockField.value),
      status: document.getElementById("productStatus").value,
      shortDescription: document.getElementById("shortDescription").value.trim(),
      description: document.getElementById("fullDescription").value.trim(),
      featured: document.getElementById("featuredProduct").checked
    };

    const saveButton = document.getElementById("saveProductButton");
    saveButton.disabled = true;
    formFeedback.textContent = "";
    try {
      const requestOptions = { method: currentEditId ? "PATCH" : "POST" };
      if (productImages.files.length) {
        const formData = new FormData();
        formData.append("product", JSON.stringify(productData));
        Array.from(productImages.files).forEach((file) => formData.append("images[]", file));
        requestOptions.body = formData;
      } else {
        requestOptions.headers = { "Content-Type": "application/json" };
        requestOptions.body = JSON.stringify(productData);
      }

      const path = currentEditId
        ? `admin/products/${encodeURIComponent(currentEditId)}`
        : "admin/products";
      const response = await window.KidoNestAdminApi.request(path, requestOptions);
      const result = await response.json();
      if (!response.ok || !result?.data?.product) {
        formFeedback.textContent = result?.error?.message || "The product could not be saved.";
        return;
      }

      const wasEditing = Boolean(currentEditId);
      temporaryImageUrls = [];
      currentPage = 1;
      closeProductModal();
      await loadProducts();
      showToast(wasEditing ? "Product updated." : "Product created.");
    } catch (error) {
      formFeedback.textContent = error.message || "The product could not be saved.";
    } finally {
      saveButton.disabled = false;
    }
  });

  productTableBody.addEventListener("click", async (event) => {
    const actionButton = event.target.closest("[data-action]");
    if (!actionButton) return;
    if (actionButton.dataset.action === "clear-filters") {
      productSearch.value = "";
      categoryFilter.value = "";
      statusFilter.value = "";
      stockFilter.value = "";
      sortProducts.value = "created-desc";
      currentPage = 1;
      loadProducts();
      return;
    }

    const row = actionButton.closest("[data-product-id]");
    const product = products.find((item) => item.id === row?.dataset.productId);
    if (!product) return;
    if (actionButton.dataset.action === "view") openDetailsModal(product, actionButton);
    if (actionButton.dataset.action === "edit") openProductModal(product, actionButton);
    if (actionButton.dataset.action === "delete") {
      if (!window.confirm(`Delete “${product.name}” from the product catalogue? This cannot be undone.`)) return;
      actionButton.disabled = true;
      try {
        const response = await window.KidoNestAdminApi.request(
          `admin/products/${encodeURIComponent(product.id)}`,
          { method: "DELETE" }
        );
        const result = await response.json();
        if (!response.ok || !result?.data?.deleted) {
          throw new Error(result?.error?.message || "The product could not be deleted.");
        }
        if (currentPage > 1 && products.length === 1) currentPage -= 1;
        await loadProducts();
        showToast("Product deleted.");
      } catch (error) {
        actionButton.disabled = false;
        showToast(error.message || "The product could not be deleted.");
      }
    }
  });

  productTableBody.addEventListener("change", async (event) => {
    const statusSelect = event.target.closest("[data-status-product-id]");
    if (!statusSelect) return;
    const product = products.find((item) => item.id === statusSelect.dataset.statusProductId);
    if (!product) return;
    statusSelect.disabled = true;
    try {
      const response = await window.KidoNestAdminApi.request(
        `admin/products/${encodeURIComponent(product.id)}`,
        {
          method: "PATCH",
          headers: { "Content-Type": "application/json" },
          body: JSON.stringify({ status: statusSelect.value })
        }
      );
      const result = await response.json();
      if (!response.ok || !result?.data?.product) {
        throw new Error(result?.error?.message || "Product status could not be updated.");
      }
      await loadProducts();
      showToast(`${product.name} status changed to ${statusSelect.value === "published" ? "Published" : "Draft"}.`);
    } catch (error) {
      statusSelect.disabled = false;
      statusSelect.value = product.status;
      showToast(error.message || "Product status could not be updated.");
    }
  });

  productSearch.addEventListener("input", () => {
    currentPage = 1;
    window.clearTimeout(searchTimer);
    searchTimer = window.setTimeout(loadProducts, 250);
  });
  [categoryFilter, statusFilter, stockFilter, sortProducts].forEach((control) => {
    control.addEventListener("change", () => {
      currentPage = 1;
      loadProducts();
    });
  });

  productSearchWrap.addEventListener("click", (event) => {
    if (window.matchMedia("(max-width: 600px)").matches
      && !productSearchWrap.classList.contains("search-expanded")) {
      event.preventDefault();
      productSearchWrap.classList.add("search-expanded");
      productSearch.focus();
    }
  });
  productSearch.addEventListener("blur", () => {
    if (!productSearch.value.trim()) productSearchWrap.classList.remove("search-expanded");
  });

  window.addEventListener("resize", () => {
    if (window.innerWidth > 600) closeMobileMenu();
  });

  if (sidebar) {
    sidebar.addEventListener("click", (event) => {
      if (event.target.closest(".nav-link.active")) closeMobileMenu();
    });
  }

  loadProductCategories().then(loadProducts);
})();
