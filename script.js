const productCollections = {
  boys: {
    name: "Boys",
    eyebrow: "MADE FOR LITTLE ADVENTURES",
    description: "Easygoing looks for big ideas and busy little days.",
  },
  girls: {
    name: "Girls",
    eyebrow: "MADE FOR SPINNING, SKIPPING & SMILING",
    description: "Playful pieces for every little kind of wonderful.",
  },
  baby: {
    name: "Baby",
    eyebrow: "SOFT LITTLE STARTS",
    description: "Sweet, cozy little looks for the tiniest nest explorers.",
  },
  "new-in": {
    name: "New In",
    eyebrow: "FRESH FROM THE NEST",
    description: "Just-discovered favorites for their next little adventure.",
  }
};

const categoryOrder = ["boys", "girls", "baby", "new-in"];
const productToneNames = ["peach", "blue", "lilac", "mint"];
const archiveGrid = document.querySelector("[data-category-archive-grid]");
if (archiveGrid) {
  archiveGrid.dataset.categoryArchiveGrid = new URLSearchParams(window.location.search).get("category") || "";
}

function formatPrice(price) {
  const text = String(price ?? "0");
  const [whole, fraction = ""] = text.split(".");
  const grouped = new Intl.NumberFormat("en-BD").format(Number(whole));
  const decimals = fraction.padEnd(2, "0").slice(0, 2);
  return `৳${grouped}${decimals === "00" ? "" : `.${decimals}`}`;
}

function priceToCents(price) {
  const [whole, fraction = ""] = String(price ?? "0").split(".");
  return BigInt(whole || "0") * 100n + BigInt(fraction.padEnd(2, "0").slice(0, 2));
}

function centsToPrice(cents) {
  const value = BigInt(cents);
  return `${value / 100n}.${String(value % 100n).padStart(2, "0")}`;
}

function escapeHTML(value) {
  return String(value ?? "").replace(/[&<>"']/gu, (character) => ({
    "&": "&amp;",
    "<": "&lt;",
    ">": "&gt;",
    '"': "&quot;",
    "'": "&#39;",
  })[character]);
}

function setCatalogMessage(grid, message) {
  const paragraph = document.createElement("p");
  paragraph.className = "catalog-state";
  paragraph.setAttribute("role", "status");
  paragraph.textContent = message;
  grid.replaceChildren(paragraph);
}

const publicCatalogApiBase = (window.KIDONEST_API_BASE
  || (window.location.hostname === "localhost" || window.location.hostname === "127.0.0.1"
    ? "http://127.0.0.1:8000/api/v1"
    : "https://samba-clear-enough-about.trycloudflare.com/api/v1")).replace(/\/+$/u, "");

async function fetchPublicCatalog(path) {
  const response = await fetch(`${publicCatalogApiBase}/store${path}`, {
    headers: { Accept: "application/json" },
  });
  if (!response.ok) throw new Error("The catalog request failed.");
  const body = await response.json();
  if (!body.data) throw new Error("The catalog response was invalid.");
  return body.data;
}

function resolveApiAssetUrl(url) {
  if (!url) return "";
  if (!url.startsWith("/api/v1")) return url;
  const apiOrigin = publicCatalogApiBase.replace(/\/api\/v1$/u, "");
  return `${apiOrigin}${url}`;
}

function escapeTextElement(value) {
  return String(value == null ? "" : value);
}

for (const category of categoryOrder) {
  const collection = productCollections[category];
  const homeGrid = document.querySelector(`[data-category-grid="${category}"]`);
  if (homeGrid) setCatalogMessage(homeGrid, "Loading current products…");

  if (archiveGrid && archiveGrid.dataset.categoryArchiveGrid === category) {
    archiveGrid.setAttribute("aria-label", `${collection.name} product collection`);
    document.querySelector("#archive-title").textContent = `${collection.name} collection`;
    document.querySelector("#archive-description").textContent = collection.description;
    document.querySelector("#archive-eyebrow").textContent = collection.eyebrow;
    document.title = `${collection.name} Collection — KidoNest`;
    document.querySelectorAll("[data-archive-link]").forEach((link) => {
      if (link.dataset.archiveLink === category) link.setAttribute("aria-current", "page");
    });
  }
}

if (archiveGrid && !productCollections[archiveGrid.dataset.categoryArchiveGrid]) {
  document.querySelector("#archive-title").textContent = "Choose a little collection";
  document.querySelector("#archive-description").textContent = "Pick a collection to find their next favorite.";
  document.querySelector("#archive-eyebrow").textContent = "A LITTLE SOMETHING FOR EVERYONE";
  archiveGrid.hidden = true;
}

const productLookup = new Map();

const searchPage = document.querySelector("[data-search-page]");
if (searchPage) {
  const searchForm = searchPage.querySelector("[data-search-form]");
  const searchInput = searchPage.querySelector("[data-search-query]");
  const resultsGrid = searchPage.querySelector("[data-search-results]");
  const resultMessage = searchPage.querySelector("[data-search-message]");
  const query = new URLSearchParams(window.location.search).get("q")?.trim() || "";

  searchInput.value = query;
  resultMessage.textContent = query ? "Searching the current catalog…" : "Search all the little favorites in our collection.";
  searchPage.querySelector("[data-search-empty]").hidden = true;
  searchForm.addEventListener("submit", (event) => {
    event.preventDefault();
    const nextQuery = searchInput.value.trim();
    if (!nextQuery) {
      searchInput.focus();
      return;
    }
    window.location.href = `search.html?${new URLSearchParams({ q: nextQuery })}`;
  });
}

const CART_STORAGE_KEY = "kidonest-cart";
let legacyCartNotice = false;
let cart = [];
try {
  const savedCart = JSON.parse(localStorage.getItem(CART_STORAGE_KEY) || "[]");
  if (Array.isArray(savedCart) && savedCart.every((item) =>
    item && typeof item.variantId === "string" && Number.isInteger(item.quantity) && item.quantity > 0
  )) {
    cart = savedCart;
  } else if (Array.isArray(savedCart) && savedCart.length) {
    legacyCartNotice = true;
    localStorage.removeItem(CART_STORAGE_KEY);
  }
} catch {
  legacyCartNotice = true;
  localStorage.removeItem(CART_STORAGE_KEY);
}
let cartLoaded = false;
let storeCsrfToken = "";
let shippingQuote = null;
let shippingQuoteMessage = "";
let shippingQuoteRequest = 0;
let appliedCouponCode = "";
let couponPreview = null;
let couponPreviewKey = "";
let couponPreviewRequest = 0;
let couponPreviewPending = false;
let couponPreviewMessage = "";
let checkoutAttempt = null;
const wishlist = new Set();
const cartCount = document.querySelector(".cart-count");
const wishlistCount = document.querySelector(".wishlist-count");
const toast = document.querySelector(".toast");
let toastTimer;

function showToast(message) {
  toast.textContent = message;
  toast.classList.add("is-visible");
  clearTimeout(toastTimer);
  toastTimer = setTimeout(() => toast.classList.remove("is-visible"), 2600);
}

function updateCounts() {
  const cartQuantity = cart.reduce((total, item) => total + item.quantity, 0);
  cartCount.textContent = cartQuantity;
  wishlistCount.textContent = wishlist.size;
  document.querySelector(".cart-toggle").setAttribute("aria-label", `Shopping bag, ${cartQuantity} items`);
  document.querySelector(".wishlist-toggle").setAttribute("aria-label", `Wishlist, ${wishlist.size} items`);
}

function saveCart() {
  localStorage.setItem(CART_STORAGE_KEY, JSON.stringify(cart));
}

function cartSubtotal() {
  return centsToPrice(cart.reduce((total, item) => total + priceToCents(item.unitPrice) * BigInt(item.quantity), 0n));
}

async function storeApiRequest(path, options = {}) {
  const headers = { Accept: "application/json" };
  if (options.body) headers["Content-Type"] = "application/json";
  if (options.csrf !== false && options.method && options.method !== "GET") {
    headers["X-CSRF-Token"] = storeCsrfToken;
  }
  const response = await fetch(`${publicCatalogApiBase}${path}`, {
    method: options.method || "GET",
    credentials: "include",
    headers,
    ...(options.body ? { body: JSON.stringify(options.body) } : {}),
  });
  const payload = await response.json().catch(() => ({}));
  if (!response.ok) {
    throw new Error(payload.error?.message || "The request could not be completed.");
  }
  return payload.data || {};
}

function updateServerCart(items) {
  cart = Array.isArray(items) ? items : [];
  cartLoaded = true;
  shippingQuote = null;
  shippingQuoteMessage = "";
  saveCart();
  updateCounts();
  renderCart();
  renderCheckout();
  if (document.querySelector("[data-checkout-page]")) void refreshShippingQuote();
}

async function loadServerCart() {
  const result = await storeApiRequest("/store/cart");
  storeCsrfToken = result.csrfToken || "";
  updateServerCart(result.items);
}

async function ensureServerCart() {
  if (!cartLoaded) await loadServerCart();
}

function renderCart() {
  const cartPage = document.querySelector("[data-cart-page]");
  if (!cartPage) return;

  const itemsContainer = cartPage.querySelector("[data-cart-items]");
  const emptyState = cartPage.querySelector("[data-cart-empty]");
  const summary = cartPage.querySelector("[data-cart-summary]");
  const checkoutLink = cartPage.querySelector("[data-cart-checkout]");

  itemsContainer.innerHTML = cart.map((item, index) => {
    const category = productCollections[item.categorySlug]?.name || "KidoNest collection";
    const productUrl = `product.html?${new URLSearchParams({
      category: item.categorySlug || "new-in",
      product: item.productSlug || "",
    })}`;
    const optionSummary = [
      item.sizeLabel,
      item.colorName,
      ...Object.entries(item.optionValues || {}).map(([key, value]) => `${key}: ${value}`),
    ].filter(Boolean).map(escapeHTML).join(" · ");
    return `<article class="cart-line" data-cart-index="${index}">
      <a class="cart-line-image" href="${escapeHTML(productUrl)}">
        <img src="${escapeHTML(resolveApiAssetUrl(item.imageUrl) || "assets/kids-little.jpg")}" alt="${escapeHTML(item.productName)} product photo">
      </a>
      <div class="cart-line-details">
        <a class="cart-line-title" href="${escapeHTML(productUrl)}">${escapeHTML(item.productName)}</a>
        <span class="cart-line-category">${escapeHTML(category)}</span>
        <span class="cart-size-label">${optionSummary || "Standard option"}</span>
        ${item.available ? "" : '<span class="cart-unavailable">This option is no longer available in the requested quantity.</span>'}
      </div>
      <div class="cart-line-actions">
        <strong>${item.unitPrice == null ? "Unavailable" : formatPrice(item.unitPrice)}</strong>
        <label class="sr-only" for="cart-quantity-${index}">Quantity for ${escapeHTML(item.productName)}</label>
        <input id="cart-quantity-${index}" type="number" min="1" max="99" value="${item.quantity}" data-cart-quantity>
        <button class="cart-remove" type="button" data-cart-remove>Remove</button>
      </div>
    </article>`;
  }).join("");

  emptyState.hidden = cart.length > 0;
  summary.hidden = cart.length === 0;
  checkoutLink.hidden = cart.length === 0;
  cartPage.querySelector("[data-cart-count]").textContent = `${cart.reduce((total, item) => total + item.quantity, 0)} ${cart.reduce((total, item) => total + item.quantity, 0) === 1 ? "item" : "items"}`;
  cartPage.querySelector("[data-cart-subtotal]").textContent = formatPrice(cartSubtotal());
  const notice = cartPage.querySelector("[data-cart-message]");
  if (notice) {
    notice.textContent = legacyCartNotice
      ? "Your saved bag contained preview-only items. Add available options from the live catalog to continue."
      : "";
  }
}

function renderCheckout() {
  const checkoutPage = document.querySelector("[data-checkout-page]");
  if (!checkoutPage) return;

  const checkoutItems = checkoutPage.querySelector("[data-checkout-items]");
  const emptyState = checkoutPage.querySelector("[data-checkout-empty]");
  const form = checkoutPage.querySelector("[data-checkout-form]");
  const submitButton = checkoutPage.querySelector("[data-checkout-submit]");
  const summary = checkoutPage.querySelector("[data-checkout-summary]");
  const hasItems = cart.length > 0;

  checkoutItems.innerHTML = cart.map((item) => {
    const option = [item.sizeLabel, item.colorName].filter(Boolean).map(escapeHTML).join(" · ");
    const lineTotal = item.unitPrice == null ? null : centsToPrice(priceToCents(item.unitPrice) * BigInt(item.quantity));
    return `<li><span>${escapeHTML(item.productName)}${option ? ` · ${option}` : ""} × ${item.quantity}${item.available ? "" : " · unavailable"}</span><strong>${lineTotal == null ? "—" : formatPrice(lineTotal)}</strong></li>`;
  }).join("");
  emptyState.hidden = hasItems;
  form.hidden = !hasItems;
  summary.hidden = !hasItems;
  const available = cart.every((item) => item.available && item.productAvailable && item.unitPrice != null);
  const couponInput = form.elements.couponCode;
  const couponCode = String(couponInput?.value || "").trim().toUpperCase();
  if (appliedCouponCode && cartLoaded) void refreshCouponPreview();
  const couponPendingOrInvalid = Boolean(
    appliedCouponCode && (couponCode !== appliedCouponCode || !couponPreview?.valid)
  );
  submitButton.disabled = !cartLoaded || !hasItems || !available || !shippingQuote || couponPendingOrInvalid;
  checkoutPage.querySelector("[data-checkout-subtotal]").textContent = formatPrice(cartSubtotal());
  checkoutPage.querySelector("[data-checkout-delivery]").textContent = shippingQuote
    ? formatPrice(shippingQuote.deliveryTotal)
    : "Enter delivery area";
  const discountRow = checkoutPage.querySelector("[data-checkout-discount-row]");
  const discountCents = appliedCouponCode && couponPreview?.valid
    ? priceToCents(couponPreview.discountAmount)
    : 0n;
  discountRow.hidden = discountCents === 0n;
  checkoutPage.querySelector("[data-checkout-discount]").textContent = `−${formatPrice(centsToPrice(discountCents))}`;
  const grandTotal = shippingQuote
    ? centsToPrice(priceToCents(cartSubtotal()) + priceToCents(shippingQuote.deliveryTotal) - discountCents)
    : cartSubtotal();
  checkoutPage.querySelector("[data-checkout-total]").textContent = formatPrice(grandTotal);
  const couponMessage = checkoutPage.querySelector("[data-coupon-message]");
  if (couponMessage) {
    couponMessage.textContent = appliedCouponCode ? couponPreviewMessage : "";
    couponMessage.classList.toggle("is-error", Boolean(appliedCouponCode && couponPreview && !couponPreview.valid));
  }
  const message = checkoutPage.querySelector("[data-checkout-message]");
  if (message) {
    message.textContent = !cartLoaded
      ? "Connecting to the secure shopping bag…"
      : shippingQuoteMessage;
  }
}

async function refreshCouponPreview() {
  const checkoutPage = document.querySelector("[data-checkout-page]");
  const form = checkoutPage?.querySelector("[data-checkout-form]");
  if (!checkoutPage || !form || !appliedCouponCode || !cartLoaded || !cart.length) return;
  const district = String(form.elements.district?.value || "").trim();
  const area = String(form.elements.area?.value || "").trim();
  const requestKey = [appliedCouponCode, cartSubtotal(), district, area].join("|");
  if (requestKey === couponPreviewKey && (couponPreview || couponPreviewPending)) return;

  const requestId = ++couponPreviewRequest;
  couponPreviewKey = requestKey;
  couponPreviewPending = true;
  couponPreview = null;
  couponPreviewMessage = "Checking coupon eligibility…";
  renderCheckout();
  try {
    const result = await storeApiRequest("/store/coupons/preview", {
      method: "POST",
      body: { code: appliedCouponCode, district, area }
    });
    if (requestId !== couponPreviewRequest) return;
    couponPreviewPending = false;
    couponPreview = result.preview;
    couponPreviewMessage = couponPreview.valid
      ? `${couponPreview.couponCode} applied.`
      : (couponPreview.error || "This coupon cannot be used for your order.");
  } catch (error) {
    if (requestId !== couponPreviewRequest) return;
    couponPreviewPending = false;
    couponPreview = { valid: false };
    couponPreviewMessage = error.message || "Coupon validation is temporarily unavailable.";
  }
  renderCheckout();
}

async function refreshShippingQuote() {
  const checkoutPage = document.querySelector("[data-checkout-page]");
  const form = checkoutPage?.querySelector("[data-checkout-form]");
  if (!checkoutPage || !form || !cartLoaded || !cart.length) return;
  const district = String(form.elements.district?.value || "").trim();
  const area = String(form.elements.area?.value || "").trim();
  if (!district || !area) {
    shippingQuote = null;
    shippingQuoteMessage = "Enter your district and area to calculate delivery.";
    renderCheckout();
    void refreshCouponPreview();
    return;
  }
  const requestId = ++shippingQuoteRequest;
  shippingQuote = null;
  shippingQuoteMessage = "Checking delivery availability…";
  renderCheckout();
  const query = new URLSearchParams({
    district,
    area,
    subtotal: cartSubtotal(),
  });
  try {
    const result = await storeApiRequest(`/store/shipping/quote?${query}`, { csrf: false });
    if (requestId !== shippingQuoteRequest) return;
    shippingQuote = result.quote;
    shippingQuoteMessage = "";
  } catch (error) {
    if (requestId !== shippingQuoteRequest) return;
    shippingQuote = null;
    shippingQuoteMessage = error.message || "Delivery is not available for this area yet.";
  }
  renderCheckout();
  void refreshCouponPreview();
}

async function addToCart(button) {
  const product = productLookup.get(button.dataset.productId);
  if (!product?.slug) {
    showToast("This preview item cannot be ordered. Refresh and choose a live catalog product.");
    return;
  }
  try {
    let detail = product;
    if (!Array.isArray(detail.variants)) {
      const result = await fetchPublicCatalog(`/products/${encodeURIComponent(product.slug)}`);
      detail = result?.product;
      if (!detail) throw new Error("This product is unavailable. Please refresh and try again.");
      product.variants = detail.variants;
    }
    const variants = (detail.variants || []).filter((variant) => variant.inStock);
    if (!variants.length) throw new Error("This product option is currently out of stock.");
    let matching = variants;
    const detailPage = document.querySelector("[data-product-detail]");
    if (detailPage?.dataset.productSlug === product.slug) {
      const controls = [...detailPage.querySelectorAll("[data-variant-option]")];
      for (const control of controls) {
        if (!control.value && control.required) {
          control.focus();
          throw new Error(`Choose ${control.dataset.variantLabel || "an option"} to continue.`);
        }
        if (control.value) {
          const value = control.value === "__none" ? "" : control.value;
          matching = matching.filter((variant) => {
            if (control.dataset.variantOption === "sizeLabel") return variant.sizeLabel === value;
            if (control.dataset.variantOption === "colorName") return (variant.colorName || "") === value;
            return String(variant.optionValues?.[control.dataset.variantOption] ?? "") === value;
          });
        }
      }
    }
    if (matching.length !== 1) {
      const category = product.category || button.dataset.category || "new-in";
      window.location.href = `product.html?${new URLSearchParams({ category, product: product.slug })}`;
      return;
    }
    await ensureServerCart();
    const result = await storeApiRequest("/store/cart/items", {
      method: "POST",
      body: { variantId: matching[0].publicId, quantity: 1 },
    });
    updateServerCart(result.items);
    showToast(`${product.name || detail.name} added to your bag.`);
  } catch (error) {
    showToast(error.message || "The item could not be added to your bag.");
  }
}

document.addEventListener("click", (event) => {
  const button = event.target.closest("[data-add]");
  if (button) {
    void addToCart(button);
  }
});

document.addEventListener("change", async (event) => {
  const line = event.target.closest("[data-cart-index]");
  if (!line) return;
  const index = Number(line.dataset.cartIndex);
  const item = cart[index];
  if (!item) return;
  if (!event.target.matches("[data-cart-quantity]")) return;
  const quantity = Math.max(1, Math.min(99, Number(event.target.value) || 1));
  try {
    const result = await storeApiRequest(`/store/cart/items/${encodeURIComponent(item.itemId)}`, {
      method: "PATCH",
      body: { quantity },
    });
    updateServerCart(result.items);
  } catch (error) {
    showToast(error.message || "The quantity could not be updated.");
    await loadServerCart();
  }
});

document.addEventListener("click", async (event) => {
  const removeButton = event.target.closest("[data-cart-remove]");
  if (!removeButton) return;
  const line = removeButton.closest("[data-cart-index]");
  const index = Number(line.dataset.cartIndex);
  const item = cart[index];
  if (!item?.itemId) return;
  try {
    const result = await storeApiRequest(`/store/cart/items/${encodeURIComponent(item.itemId)}`, { method: "DELETE" });
    updateServerCart(result.items);
  } catch (error) {
    showToast(error.message || "The item could not be removed.");
  }
});

updateCounts();
renderCart();
renderCheckout();
const trackingPageRequest = new URLSearchParams(window.location.search).has("order");
if (
  document.querySelector("[data-cart-page]") ||
  (document.querySelector("[data-checkout-page]") && !trackingPageRequest)
) {
  loadServerCart().catch((error) => {
    const message = document.querySelector("[data-checkout-message]") || document.querySelector("[data-cart-message]");
    if (message) message.textContent = error.message || "The secure shopping bag could not be loaded.";
  });
}

document.addEventListener("click", (event) => {
  const button = event.target.closest("[data-wish]");
  if (!button) return;
    const product = button.dataset.wish;
    if (wishlist.has(product)) {
      wishlist.delete(product);
      button.classList.remove("is-saved");
      button.textContent = "♡";
      button.setAttribute("aria-label", `Add ${product} to wishlist`);
      showToast(`${product} removed from your wishlist.`);
    } else {
      wishlist.add(product);
      button.classList.add("is-saved");
      button.textContent = "♥";
      button.setAttribute("aria-label", `Remove ${product} from wishlist`);
      showToast(`${product} saved to your wishlist.`);
    }
    updateCounts();
});

const productDetail = document.querySelector("[data-product-detail]");

const adventureDetails = {
  explore: {
    title: "Ready, set, explore!",
    description: "Easy favorites for little legs that never stop moving.",
    image: "assets/kids-boys.jpg",
    alt: "KidoNest children ready for a little outdoor adventure",
    category: "boys"
  },
  twirl: {
    title: "A little twirl, a lot of joy.",
    description: "Playful, easygoing looks made for their own kind of magic.",
    image: "assets/kids-girls.jpg",
    alt: "KidoNest girls sharing a playful, colorful moment",
    category: "girls"
  },
  surprise: {
    title: "A little bit of everything.",
    description: "A happy mix of little favorites for whatever today brings.",
    image: "assets/kids-play.jpg",
    alt: "KidoNest children together in a mix of colorful outfits",
    category: "new-in"
  }
};
const visitedAdventures = new Set();
const adventurePicture = document.querySelector(".adventure-picture");
const adventureImage = document.querySelector(".adventure-image");
const adventureTitle = document.querySelector(".adventure-title");
const adventureDescription = document.querySelector(".adventure-description");
const adventureProgress = document.querySelector(".progress-message");
let selectedAdventure = "explore";

document.querySelectorAll(".adventure-choice").forEach((button) => {
  button.addEventListener("click", () => {
    const choice = button.dataset.adventure;
    const details = adventureDetails[choice];
    if (!details) return;

    selectedAdventure = choice;
    visitedAdventures.add(choice);
    document.querySelectorAll(".adventure-choice").forEach((option) => {
      const isActive = option === button;
      option.classList.toggle("is-active", isActive);
      option.setAttribute("aria-pressed", String(isActive));
    });

    adventureTitle.textContent = details.title;
    adventureDescription.textContent = details.description;
    adventureImage.src = details.image;
    adventureImage.alt = details.alt;
    adventurePicture.classList.remove("has-switched");
    requestAnimationFrame(() => adventurePicture.classList.add("has-switched"));

    document.querySelectorAll(".progress-stars i").forEach((star, index) => {
      star.classList.toggle("is-collected", index < visitedAdventures.size);
    });
    adventureProgress.textContent = visitedAdventures.size === 3
      ? "Style scout badge earned — all 3 moods explored!"
      : `${visitedAdventures.size} of 3 little moods explored`;

    if (visitedAdventures.size === 3) {
      showToast("Style scout badge earned — you explored every little mood!");
    }
  });
});

const adventureCta = document.querySelector(".adventure-cta");
if (adventureCta) {
  adventureCta.addEventListener("click", () => {
    const category = adventureDetails[selectedAdventure].category;
    document.querySelector(`#${category}`).scrollIntoView({ behavior: "smooth" });
  });
}

const menuToggle = document.querySelector(".mobile-menu-toggle");
const nav = document.querySelector(".main-nav");
menuToggle.addEventListener("click", () => {
  const isOpen = nav.classList.toggle("is-open");
  menuToggle.setAttribute("aria-expanded", String(isOpen));
  menuToggle.setAttribute("aria-label", isOpen ? "Close menu" : "Open menu");
});
nav.querySelectorAll("a").forEach((link) => {
  link.addEventListener("click", () => {
    nav.classList.remove("is-open");
    menuToggle.setAttribute("aria-expanded", "false");
    menuToggle.setAttribute("aria-label", "Open menu");
  });
});

const searchPanel = document.querySelector(".search-panel");
document.querySelector(".search-toggle").addEventListener("click", () => {
  const isOpen = searchPanel.classList.toggle("is-open");
  searchPanel.setAttribute("aria-hidden", String(!isOpen));
  if (isOpen) {
    const headerSearch = document.querySelector("#site-search");
    const query = new URLSearchParams(window.location.search).get("q");
    if (query && searchPage) headerSearch.value = query;
    headerSearch.focus();
  }
});
document.querySelector(".search-submit").addEventListener("click", () => {
  const query = document.querySelector("#site-search").value.trim();
  if (!query) {
    document.querySelector("#site-search").focus();
    return;
  }
  window.location.href = `search.html?${new URLSearchParams({ q: query })}`;
});
document.querySelector("#site-search").addEventListener("keydown", (event) => {
  if (event.key === "Enter") {
    event.preventDefault();
    document.querySelector(".search-submit").click();
  }
});

document.querySelector(".cart-toggle").addEventListener("click", () => {
  window.location.href = "cart.html";
});
document.querySelector(".wishlist-toggle").addEventListener("click", () => {
  showToast(wishlist.size ? `${wishlist.size} saved favorite${wishlist.size === 1 ? "" : "s"}.` : "Your wishlist is ready for favorites.");
});
const newsletterForm = document.querySelector(".newsletter-form");
if (newsletterForm) {
  newsletterForm.addEventListener("submit", (event) => {
    event.preventDefault();
    const email = document.querySelector("#newsletter-email");
    if (!email.checkValidity()) {
      email.reportValidity();
      return;
    }
    showToast("Thanks for joining the nest. You're on the list!");
    event.currentTarget.reset();
  });
}

const checkoutForm = document.querySelector("[data-checkout-form]");
if (checkoutForm) {
  checkoutForm.addEventListener("input", (event) => {
    checkoutAttempt = null;
    sessionStorage.removeItem("kidonest.checkout.attempt");
    if (event.target.matches('[name="couponCode"]')) {
      appliedCouponCode = "";
      couponPreview = null;
      couponPreviewKey = "";
      couponPreviewPending = false;
      couponPreviewRequest += 1;
      couponPreviewMessage = "";
      renderCheckout();
    }
  });
  checkoutForm.addEventListener("change", (event) => {
    if (event.target.matches('[name="district"], [name="area"]')) void refreshShippingQuote();
  });
  checkoutForm.addEventListener("submit", async (event) => {
    event.preventDefault();
    const message = document.querySelector("[data-checkout-message]");
    const submitButton = checkoutForm.querySelector("[data-checkout-submit]");
    submitButton.disabled = true;
    message.textContent = "";
    try {
      await ensureServerCart();
      if (!cart.length) throw new Error("Your bag is empty. Add a product before continuing.");
      if (cart.some((item) => !item.available || !item.productAvailable || item.unitPrice == null)) {
        throw new Error("One or more items are unavailable or no longer in stock.");
      }
      const enteredCouponCode = String(checkoutForm.elements.couponCode?.value || "").trim().toUpperCase();
      if (enteredCouponCode && enteredCouponCode !== appliedCouponCode) {
        throw new Error("Apply and verify your coupon before placing the order.");
      }
      if (appliedCouponCode && !couponPreview?.valid) {
        throw new Error(couponPreviewMessage || "The coupon is not available for this order.");
      }
      if (!shippingQuote) await refreshShippingQuote();
      if (!shippingQuote) throw new Error(shippingQuoteMessage || "Delivery is not available for this area.");

      const formData = new FormData(checkoutForm);
      let existingAttempt;
      try {
        existingAttempt = JSON.parse(sessionStorage.getItem("kidonest.checkout.attempt") || "null");
      } catch {
        existingAttempt = null;
      }
      if (
        !checkoutAttempt &&
        existingAttempt &&
        typeof existingAttempt.idempotencyKey === "string" &&
        typeof existingAttempt.trackingToken === "string"
      ) {
        checkoutAttempt = existingAttempt;
      }
      if (!checkoutAttempt) {
        const bytes = new Uint8Array(32);
        window.crypto.getRandomValues(bytes);
        const trackingToken = btoa(String.fromCharCode(...bytes))
          .replace(/\+/gu, "-")
          .replace(/\//gu, "_")
          .replace(/=+$/gu, "");
        checkoutAttempt = {
          idempotencyKey: window.crypto.randomUUID(),
          trackingToken,
        };
        sessionStorage.setItem("kidonest.checkout.attempt", JSON.stringify(checkoutAttempt));
      }

      const result = await storeApiRequest("/store/orders", {
        method: "POST",
        body: {
          ...checkoutAttempt,
          customerName: String(formData.get("name") || "").trim(),
          customerPhone: String(formData.get("phone") || "").trim(),
          customerEmail: String(formData.get("email") || "").trim(),
          addressLine1: String(formData.get("address") || "").trim(),
          district: String(formData.get("district") || "").trim(),
          area: String(formData.get("area") || "").trim(),
          postalCode: String(formData.get("postalCode") || "").trim() || null,
          couponCode: appliedCouponCode || null,
        },
      });
      sessionStorage.removeItem("kidonest.checkout.attempt");
      const order = result.order;
      window.location.href = `checkout.html?${new URLSearchParams({ order: order.publicId })}#token=${encodeURIComponent(result.trackingToken)}`;
    } catch (error) {
      message.textContent = error.message || "Your order could not be placed.";
      renderCheckout();
    }
  });

  checkoutForm.querySelector("[data-coupon-apply]")?.addEventListener("click", async () => {
    const code = String(checkoutForm.elements.couponCode?.value || "").trim().toUpperCase();
    if (!code) {
      couponPreviewMessage = "Enter a coupon code first.";
      checkoutForm.querySelector("[data-coupon-message]").textContent = couponPreviewMessage;
      checkoutForm.querySelector("[data-coupon-message]").classList.add("is-error");
      return;
    }
    appliedCouponCode = code;
    couponPreview = null;
    couponPreviewKey = "";
    couponPreviewMessage = "";
    await refreshCouponPreview();
  });
}

async function loadOrderTracking() {
  const section = document.querySelector("[data-order-confirmation]");
  if (!section) return false;
  const params = new URLSearchParams(window.location.search);
  const orderId = params.get("order");
  const trackingToken = new URLSearchParams(window.location.hash.slice(1)).get("token");
  if (!orderId) return false;
  section.hidden = false;
  document.querySelector(".checkout-layout").hidden = true;
  document.querySelector("[data-checkout-empty]").hidden = true;
  const title = section.querySelector("[data-order-confirmation-title]");
  const message = section.querySelector("[data-order-confirmation-message]");
  const details = section.querySelector("[data-order-tracking-details]");
  if (!trackingToken) {
    title.textContent = "Order tracking link unavailable.";
    message.textContent = "The secure tracking token is missing from this link.";
    return true;
  }
  try {
    const result = await storeApiRequest(`/store/orders/${encodeURIComponent(orderId)}/track`, {
      method: "POST",
      body: { trackingToken },
      csrf: false,
    });
    const order = result.order;
    title.textContent = `Thank you — order ${order.orderNumber} is ${order.status}.`;
    message.textContent = `Your cash-on-delivery order total is ${order.currencyCode} ${order.grandTotal}.`;
    const history = order.history.map((entry) =>
      `<li><strong>${escapeHTML(entry.status)}</strong><span>${new Date(entry.createdAt).toLocaleString()}</span></li>`
    ).join("");
    const shipments = order.shipments.map((shipment) =>
      `<p>${escapeHTML(shipment.status)}${shipment.carrierName ? ` · ${escapeHTML(shipment.carrierName)}` : ""}${shipment.trackingNumber ? ` · ${escapeHTML(shipment.trackingNumber)}` : ""}</p>`
    ).join("");
    details.innerHTML = `<h3>Order updates</h3><ul>${history}</ul>${shipments}`;
  } catch (error) {
    title.textContent = "We could not load this order.";
    message.textContent = error.message || "Check the tracking link and try again.";
  }
  return true;
}

if (document.querySelector("[data-checkout-page]")) {
  void loadOrderTracking();
}

function createApiProductCard(product, category, index) {
  const legacyId = product.slug || `${category}-${index + 1}`;
  const article = document.createElement("article");
  article.className = "product-card";
  article.id = legacyId;
  article.dataset.category = category;
  article.dataset.productId = legacyId;

  const link = document.createElement("a");
  link.className = "product-card-link";
  link.href = `product.html?${new URLSearchParams({ category, product: legacyId })}`;
  link.setAttribute("aria-label", `View details for ${escapeTextElement(product.name)}`);
  article.appendChild(link);

  const imageWrap = document.createElement("div");
  imageWrap.className = "product-image product-tone-" + productToneNames[index % productToneNames.length];
  const image = document.createElement("img");
  const primaryImage = product.images && product.images.find((item) => item.isPrimary) || product.images?.[0];
  image.src = resolveApiAssetUrl(primaryImage?.url) || "assets/kids-little.jpg";
  image.alt = primaryImage?.altText || `${product.name} — KidoNest campaign image`;
  image.loading = "lazy";
  imageWrap.appendChild(image);
  article.appendChild(imageWrap);

  const wish = document.createElement("button");
  wish.className = "heart-button";
  wish.type = "button";
  wish.setAttribute("aria-label", `Add ${escapeTextElement(product.name)} to wishlist`);
  wish.dataset.wish = escapeTextElement(product.name);
  wish.textContent = "♡";
  article.appendChild(wish);

  const details = document.createElement("div");
  details.className = "product-details";
  const copy = document.createElement("div");
  const heading = document.createElement("h3");
  heading.textContent = product.name;
  const description = document.createElement("p");
  description.textContent = product.shortDescription || "KidoNest collection style";
  copy.append(heading, description);
  const price = document.createElement("b");
  price.textContent = formatPrice(Number(product.salePrice || product.price));
  details.append(copy, price);
  article.appendChild(details);

  const add = document.createElement("button");
  add.className = "add-button";
  add.type = "button";
  add.dataset.add = escapeTextElement(product.name);
  add.dataset.price = String(product.salePrice || product.price);
  add.dataset.productId = legacyId;
  add.dataset.category = category;
  add.setAttribute("aria-label", `Add ${escapeTextElement(product.name)} to bag`);
  add.append(document.createTextNode("Add to bag "));
  const plus = document.createElement("span");
  plus.setAttribute("aria-hidden", "true");
  plus.textContent = "+";
  add.appendChild(plus);
  article.appendChild(add);

  return { article, legacyId };
}

function configureProductOptions(detailPage, variants) {
  const sizeSelect = detailPage.querySelector("#product-size");
  const sizeLabel = detailPage.querySelector("[data-size-label]");
  const extraOptions = detailPage.querySelector("[data-variant-options]");
  const sizeValues = [...new Set(variants.map((variant) => variant.sizeLabel).filter(Boolean))];
  sizeSelect.replaceChildren(new Option(sizeValues.length > 1 ? "Select a size" : "Standard option", ""));
  sizeSelect.dataset.variantOption = "sizeLabel";
  sizeSelect.dataset.variantLabel = "a size";
  sizeSelect.required = sizeValues.length > 1;
  sizeLabel.hidden = sizeValues.length === 0;
  sizeSelect.hidden = sizeValues.length === 0;
  if (sizeValues.length === 1) sizeSelect.add(new Option(sizeValues[0], sizeValues[0], true, true));
  else sizeValues.forEach((value) => sizeSelect.add(new Option(value, value)));
  extraOptions.replaceChildren();

  const dimensions = new Map();
  for (const variant of variants) {
    if (variant.colorName) {
      if (!dimensions.has("colorName")) dimensions.set("colorName", { label: "Color", values: new Set() });
      dimensions.get("colorName").values.add(String(variant.colorName));
    }
    for (const [key, value] of Object.entries(variant.optionValues || {})) {
      if (!dimensions.has(key)) dimensions.set(key, { label: key.replace(/[_-]+/gu, " "), values: new Set() });
      dimensions.get(key).values.add(value == null || value === "" ? "__none" : String(value));
    }
  }
  for (const [key, dimension] of dimensions) {
    const values = [...dimension.values];
    if (values.length < 2) continue;
    const label = document.createElement("label");
    label.className = "product-variant-field";
    label.textContent = `Choose ${dimension.label}`;
    const select = document.createElement("select");
    select.required = true;
    select.dataset.variantOption = key;
    select.dataset.variantLabel = dimension.label;
    select.add(new Option(`Select ${dimension.label}`, ""));
    values.forEach((value) => {
      select.add(new Option(value === "__none" ? "Standard option" : value, value));
    });
    label.appendChild(select);
    extraOptions.appendChild(label);
  }

  const note = detailPage.querySelector("[data-product-option-note]");
  note.hidden = sizeValues.length === 0 && dimensions.size === 0;
  note.textContent = "Select all available options before adding this item to your bag.";
}

function updateSelectedVariantPrice(detailPage, variants) {
  const controls = [...detailPage.querySelectorAll("[data-variant-option]")];
  let matches = variants.filter((variant) => variant.inStock);
  for (const control of controls) {
    if (!control.value) continue;
    const value = control.value === "__none" ? "" : control.value;
    matches = matches.filter((variant) => {
      if (control.dataset.variantOption === "sizeLabel") return variant.sizeLabel === value;
      if (control.dataset.variantOption === "colorName") return (variant.colorName || "") === value;
      return String(variant.optionValues?.[control.dataset.variantOption] ?? "") === value;
    });
  }
  if (matches.length === 1) {
    detailPage.querySelector("[data-product-price]").textContent = formatPrice(matches[0].salePrice || matches[0].price);
  }
}

async function hydrateApiCatalog() {
  const categoryParam = new URLSearchParams(window.location.search).get("category");
  const searchParam = new URLSearchParams(window.location.search).get("q");

  if (categoryParam && archiveGrid) {
    const catalog = await fetchPublicCatalog(`/products?category=${encodeURIComponent(categoryParam)}&page=1&limit=24`);
    if (!Array.isArray(catalog.products)) throw new Error("The catalog response was invalid.");
    if (catalog.products.length) {
      const fragment = document.createDocumentFragment();
      catalog.products.forEach((product, index) => {
        const card = createApiProductCard(product, categoryParam, index);
        fragment.appendChild(card.article);
        productLookup.set(card.legacyId, {
          id: card.legacyId,
          name: product.name,
          price: Number(product.salePrice || product.price),
          image: product.images?.[0]?.publicId
            ? `media/${product.images[0].publicId}`
            : "assets/kids-little.jpg",
          category: categoryParam,
          index,
          slug: product.slug,
        });
      });
      archiveGrid.replaceChildren(fragment);
    } else {
      setCatalogMessage(archiveGrid, "No published products in this collection yet.");
    }
  } else if (document.querySelector("[data-category-grid]")) {
    const catalogs = await Promise.all(categoryOrder.map((category) =>
      fetchPublicCatalog(`/products?category=${encodeURIComponent(category)}&page=1&limit=8`)
    ));
    for (const [index, catalog] of catalogs.entries()) {
      const category = categoryOrder[index];
      const grid = document.querySelector(`[data-category-grid="${category}"]`);
      if (!grid) continue;
      if (!Array.isArray(catalog.products)) throw new Error("The catalog response was invalid.");
      if (!catalog.products.length) {
        setCatalogMessage(grid, "No published products in this collection yet.");
        continue;
      }
      const fragment = document.createDocumentFragment();
      catalog.products.forEach((product, index) => {
        const card = createApiProductCard(product, category, index);
        fragment.appendChild(card.article);
        productLookup.set(card.legacyId, {
          id: card.legacyId,
          name: product.name,
          price: Number(product.salePrice || product.price),
          image: product.images?.[0]?.publicId
            ? `media/${product.images[0].publicId}`
            : "assets/kids-little.jpg",
          category,
          index,
          slug: product.slug,
        });
      });
      grid.replaceChildren(fragment);
    }
  }

  if (searchPage && searchParam) {
    const catalog = await fetchPublicCatalog(`/products?q=${encodeURIComponent(searchParam)}&page=1&limit=24`);
    if (Array.isArray(catalog.products)) {
      const resultsGrid = searchPage.querySelector("[data-search-results]");
      const resultMessage = searchPage.querySelector("[data-search-message]");
      const fragment = document.createDocumentFragment();
      catalog.products.forEach((product, index) => {
        const category = product.categories?.[0]?.slug || "new-in";
        const card = createApiProductCard(product, category, index);
        fragment.appendChild(card.article);
        productLookup.set(card.legacyId, {
          id: card.legacyId,
          name: product.name,
          price: Number(product.salePrice || product.price),
          image: "assets/kids-little.jpg",
          category,
          index,
          slug: product.slug,
        });
      });
      resultsGrid.replaceChildren(fragment);
      resultMessage.textContent = `${catalog.products.length} ${catalog.products.length === 1 ? "style" : "styles"} found for “${searchParam}”.`;
      searchPage.querySelector("[data-search-empty]").hidden = catalog.products.length > 0;
    }
  }

  if (productDetail) {
    const params = new URLSearchParams(window.location.search);
    const legacyId = params.get("product");
    const categoryParam = params.get("category");
    if (legacyId) {
      let legacyIndex = -1;
      if (categoryParam && legacyId.startsWith(`${categoryParam}-`)) {
        const indexValue = Number(legacyId.slice(categoryParam.length + 1));
        if (Number.isInteger(indexValue) && indexValue > 0) legacyIndex = indexValue - 1;
      }
      let category = categoryParam;
      let productSlug = legacyIndex >= 0 ? null : legacyId;
      if (legacyIndex >= 0 && category) {
        const catalog = await fetchPublicCatalog(`/products?category=${encodeURIComponent(category)}&page=1&limit=100`);
        productSlug = catalog?.products?.[legacyIndex]?.slug || null;
      }
      const detail = productSlug
        ? await fetchPublicCatalog(`/products/${encodeURIComponent(productSlug)}`)
        : null;
      const full = detail?.product;
      if (full) {
        category = category || full.categories?.[0]?.slug || "new-in";
        const primaryImage = full.images?.find((item) => item.isPrimary) || full.images?.[0];
        const lookup = {
          id: legacyId,
          name: full.name,
          price: full.salePrice || full.price,
          image: primaryImage?.publicId ? `media/${primaryImage.publicId}` : "assets/kids-little.jpg",
          category,
          slug: full.slug,
          variants: full.variants,
        };
        productLookup.set(legacyId, lookup);
        productLookup.set(full.slug, lookup);
        productDetail.dataset.productSlug = full.slug;
        productDetail.querySelectorAll("[data-product-name]").forEach((element) => {
          element.textContent = full.name;
        });
        productDetail.querySelector("[data-product-price]").textContent = formatPrice(full.salePrice || full.price);
        productDetail.querySelector("[data-product-description]").textContent =
          full.shortDescription || full.description || "A little favorite from the KidoNest collection.";
        const imageElement = productDetail.querySelector("[data-product-image]");
        imageElement.src = resolveApiAssetUrl(primaryImage?.url) || "assets/kids-little.jpg";
        imageElement.alt = primaryImage?.altText || `${full.name} — KidoNest campaign image`;
        productDetail.querySelectorAll("[data-product-category]").forEach((link) => {
          link.textContent = full.categories?.[0]?.name || "Collection";
          link.href = `category.html?${new URLSearchParams({ category })}`;
        });
        productDetail.querySelector("[data-product-eyebrow]").textContent =
          full.categories?.[0]?.name || "A LITTLE FAVORITE";
        configureProductOptions(productDetail, full.variants || []);
        productDetail.querySelector("[data-product-add]").dataset.add = full.name;
        productDetail.querySelector("[data-product-add]").dataset.price = String(full.salePrice || full.price);
        productDetail.querySelector("[data-product-add]").dataset.productId = legacyId;
        productDetail.querySelector("[data-product-add]").dataset.category = category;
        productDetail.querySelector("[data-wish]").dataset.wish = full.name;
        productDetail.addEventListener("change", (event) => {
          if (event.target.matches("[data-variant-option]")) {
            updateSelectedVariantPrice(productDetail, full.variants || []);
          }
        });
        document.title = full.seoTitle || `${full.name} — KidoNest`;
        const description = document.querySelector('meta[name="description"]');
        if (description) {
          description.content = String(
            full.seoDescription || full.shortDescription || full.description || ""
          ).slice(0, 320);
        }
        const structuredData = {
          "@context": "https://schema.org",
          "@type": "Product",
          name: full.name,
          description: full.seoDescription || full.shortDescription || full.description || undefined,
          image: full.images?.map((item) => resolveApiAssetUrl(item.url)).filter(Boolean),
          offers: {
            "@type": "Offer",
            priceCurrency: full.currencyCode || "BDT",
            price: String(full.salePrice || full.price),
            availability: full.variants?.some((variant) => variant.inStock)
              ? "https://schema.org/InStock"
              : "https://schema.org/OutOfStock",
            url: window.location.href,
          },
        };
        let schemaScript = document.querySelector('script[type="application/ld+json"][data-product-schema]');
        if (!schemaScript) {
          schemaScript = document.createElement("script");
          schemaScript.type = "application/ld+json";
          schemaScript.dataset.productSchema = "";
          document.head.appendChild(schemaScript);
        }
        schemaScript.textContent = JSON.stringify(structuredData);
        productDetail.querySelector(".product-detail-content").hidden = false;
        productDetail.querySelector("[data-product-error]").hidden = true;
      } else {
        productDetail.querySelector("[data-product-error]").hidden = false;
      }
    } else {
      productDetail.querySelector("[data-product-error]").hidden = false;
    }
  }
}

hydrateApiCatalog().catch(() => {
  const message = "The catalog is temporarily unavailable. Please try again shortly.";
  document.querySelectorAll("[data-category-grid]").forEach((grid) => setCatalogMessage(grid, message));
  if (archiveGrid && !archiveGrid.hidden) setCatalogMessage(archiveGrid, message);
  if (searchPage) {
    setCatalogMessage(searchPage.querySelector("[data-search-results]"), message);
    searchPage.querySelector("[data-search-message]").textContent = message;
    searchPage.querySelector("[data-search-empty]").hidden = true;
  }
  if (productDetail) {
    const error = productDetail.querySelector("[data-product-error]");
    error.firstChild.textContent = message;
    error.hidden = false;
  }
});
