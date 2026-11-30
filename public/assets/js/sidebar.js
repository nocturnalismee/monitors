(() => {
  const body = document.body;
  const desktopBtn = document.querySelector("[data-sidebar-toggle-desktop]");
  const desktopIcon = document.querySelector("[data-sidebar-toggle-icon]");
  const mobileBtn = document.querySelector("[data-sidebar-toggle-mobile]");
  const overlay = document.querySelector("[data-sidebar-overlay]");
  const stateKey = "monitors_sidebar_collapsed";
  const cookieKey = "monitors_sidebar_collapsed";

  if (!desktopBtn && !mobileBtn) return;

  const getCookie = (name) => {
    const encodedName = `${encodeURIComponent(name)}=`;
    const parts = document.cookie ? document.cookie.split(";") : [];
    for (const part of parts) {
      const trimmed = part.trim();
      if (trimmed.startsWith(encodedName)) {
        return decodeURIComponent(trimmed.slice(encodedName.length));
      }
    }
    return null;
  };

  const getPersistedCollapsed = () => {
    try {
      const saved = localStorage.getItem(stateKey);
      if (saved === "1" || saved === "0") return saved === "1";
    } catch (err) {
      // Ignore storage access errors and fallback to cookie.
    }
    return getCookie(cookieKey) === "1";
  };

  const setPersistedCollapsed = (collapsed) => {
    const value = collapsed ? "1" : "0";
    try {
      localStorage.setItem(stateKey, value);
    } catch (err) {
      // Ignore storage access errors.
    }
    document.cookie = `${encodeURIComponent(cookieKey)}=${value}; path=/; max-age=31536000; samesite=lax`;
  };

  if (getPersistedCollapsed()) {
    body.classList.add("sidebar-collapsed");
  }

  const syncDesktopToggleState = () => {
    if (!desktopBtn) return;
    const collapsed = body.classList.contains("sidebar-collapsed");
    const label = collapsed ? "Expand sidebar" : "Collapse sidebar";
    desktopBtn.setAttribute("title", label);
    desktopBtn.setAttribute("aria-label", label);
    if (desktopIcon) {
      desktopIcon.classList.toggle("ti-chevron-left", !collapsed);
      desktopIcon.classList.toggle("ti-chevron-right", collapsed);
    }
  };

  syncDesktopToggleState();

  desktopBtn?.addEventListener("click", () => {
    body.classList.toggle("sidebar-collapsed");
    setPersistedCollapsed(body.classList.contains("sidebar-collapsed"));
    syncDesktopToggleState();
  });

  let mobileLastFocused = null;
  const sidebar = document.getElementById("monitorsSidebar");
  const sidebarCloseBtn = document.querySelector("[data-sidebar-close]");
  const mobileToggleText = document.querySelector(".sidebar-mobile-toggle-text");
  const pageMain = document.querySelector("main");
  const mobileFocusableSelector =
    'a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])';

  const isMobileOpen = () => body.classList.contains("sidebar-open-mobile");

  const setMobileAria = () => {
    if (!mobileBtn) return;
    const open = isMobileOpen();
    mobileBtn.setAttribute("aria-expanded", String(open));
    if (mobileToggleText) {
      mobileToggleText.textContent = open ? "Close" : "Menu";
    }
  };

  const setBackgroundInert = (inert) => {
    if (!pageMain) return;
    if (inert) {
      pageMain.setAttribute("inert", "");
      pageMain.setAttribute("aria-hidden", "true");
    } else {
      pageMain.removeAttribute("inert");
      pageMain.removeAttribute("aria-hidden");
    }
  };

  const getMobileFocusables = () => {
    if (!sidebar) return [];
    return Array.from(sidebar.querySelectorAll(mobileFocusableSelector)).filter(
      (el) => el.getClientRects().length > 0,
    );
  };

  const closeMobileSidebar = (restoreFocus) => {
    if (!isMobileOpen()) return;
    body.classList.remove("sidebar-open-mobile");
    setMobileAria();
    setBackgroundInert(false);
    if (restoreFocus && mobileLastFocused && typeof mobileLastFocused.focus === "function") {
      mobileLastFocused.focus();
    }
  };

  mobileBtn?.addEventListener("click", () => {
    if (isMobileOpen()) {
      closeMobileSidebar(true);
    } else {
      mobileLastFocused = document.activeElement;
      body.classList.add("sidebar-open-mobile");
      setMobileAria();
      setBackgroundInert(true);
      requestAnimationFrame(() => {
        const focusables = getMobileFocusables();
        if (focusables.length > 0) {
          focusables[0].focus();
        } else if (sidebar) {
          sidebar.focus();
        }
      });
    }
  });

  sidebarCloseBtn?.addEventListener("click", () => {
    closeMobileSidebar(true);
  });

  overlay?.addEventListener("click", () => {
    closeMobileSidebar(true);
  });

  document.querySelectorAll(".monitors-sidebar .nav-link").forEach((link) => {
    link.addEventListener("click", () => {
      closeMobileSidebar(false);
    });
  });

  document.addEventListener("keydown", (event) => {
    if (!isMobileOpen()) return;
    if (event.key === "Escape") {
      event.preventDefault();
      closeMobileSidebar(true);
      return;
    }
    if (event.key !== "Tab") return;
    const focusables = getMobileFocusables();
    if (focusables.length === 0) return;
    const first = focusables[0];
    const last = focusables[focusables.length - 1];
    if (event.shiftKey && document.activeElement === first) {
      event.preventDefault();
      last.focus();
    } else if (!event.shiftKey && document.activeElement === last) {
      event.preventDefault();
      first.focus();
    }
  });
})();
