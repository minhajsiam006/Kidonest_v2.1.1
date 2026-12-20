(() => {
  const apiBaseUrl = String(
    window.KIDONEST_API_BASE_URL
      || (["localhost", "127.0.0.1"].includes(window.location.hostname)
        ? "http://127.0.0.1:8000"
        : "https://samba-clear-enough-about.trycloudflare.com")
  ).replace(/\/+$/, "");
  const loginPage = "login.html";
  const protectedPages = new Set([
    "dashboard.html",
    "products.html",
    "categories.html",
    "inventory.html",
    "orders.html",
    "customers.html",
    "coupons.html",
    "shipping.html",
    "payment.html",
    "settings.html"
  ]);
  let csrfToken = "";

  window.KidoNestAdminApi = Object.freeze({
    baseUrl: apiBaseUrl,
    request(path, options = {}) {
      if (!apiBaseUrl) {
        throw new Error("API base URL is not configured.");
      }

      const method = String(options.method || "GET").toUpperCase();
      const headers = new Headers(options.headers || {});
      if (["POST", "PATCH", "DELETE"].includes(method) && csrfToken) {
        headers.set("X-CSRF-Token", csrfToken);
      }

      return fetch(`${apiBaseUrl}/api/v1/${String(path).replace(/^\/+/, "")}`, {
        credentials: "include",
        cache: "no-store",
        ...options,
        headers
      });
    }
  });

  if (document.documentElement.hasAttribute("data-admin-protected")) {
    document.documentElement.dataset.adminAuth = "checking";
  }

  const apiRequest = async (path, options = {}) => {
    if (!apiBaseUrl) {
      throw new Error("API base URL is not configured.");
    }

    return fetch(`${apiBaseUrl}/api/v1/admin/auth/${path}`, {
      credentials: "include",
      cache: "no-store",
      ...options
    });
  };

  const safeJson = async (response) => {
    try {
      return await response.json();
    } catch {
      return null;
    }
  };

  const safeNextPage = () => {
    const requested = new URLSearchParams(window.location.search).get("next") || "";
    return protectedPages.has(requested) ? requested : "dashboard.html";
  };

  const setFormError = (element, message) => {
    element.textContent = message;
    element.hidden = !message;
  };

  const initializeLogin = (form) => {
    const emailInput = form.querySelector('[name="email"]');
    const passwordInput = form.querySelector('[name="password"]');
    const submitButton = form.querySelector('[type="submit"]');
    const errorMessage = form.querySelector("[data-login-error]");

    form.addEventListener("submit", async (event) => {
      event.preventDefault();
      setFormError(errorMessage, "");

      const email = emailInput.value.trim();
      let password = passwordInput.value;
      passwordInput.value = "";

      if (!email || !password) {
        password = "";
        setFormError(errorMessage, "Enter your email and password.");
        return;
      }

      submitButton.disabled = true;
      submitButton.textContent = "Signing in…";

      try {
        const response = await apiRequest("login", {
          method: "POST",
          headers: { "Content-Type": "application/json" },
          body: JSON.stringify({ email, password })
        });
        password = "";

        if (response.status === 401) {
          setFormError(errorMessage, "The email or password is incorrect.");
          return;
        }
        if (response.status === 429) {
          setFormError(errorMessage, "Too many attempts. Please wait and try again.");
          return;
        }
        if (!response.ok) {
          setFormError(errorMessage, "Sign in is temporarily unavailable. Please try again.");
          return;
        }

        window.location.replace(safeNextPage());
      } catch {
        password = "";
        setFormError(errorMessage, "Could not reach the sign-in service. Check your connection and try again.");
      } finally {
        passwordInput.value = "";
        submitButton.disabled = false;
        submitButton.textContent = "Sign in";
      }
    });
  };

  const showAuthGate = (message, retry) => {
    document.documentElement.dataset.adminAuth = "error";
    const shell = document.querySelector(".app-shell");
    if (shell) shell.hidden = true;

    let gate = document.getElementById("adminAuthGate");
    if (!gate) {
      gate = document.createElement("main");
      gate.id = "adminAuthGate";
      gate.className = "auth-gate";
      document.body.append(gate);
    }

    gate.replaceChildren();
    const heading = document.createElement("h1");
    heading.textContent = "Admin session unavailable";
    const detail = document.createElement("p");
    detail.textContent = message;
    const actions = document.createElement("div");
    actions.className = "auth-gate-actions";
    const retryButton = document.createElement("button");
    retryButton.type = "button";
    retryButton.textContent = "Try again";
    retryButton.addEventListener("click", retry);
    const loginLink = document.createElement("a");
    loginLink.href = loginPage;
    loginLink.textContent = "Go to sign in";
    actions.append(retryButton, loginLink);
    gate.append(heading, detail, actions);
  };

  const updateProfile = (user) => {
    const topbar = document.querySelector(".topbar");
    const name = topbar?.querySelector(".profile-copy strong");
    const role = topbar?.querySelector(".profile-copy small");
    const avatar = topbar?.querySelector(".avatar");
    const profileMenu = document.querySelector(".profile-menu-heading");
    const profileMenuName = profileMenu?.querySelector("strong");
    const profileMenuRole = profileMenu?.querySelector("small");
    const profileMenuAvatar = profileMenu?.querySelector(".avatar");
    if (name) name.textContent = user.name;
    if (role) role.textContent = user.role === "owner" ? "Owner" : "Admin";
    if (profileMenuName) profileMenuName.textContent = user.name;
    if (profileMenuRole) profileMenuRole.textContent = user.role === "owner" ? "Owner account" : "Admin account";
    if (avatar) {
      const initials = user.name
        .split(/\s+/)
        .filter(Boolean)
        .slice(0, 2)
        .map((part) => part[0].toUpperCase())
        .join("");
      avatar.textContent = initials;
      if (profileMenuAvatar) profileMenuAvatar.textContent = initials;
    }
  };

  const checkSession = async () => {
    const currentPage = window.location.pathname.split("/").pop();
    try {
      const response = await apiRequest("me");
      if (response.status === 401) {
        const next = protectedPages.has(currentPage) ? `?next=${encodeURIComponent(currentPage)}` : "";
        window.location.replace(`${loginPage}${next}`);
        return;
      }
      if (!response.ok) {
        throw new Error("Session check failed.");
      }

      const result = await safeJson(response);
      const user = result?.data?.user;
      const token = result?.data?.csrfToken;
      if (!user || typeof user.name !== "string" || typeof token !== "string" || !token) {
        throw new Error("Session response was incomplete.");
      }

      csrfToken = token;
      updateProfile(user);
      document.documentElement.dataset.adminAuth = "authenticated";
      document.querySelector(".app-shell")?.removeAttribute("hidden");
      document.getElementById("adminAuthGate")?.remove();
    } catch {
      showAuthGate(
        "We could not verify your session. Your Admin workspace remains locked until the API is reachable.",
        checkSession
      );
    }
  };

  const logout = async () => {
    if (!csrfToken) {
      window.location.replace(loginPage);
      return;
    }

    try {
      const response = await apiRequest("logout", {
        method: "POST",
        headers: {
          "Content-Type": "application/json",
          "X-CSRF-Token": csrfToken
        },
        body: "{}"
      });
      if (response.ok) {
        csrfToken = "";
        window.location.replace(loginPage);
        return;
      }
    } catch {
      // The message below keeps the failure visible without exposing API details.
    }

    window.alert("Sign out could not be completed. Please try again.");
  };

  document.addEventListener("DOMContentLoaded", () => {
    const loginForm = document.querySelector("[data-admin-login]");
    if (loginForm) {
      initializeLogin(loginForm);
      return;
    }

    if (!document.documentElement.hasAttribute("data-admin-protected")) return;
    checkSession();
    document.addEventListener("click", (event) => {
      const button = event.target.closest("[data-admin-logout], .profile-menu-item");
      if (!button
        || (!button.hasAttribute("data-admin-logout")
          && button.textContent.trim() !== "Sign out")
      ) return;
      event.preventDefault();
      event.stopImmediatePropagation();
      logout();
    }, true);
  });
})();
