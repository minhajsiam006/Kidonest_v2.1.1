(() => {
  const body = document.body;
  const forms = Array.from(document.querySelectorAll("[data-settings-form]"));
  const toastRegion = document.getElementById("toastRegion");
  const logoInput = document.getElementById("storeLogo");
  const logoPreview = document.getElementById("logoPreview");
  const logoFileName = document.getElementById("logoFileName");
  const mobileMenuToggle = document.getElementById("mobileMenuToggle");
  const mobileScrim = document.getElementById("mobileScrim");
  const sidebarToggle = document.getElementById("sidebarToggle");
  const sidebar = document.getElementById("sidebar");
  const objectUrls = new Set();
  let pendingLogoUrl = "";
  let pendingLogoName = "";

  if (window.lucide) window.lucide.createIcons();

  const showToast = (message) => {
    const toast = document.createElement("div");
    toast.className = "toast";
    toast.textContent = message;
    toastRegion.append(toast);
    window.setTimeout(() => toast.remove(), 3200);
  };

  const readFormValues = (form) => {
    const values = {};
    Array.from(form.elements).forEach((control) => {
      if (!control.name || control.type === "file") return;
      values[control.name] = control.type === "checkbox" ? control.checked : control.value;
    });
    return values;
  };

  const settingsState = Object.fromEntries(forms.map((form) => {
    const values = readFormValues(form);
    if (form.dataset.settingsForm === "general") {
      values.logoName = "Default KidoNest logo";
      values.logoUrl = "";
    }
    return [form.dataset.settingsForm, values];
  }));

  const renderLogo = (url, name) => {
    logoPreview.replaceChildren();
    if (url) {
      const image = document.createElement("img");
      image.src = url;
      image.alt = "Selected store logo preview";
      logoPreview.append(image);
    } else {
      const icon = document.createElement("i");
      icon.dataset.lucide = "baby";
      logoPreview.append(icon);
      if (window.lucide) window.lucide.createIcons({ nodes: [icon] });
    }
    logoFileName.textContent = name;
  };

  const populateForm = (form, values) => {
    Array.from(form.elements).forEach((control) => {
      if (!control.name) return;
      control.setCustomValidity("");
      if (control.type === "file") {
        control.value = "";
      } else if (control.type === "checkbox") {
        control.checked = Boolean(values[control.name]);
      } else if (Object.prototype.hasOwnProperty.call(values, control.name)) {
        control.value = values[control.name];
      }
    });
    if (form.dataset.settingsForm === "general") {
      renderLogo(values.logoUrl, values.logoName);
    }
  };

  const revokeObjectUrl = (url) => {
    if (!url || !objectUrls.has(url)) return;
    URL.revokeObjectURL(url);
    objectUrls.delete(url);
  };

  const discardPendingLogo = () => {
    if (pendingLogoUrl && pendingLogoUrl !== settingsState.general.logoUrl) {
      revokeObjectUrl(pendingLogoUrl);
    }
    pendingLogoUrl = "";
    pendingLogoName = "";
  };

  const saveForm = (form) => {
    const section = form.dataset.settingsForm;
    const nextValues = readFormValues(form);
    if (section === "general") {
      const previousLogoUrl = settingsState.general.logoUrl;
      nextValues.logoUrl = pendingLogoUrl || previousLogoUrl;
      nextValues.logoName = pendingLogoName || settingsState.general.logoName;
      if (previousLogoUrl !== nextValues.logoUrl) revokeObjectUrl(previousLogoUrl);
      pendingLogoUrl = "";
      pendingLogoName = "";
      logoInput.value = "";
    }
    settingsState[section] = nextValues;
    const sectionTitle = form.querySelector("h2").textContent;
    showToast(`${sectionTitle} updated in this preview only.`);
  };

  forms.forEach((form) => {
    form.addEventListener("submit", (event) => {
      event.preventDefault();
      if (!form.reportValidity()) return;
      saveForm(form);
    });

    form.querySelector("[data-reset-form]").addEventListener("click", () => {
      if (form.dataset.settingsForm === "general") discardPendingLogo();
      populateForm(form, settingsState[form.dataset.settingsForm]);
      showToast("Unsaved changes were discarded.");
    });
  });

  logoInput.addEventListener("change", () => {
    const file = logoInput.files[0];
    logoInput.setCustomValidity("");
    if (!file) return;

    const supportedTypes = ["image/png", "image/jpeg", "image/webp"];
    if (!supportedTypes.includes(file.type) || file.size > 5 * 1024 * 1024) {
      logoInput.setCustomValidity("Choose a PNG, JPG, or WebP image up to 5 MB.");
      logoInput.reportValidity();
      return;
    }

    discardPendingLogo();
    pendingLogoUrl = URL.createObjectURL(file);
    pendingLogoName = file.name;
    objectUrls.add(pendingLogoUrl);
    renderLogo(pendingLogoUrl, pendingLogoName);
  });

  const closeMobileMenu = () => {
    body.classList.remove("mobile-menu-open");
    mobileMenuToggle.setAttribute("aria-expanded", "false");
    mobileMenuToggle.setAttribute("aria-label", "Open navigation menu");
  };

  mobileMenuToggle.addEventListener("click", () => {
    const open = body.classList.toggle("mobile-menu-open");
    mobileMenuToggle.setAttribute("aria-expanded", String(open));
    mobileMenuToggle.setAttribute("aria-label", open ? "Close navigation menu" : "Open navigation menu");
  });
  mobileScrim.addEventListener("click", closeMobileMenu);
  sidebarToggle.addEventListener("click", () => {
    if (window.matchMedia("(max-width: 600px)").matches) {
      closeMobileMenu();
      return;
    }
    const collapsed = body.classList.toggle("sidebar-collapsed");
    sidebarToggle.setAttribute("aria-label", collapsed ? "Expand sidebar" : "Collapse sidebar");
    sidebarToggle.title = collapsed ? "Expand sidebar" : "Collapse sidebar";
  });
  sidebar.addEventListener("click", (event) => {
    if (event.target.closest(".nav-link")) closeMobileMenu();
  });
  document.querySelectorAll(".placeholder-link").forEach((link) => {
    link.addEventListener("click", (event) => {
      event.preventDefault();
      showToast(`${link.dataset.module} is a visual placeholder.`);
      closeMobileMenu();
    });
  });
  document.addEventListener("keydown", (event) => {
    if (event.key === "Escape") closeMobileMenu();
  });
  window.addEventListener("resize", () => {
    if (window.innerWidth > 600) closeMobileMenu();
  });
  window.addEventListener("beforeunload", () => {
    objectUrls.forEach((url) => URL.revokeObjectURL(url));
  });

  renderLogo(settingsState.general.logoUrl, settingsState.general.logoName);
})();
