document.addEventListener("DOMContentLoaded", () => {
  const themeButton = document.querySelector("[data-theme-toggle]");
  const themeChoices = Array.from(document.querySelectorAll("[data-theme-choice]"));
  const applyTheme = (theme) => {
    document.documentElement.dataset.theme = theme;
    const dark = theme === "dark";
    if (themeButton) {
      const icon = themeButton.querySelector(".theme-icon");
      if (icon) {
        icon.innerHTML = dark
          ? '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="5"/><line x1="12" y1="1" x2="12" y2="3"/><line x1="12" y1="21" x2="12" y2="23"/><line x1="4.22" y1="4.22" x2="5.64" y2="5.64"/><line x1="18.36" y1="18.36" x2="19.78" y2="19.78"/><line x1="1" y1="12" x2="3" y2="12"/><line x1="21" y1="12" x2="23" y2="12"/><line x1="4.22" y1="19.78" x2="5.64" y2="18.36"/><line x1="18.36" y1="5.64" x2="19.78" y2="4.22"/></svg>'
          : '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z"/></svg>';
      }
      const label = themeButton.querySelector(".theme-label");
      if (label) {
        label.textContent = dark ? "Mode terang" : "Mode gelap";
      }
      themeButton.setAttribute(
        "aria-label",
        dark ? "Aktifkan mode terang" : "Aktifkan mode gelap",
      );
    }
    themeChoices.forEach((btn) => {
      const isMatch = btn.getAttribute("data-theme-choice") === theme;
      btn.classList.toggle("is-active", isMatch);
      btn.setAttribute("aria-pressed", isMatch ? "true" : "false");
    });
  };
  let savedTheme = "light";
  try {
    savedTheme = localStorage.getItem("fairshare-theme") || "light";
  } catch (e) {}
  applyTheme(savedTheme);
  themeButton?.addEventListener("click", () => {
    const next =
      document.documentElement.dataset.theme === "dark" ? "light" : "dark";
    applyTheme(next);
    try {
      localStorage.setItem("fairshare-theme", next);
    } catch (e) {}
  });
  themeChoices.forEach((btn) => {
    btn.addEventListener("click", () => {
      const next = btn.getAttribute("data-theme-choice") === "dark" ? "dark" : "light";
      applyTheme(next);
      try {
        localStorage.setItem("fairshare-theme", next);
      } catch (e) {}
    });
  });

  const sidebar = document.getElementById("sidebar");
  document
    .querySelectorAll("[data-menu-toggle]")
    .forEach((b) =>
      b.addEventListener("click", () => sidebar?.classList.toggle("open")),
    );
  document.addEventListener("click", (e) => {
    if (
      sidebar?.classList.contains("open") &&
      !sidebar.contains(e.target) &&
      !e.target.closest("[data-menu-toggle]")
    )
      sidebar.classList.remove("open");
  });
  document.querySelectorAll("[data-copy]").forEach((b) =>
    b.addEventListener("click", async () => {
      const labelEl = b.querySelector("[data-copy-label]");
      const originalText = labelEl ? labelEl.textContent : "";
      const feedbackText = b.getAttribute("data-copy-feedback") || "Tersalin";
      try {
        await navigator.clipboard.writeText(b.dataset.copy);
        if (labelEl) {
          labelEl.textContent = feedbackText;
          b.classList.add("is-copied");
          setTimeout(() => {
            labelEl.textContent = originalText;
            b.classList.remove("is-copied");
          }, 1800);
        }
        toast(b.dataset.copyMessage || "Kode berhasil disalin");
      } catch {
        toast("Kode: " + b.dataset.copy);
      }
    }),
  );
  document
    .querySelectorAll("[data-toast]")
    .forEach((b) => b.addEventListener("click", () => toast(b.dataset.toast)));
  document.querySelectorAll("[data-flash]").forEach((el) => {
    setTimeout(() => {
      el.style.opacity = "0";
      setTimeout(() => el.remove(), 350);
    }, 5000);
  });
});
// ==========================================
// FAIRSHARE NOTIFICATION CENTER
// ==========================================

const notificationRoot = document.querySelector("[data-notification-root]");

if (notificationRoot) {
  const trigger = notificationRoot.querySelector("[data-notification-toggle]");

  const panel = notificationRoot.querySelector("[data-notification-panel]");

  const list = notificationRoot.querySelector("[data-notification-list]");

  const badge = notificationRoot.querySelector("[data-notification-count]");

  const readAllButton = notificationRoot.querySelector(
    "[data-notification-read-all]",
  );

  const csrf = notificationRoot.dataset.csrf;

  const updateBadge = (count) => {
    const total = Number(count) || 0;

    badge.textContent = total > 99 ? "99+" : String(total);
    badge.hidden = total === 0;
  };

  const formatNotificationDate = (value) => {
    if (!value) return "";

    const date = new Date(String(value).replace(" ", "T"));

    if (Number.isNaN(date.getTime())) {
      return String(value);
    }

    return new Intl.DateTimeFormat("id-ID", {
      dateStyle: "medium",
      timeStyle: "short",
    }).format(date);
  };

  const showMessage = (message, className = "notification-empty") => {
    const element = document.createElement("div");
    element.className = className;
    element.textContent = message;
    list.replaceChildren(element);
  };

  const renderNotifications = (notifications) => {
    list.replaceChildren();

    if (!notifications.length) {
      showMessage("Belum ada pesan untuk kamu.");
      return;
    }

    notifications.forEach((notification) => {
      const item = document.createElement("button");
      item.type = "button";
      item.className =
        "notification-item" + (notification.is_read ? "" : " unread");

      item.dataset.notificationId = notification.id;

      const symbol = document.createElement("span");
      symbol.className = "notification-symbol";

      const symbols = {
        info: "i",
        success: "✓",
        warning: "!",
        task: "✓",
        system: "F",
      };

      symbol.textContent = symbols[notification.category] || "i";

      const content = document.createElement("span");
      content.className = "notification-content";

      const title = document.createElement("strong");
      title.textContent = notification.title || "Notifikasi";

      const message = document.createElement("p");
      message.textContent = notification.message || "";

      const meta = document.createElement("small");
      meta.textContent =
        (notification.sender_name || "FairShare") +
        " · " +
        formatNotificationDate(notification.created_at);

      content.append(title, message, meta);
      item.append(symbol, content);

      if (!notification.is_read) {
        const dot = document.createElement("span");
        dot.className = "notification-item-dot";
        item.append(dot);
      }

      list.append(item);
    });
  };

  const loadNotifications = async () => {
    showMessage("Memuat notifikasi...", "notification-loading");

    try {
      const response = await fetch("notifications.php", {
        method: "GET",
        headers: {
          Accept: "application/json",
        },
        credentials: "same-origin",
        cache: "no-store",
      });

      const result = await response.json();

      if (!response.ok || !result.ok) {
        throw new Error(result.message || "Gagal memuat notifikasi.");
      }

      updateBadge(result.unread_count);
      renderNotifications(result.items || []);
    } catch (error) {
      showMessage(error.message || "Notifikasi belum dapat dimuat.");
    }
  };

  const sendNotificationAction = async (action, id = "") => {
    const body = new URLSearchParams({
      csrf: csrf,
      action: action,
      id: id,
    });

    const response = await fetch("notifications.php", {
      method: "POST",
      headers: {
        "Content-Type": "application/x-www-form-urlencoded",
        Accept: "application/json",
      },
      credentials: "same-origin",
      body: body,
    });

    const result = await response.json();

    if (!response.ok || !result.ok) {
      throw new Error(result.message || "Aksi notifikasi gagal.");
    }

    await loadNotifications();
  };

  trigger.addEventListener("click", async () => {
    const willOpen = panel.hidden;

    panel.hidden = !willOpen;
    trigger.setAttribute("aria-expanded", String(willOpen));

    if (willOpen) {
      await loadNotifications();
    }
  });

  list.addEventListener("click", async (event) => {
    const item = event.target.closest("[data-notification-id]");

    if (!item || !item.classList.contains("unread")) {
      return;
    }

    try {
      await sendNotificationAction("mark_read", item.dataset.notificationId);
    } catch (error) {
      toast(error.message || "Gagal membaca notifikasi.");
    }
  });

  readAllButton.addEventListener("click", async () => {
    try {
      await sendNotificationAction("mark_all_read");
    } catch (error) {
      toast(error.message || "Gagal menandai notifikasi.");
    }
  });

  document.addEventListener("click", (event) => {
    if (!notificationRoot.contains(event.target) && !panel.hidden) {
      panel.hidden = true;
      trigger.setAttribute("aria-expanded", "false");
    }
  });

  document.addEventListener("keydown", (event) => {
    if (event.key === "Escape" && !panel.hidden) {
      panel.hidden = true;
      trigger.setAttribute("aria-expanded", "false");
      trigger.focus();
    }
  });
}
function toast(message) {
  let el = document.createElement("div");
  el.className = "toast";
  el.textContent = message;
  document.body.appendChild(el);
  requestAnimationFrame(() => el.classList.add("show"));
  setTimeout(() => {
    el.classList.remove("show");
    setTimeout(() => el.remove(), 250);
  }, 2600);
}


// ==========================================
// FAIRSHARE PROFILE MENU POP-UP (TOPBAR)
// ==========================================
(() => {
  const root = document.querySelector("[data-profile-menu]");
  if (!root) return;
  const trigger = root.querySelector("[data-profile-toggle]");
  const panel = root.querySelector("[data-profile-panel]");
  if (!trigger || !panel) return;

  const notifRoot = document.querySelector("[data-notification-root]");
  const notifTrigger = notifRoot?.querySelector("[data-notification-toggle]");
  const notifPanel = notifRoot?.querySelector("[data-notification-panel]");

  const closeNotif = () => {
    if (notifPanel && !notifPanel.hidden) {
      notifPanel.hidden = true;
      notifTrigger?.setAttribute("aria-expanded", "false");
    }
  };

  const closeQuickAction = () => {
    const qaMenu = document.querySelector("[data-quick-action-menu]");
    if (qaMenu && !qaMenu.hidden) {
      qaMenu.hidden = true;
      const qaBtn = document.querySelector("[data-quick-action-toggle]");
      qaBtn?.setAttribute("aria-expanded", "false");
      qaBtn?.classList.remove("active");
    }
  };

  const setOpen = (open) => {
    if (open) {
      closeNotif();
      closeQuickAction();
    }
    panel.hidden = !open;
    trigger.setAttribute("aria-expanded", open ? "true" : "false");
  };

  trigger.addEventListener("click", (event) => {
    event.stopPropagation();
    setOpen(panel.hidden);
  });

  trigger.addEventListener("keydown", (event) => {
    if (event.key === "ArrowDown" || event.key === "ArrowUp") {
      event.preventDefault();
      if (panel.hidden) setOpen(true);
      const items = Array.from(panel.querySelectorAll(".profile-item"));
      if (items.length > 0) {
        (event.key === "ArrowUp" ? items[items.length - 1] : items[0]).focus();
      }
    }
  });

  panel.addEventListener("keydown", (event) => {
    const items = Array.from(panel.querySelectorAll(".profile-item"));
    const idx = items.indexOf(document.activeElement);
    if (event.key === "ArrowDown") {
      event.preventDefault();
      if (items.length > 0) items[(idx + 1) % items.length]?.focus();
    } else if (event.key === "ArrowUp") {
      event.preventDefault();
      if (items.length > 0) items[(idx - 1 + items.length) % items.length]?.focus();
    }
  });

  // When notification opens, close profile menu
  if (notifTrigger) {
    notifTrigger.addEventListener("click", () => {
      if (!panel.hidden) {
        setOpen(false);
      }
      closeQuickAction();
    });
  }

  document.addEventListener("click", (event) => {
    if (!root.contains(event.target) && !panel.hidden) {
      setOpen(false);
    }
  });

  document.addEventListener("keydown", (event) => {
    if (event.key === "Escape" && !panel.hidden) {
      setOpen(false);
      trigger.focus();
    }
  });
})();

// ==========================================
// FAIRSHARE QUICK ACTION POPUP (+ Buat)
// ==========================================
(() => {
  const root = document.querySelector("[data-quick-action-root]");
  if (!root) return;
  const trigger = root.querySelector("[data-quick-action-toggle]");
  const menu = root.querySelector("[data-quick-action-menu]");
  if (!trigger || !menu) return;

  const profileRoot = document.querySelector("[data-profile-menu]");
  const profilePanel = profileRoot?.querySelector("[data-profile-panel]");
  const notifRoot = document.querySelector("[data-notification-root]");
  const notifPanel = notifRoot?.querySelector("[data-notification-panel]");

  const closeOtherPopups = () => {
    if (profilePanel && !profilePanel.hidden) {
      profilePanel.hidden = true;
      profileRoot?.querySelector("[data-profile-toggle]")?.setAttribute("aria-expanded", "false");
    }
    if (notifPanel && !notifPanel.hidden) {
      notifPanel.hidden = true;
      notifRoot?.querySelector("[data-notification-toggle]")?.setAttribute("aria-expanded", "false");
    }
  };

  const setOpen = (open) => {
    if (open) closeOtherPopups();
    menu.hidden = !open;
    trigger.setAttribute("aria-expanded", open ? "true" : "false");
    trigger.classList.toggle("active", open);
  };

  trigger.addEventListener("click", (e) => {
    e.stopPropagation();
    setOpen(menu.hidden);
  });

  document.addEventListener("click", (e) => {
    if (!root.contains(e.target) && !menu.hidden) {
      setOpen(false);
    }
  });

  document.addEventListener("keydown", (e) => {
    if (e.key === "Escape" && !menu.hidden) {
      setOpen(false);
      trigger.focus();
    }
  });

  // Global modal open/close helpers
  document.querySelectorAll("[data-modal-open]").forEach((btn) => {
    btn.addEventListener("click", () => {
      const modalId = btn.getAttribute("data-modal-open");
      const target = document.getElementById(modalId);
      if (target) {
        setOpen(false);
        target.hidden = false;
      }
    });
  });

  document.querySelectorAll("[data-modal-close]").forEach((btn) => {
    btn.addEventListener("click", () => {
      const modalId = btn.getAttribute("data-modal-close");
      const target = document.getElementById(modalId);
      if (target) {
        target.hidden = true;
      }
    });
  });

  document.querySelectorAll(".modal-overlay").forEach((overlay) => {
    overlay.addEventListener("click", (e) => {
      if (e.target === overlay) {
        overlay.hidden = true;
      }
    });
  });
})();

// ==========================================
// FAIRSHARE CONTRIBUTION BAR CHART TOOLTIP
// ==========================================
(() => {
  const charts = document.querySelectorAll("[data-fs-bar-chart]");
  if (!charts.length) return;

  charts.forEach((chart) => {
    const plot = chart.querySelector("[data-fs-bar-plot]");
    const tooltip = chart.querySelector("[data-fs-bar-tooltip]");
    const cols = chart.querySelectorAll(".fs-bar-col");
    if (!plot || !tooltip || !cols.length) return;

    const ttDate = tooltip.querySelector("[data-tt-date]");
    const ttDelta = tooltip.querySelector("[data-tt-delta]");
    const ttEvents = tooltip.querySelector("[data-tt-events]");

    const showTooltip = (col) => {
      if (ttDate) ttDate.textContent = col.dataset.barDate || "";
      if (ttDelta) ttDelta.textContent = col.dataset.barDelta || "0.00";
      if (ttEvents) ttEvents.textContent = col.dataset.barEvents || "0 event";

      tooltip.hidden = false;

      const plotRect = plot.getBoundingClientRect();
      const colRect = col.getBoundingClientRect();
      const fill = col.querySelector(".fs-bar-fill");
      const anchorRect = fill ? fill.getBoundingClientRect() : colRect;
      const ttRect = tooltip.getBoundingClientRect();

      const centerX = colRect.left - plotRect.left + colRect.width / 2;
      const minLeft = 6;
      const maxLeft = Math.max(minLeft, plotRect.width - ttRect.width - 6);
      const left = Math.min(maxLeft, Math.max(minLeft, centerX - ttRect.width / 2));

      const barTop = fill
        ? anchorRect.top - plotRect.top
        : plotRect.height - 28;
      let top = barTop - ttRect.height - 10;
      if (top < 4) {
        top = Math.min(plotRect.height - ttRect.height - 4, Math.max(4, barTop + 10));
      }

      tooltip.style.left = `${Math.round(left)}px`;
      tooltip.style.top = `${Math.round(top)}px`;
    };

    const hideTooltip = () => {
      tooltip.hidden = true;
    };

    cols.forEach((col) => {
      col.addEventListener("mouseenter", () => showTooltip(col));
      col.addEventListener("focus", () => showTooltip(col));
      col.addEventListener("click", () => showTooltip(col));
      col.addEventListener("mouseleave", hideTooltip);
      col.addEventListener("blur", hideTooltip);
      col.addEventListener("keydown", (e) => {
        if (e.key === "Escape") {
          hideTooltip();
          col.blur();
        }
      });
    });

    plot.addEventListener("mouseleave", hideTooltip);
  });
})();

// ==========================================
// FAIRSHARE CUSTOM ACCESSIBLE SELECT POP-OUT
// ==========================================
(() => {
  const roots = Array.from(document.querySelectorAll("[data-fs-select]"));
  if (!roots.length) return;

  const instances = [];

  const closeTopbarPopups = () => {
    const profilePanel = document.querySelector("[data-profile-panel]");
    if (profilePanel && !profilePanel.hidden) {
      profilePanel.hidden = true;
      document.querySelector("[data-profile-toggle]")?.setAttribute("aria-expanded", "false");
    }
    const notifPanel = document.querySelector("[data-notification-panel]");
    if (notifPanel && !notifPanel.hidden) {
      notifPanel.hidden = true;
      document.querySelector("[data-notification-toggle]")?.setAttribute("aria-expanded", "false");
    }
    const qaMenu = document.querySelector("[data-quick-action-menu]");
    if (qaMenu && !qaMenu.hidden) {
      qaMenu.hidden = true;
      const qaBtn = document.querySelector("[data-quick-action-toggle]");
      qaBtn?.setAttribute("aria-expanded", "false");
      qaBtn?.classList.remove("active");
    }
  };

  roots.forEach((root, idx) => {
    const native = root.querySelector("select");
    if (!native) return;

    const menuId = `fs-select-menu-${idx + 1}`;
    const labelEl = native.id ? document.querySelector(`label[for="${native.id}"]`) : null;
    if (labelEl && !labelEl.id) {
      labelEl.id = `fs-select-label-${idx + 1}`;
    }

    const trigger = document.createElement("button");
    trigger.type = "button";
    trigger.className = "fs-select-trigger";
    trigger.setAttribute("data-fs-select-trigger", "");
    trigger.setAttribute("role", "combobox");
    trigger.setAttribute("aria-haspopup", "listbox");
    trigger.setAttribute("aria-expanded", "false");
    trigger.setAttribute("aria-controls", menuId);
    if (labelEl) {
      trigger.setAttribute("aria-labelledby", labelEl.id);
    }

    const valueSpan = document.createElement("span");
    valueSpan.className = "fs-select-value";

    const chevronSpan = document.createElement("span");
    chevronSpan.className = "fs-select-chevron";
    chevronSpan.setAttribute("aria-hidden", "true");
    chevronSpan.innerHTML =
      '<svg viewBox="0 0 20 20" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="5 8 10 13 15 8"/></svg>';

    trigger.append(valueSpan, chevronSpan);

    const menu = document.createElement("div");
    menu.className = "fs-select-menu";
    menu.id = menuId;
    menu.setAttribute("role", "listbox");
    menu.setAttribute("data-fs-select-menu", "");
    if (labelEl) {
      menu.setAttribute("aria-labelledby", labelEl.id);
    }
    menu.hidden = true;

    let optionButtons = [];
    let activeIndex = -1;

    const syncSelectedDisplay = () => {
      const selectedOpt = native.options[native.selectedIndex] || native.options[0];
      const text = selectedOpt ? selectedOpt.textContent.trim() : "";
      const isEmpty = !selectedOpt || selectedOpt.value === "";
      valueSpan.textContent = text;
      valueSpan.classList.toggle("is-placeholder", isEmpty);

      optionButtons.forEach((btn, i) => {
        const isSel = i === native.selectedIndex;
        btn.setAttribute("aria-selected", isSel ? "true" : "false");
      });
    };

    const setActiveIndex = (nextIdx) => {
      if (!optionButtons.length) return;
      const clamped = Math.max(0, Math.min(optionButtons.length - 1, nextIdx));
      activeIndex = clamped;
      optionButtons.forEach((btn, i) => {
        btn.classList.toggle("is-active", i === clamped);
      });
      const activeBtn = optionButtons[clamped];
      if (activeBtn) {
        trigger.setAttribute("aria-activedescendant", activeBtn.id);
        activeBtn.scrollIntoView({ block: "nearest" });
      }
    };

    const updatePlacement = () => {
      const rect = trigger.getBoundingClientRect();
      const spaceBelow = window.innerHeight - rect.bottom;
      const spaceAbove = rect.top;
      const needed = Math.min(240, menu.scrollHeight + 16);
      if (spaceBelow < needed && spaceAbove > spaceBelow) {
        menu.setAttribute("data-placement", "top");
      } else {
        menu.removeAttribute("data-placement");
      }
    };

    const close = ({ focusTrigger = false } = {}) => {
      if (menu.hidden) return;
      menu.hidden = true;
      trigger.setAttribute("aria-expanded", "false");
      trigger.removeAttribute("aria-activedescendant");
      optionButtons.forEach((btn) => btn.classList.remove("is-active"));
      if (focusTrigger) {
        trigger.focus();
      }
    };

    const open = () => {
      instances.forEach((inst) => {
        if (inst.root !== root) inst.close();
      });
      closeTopbarPopups();
      menu.hidden = false;
      trigger.setAttribute("aria-expanded", "true");
      updatePlacement();
      setActiveIndex(native.selectedIndex >= 0 ? native.selectedIndex : 0);
    };

    const selectIndex = (index) => {
      if (index < 0 || index >= native.options.length) return;
      const opt = native.options[index];
      if (opt.disabled) return;
      const changed = native.selectedIndex !== index;
      native.selectedIndex = index;
      syncSelectedDisplay();
      if (changed) {
        native.dispatchEvent(new Event("change", { bubbles: true }));
      }
      close({ focusTrigger: true });
    };

    const buildOptions = () => {
      menu.innerHTML = "";
      optionButtons = Array.from(native.options).map((opt, i) => {
        const btn = document.createElement("button");
        btn.type = "button";
        btn.className = "fs-select-option";
        btn.id = `${menuId}-opt-${i}`;
        btn.setAttribute("role", "option");
        btn.setAttribute("data-value", opt.value);
        if (opt.value === "") {
          btn.setAttribute("data-empty", "true");
        }
        if (opt.disabled) {
          btn.disabled = true;
        }
        btn.tabIndex = -1;

        const lbl = document.createElement("span");
        lbl.className = "fs-select-option-label";
        lbl.textContent = opt.textContent.trim();

        const check = document.createElement("span");
        check.className = "fs-select-check";
        check.setAttribute("aria-hidden", "true");
        check.innerHTML =
          '<svg viewBox="0 0 20 20" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><polyline points="4 10.5 8 14.5 16 6.5"/></svg>';

        btn.append(lbl, check);

        btn.addEventListener("mouseenter", () => setActiveIndex(i));
        btn.addEventListener("click", (event) => {
          event.stopPropagation();
          selectIndex(i);
        });

        menu.appendChild(btn);
        return btn;
      });
      syncSelectedDisplay();
    };

    native.tabIndex = -1;
    native.setAttribute("aria-hidden", "true");
    root.classList.add("is-enhanced");
    root.append(trigger, menu);
    buildOptions();

    trigger.addEventListener("click", (event) => {
      event.stopPropagation();
      if (menu.hidden) {
        open();
      } else {
        close();
      }
    });

    trigger.addEventListener("keydown", (event) => {
      const isOpen = !menu.hidden;
      switch (event.key) {
        case "ArrowDown":
          event.preventDefault();
          if (!isOpen) {
            open();
          } else {
            setActiveIndex(activeIndex + 1);
          }
          break;
        case "ArrowUp":
          event.preventDefault();
          if (!isOpen) {
            open();
          } else {
            setActiveIndex(activeIndex - 1);
          }
          break;
        case "Home":
          if (isOpen) {
            event.preventDefault();
            setActiveIndex(0);
          }
          break;
        case "End":
          if (isOpen) {
            event.preventDefault();
            setActiveIndex(optionButtons.length - 1);
          }
          break;
        case "Enter":
        case " ":
          event.preventDefault();
          if (!isOpen) {
            open();
          } else if (activeIndex >= 0) {
            selectIndex(activeIndex);
          }
          break;
        case "Escape":
          if (isOpen) {
            event.preventDefault();
            close({ focusTrigger: true });
          }
          break;
        case "Tab":
          if (isOpen) {
            close();
          }
          break;
      }
    });

    if (labelEl) {
      labelEl.addEventListener("click", (event) => {
        event.preventDefault();
        trigger.focus();
        open();
      });
    }

    native.addEventListener("change", syncSelectedDisplay);
    native.addEventListener("invalid", () => {
      open();
      trigger.focus();
    });

    if (native.form) {
      native.form.addEventListener("reset", () => {
        requestAnimationFrame(syncSelectedDisplay);
      });
    }

    instances.push({ root, close, menu });
  });

  document.addEventListener(
    "click",
    (event) => {
      instances.forEach((inst) => {
        if (!inst.root.contains(event.target) && !inst.menu.hidden) {
          inst.close();
        }
      });
    },
    true
  );

  document.addEventListener("keydown", (event) => {
    if (event.key === "Escape") {
      instances.forEach((inst) => {
        if (!inst.menu.hidden) {
          inst.close({ focusTrigger: true });
        }
      });
    }
  });
})();


// ==========================================
// CLASS ELLIPSIS ACTION MENU & CONFIRM MODALS
// ==========================================
(() => {
  const roots = Array.from(document.querySelectorAll("[data-class-action-root]"));
  const closeAllMenus = () => {
    roots.forEach((root) => {
      const btn = root.querySelector("[data-class-action-toggle]");
      const menu = root.querySelector("[data-class-action-menu]");
      if (menu) menu.hidden = true;
      if (btn) btn.setAttribute("aria-expanded", "false");
    });
  };

  roots.forEach((root) => {
    const btn = root.querySelector("[data-class-action-toggle]");
    const menu = root.querySelector("[data-class-action-menu]");
    if (!btn || !menu) return;

    btn.addEventListener("click", (e) => {
      e.stopPropagation();
      const willOpen = menu.hidden;
      closeAllMenus();
      if (willOpen) {
        menu.hidden = false;
        btn.setAttribute("aria-expanded", "true");
      }
    });
  });

  document.addEventListener("click", (e) => {
    if (!e.target.closest("[data-class-action-root]")) {
      closeAllMenus();
    }
  });

  document.addEventListener("keydown", (e) => {
    if (e.key === "Escape") {
      closeAllMenus();
    }
  });

  // Leave Class Modal trigger
  document.querySelectorAll("[data-leave-class-btn]").forEach((btn) => {
    btn.addEventListener("click", () => {
      closeAllMenus();
      const modal = document.getElementById("leaveClassModal");
      if (!modal) return;
      const idEl = document.getElementById("leaveClassId");
      const nameEl = document.getElementById("leaveClassName");
      const codeEl = document.getElementById("leaveClassCode");
      if (idEl) idEl.value = btn.getAttribute("data-class-id") || "";
      if (nameEl) nameEl.textContent = btn.getAttribute("data-class-name") || "—";
      if (codeEl) codeEl.textContent = btn.getAttribute("data-class-code") || "—";
      modal.hidden = false;
    });
  });

  // Delete Class Modal trigger + 2nd confirmation name match
  const deleteInput = document.getElementById("deleteClassConfirmInput");
  const deleteSubmit = document.getElementById("deleteClassSubmitBtn");
  let expectedClassName = "";

  const syncDeleteConfirmState = () => {
    if (!deleteInput || !deleteSubmit) return;
    deleteSubmit.disabled = deleteInput.value.trim() !== expectedClassName.trim() || expectedClassName.trim() === "";
  };

  if (deleteInput) {
    deleteInput.addEventListener("input", syncDeleteConfirmState);
  }

  document.querySelectorAll("[data-delete-class-btn]").forEach((btn) => {
    btn.addEventListener("click", () => {
      closeAllMenus();
      const modal = document.getElementById("deleteClassModal");
      if (!modal) return;
      expectedClassName = btn.getAttribute("data-class-name") || "";
      const setText = (id, val) => {
        const el = document.getElementById(id);
        if (el) el.textContent = val;
      };
      const idEl = document.getElementById("deleteClassId");
      if (idEl) idEl.value = btn.getAttribute("data-class-id") || "";
      setText("deleteClassName", expectedClassName || "—");
      setText("deleteClassExpected", expectedClassName || "—");
      setText("deleteClassCode", btn.getAttribute("data-class-code") || "—");
      setText("deleteClassStudents", btn.getAttribute("data-student-count") || "0");
      setText("deleteClassTeams", btn.getAttribute("data-team-count") || "0");
      setText("deleteClassTasks", btn.getAttribute("data-task-count") || "0");
      if (deleteInput) {
        deleteInput.value = "";
      }
      syncDeleteConfirmState();
      modal.hidden = false;
      deleteInput?.focus();
    });
  });
})();


// ==========================================
// TEAMS PAGE: SINGLE "KELOMPOK" DROPDOWN & MODALS
// ==========================================
(() => {
  const root = document.querySelector("[data-team-action-root]");
  if (!root && !document.getElementById("joinGroupModal") && !document.getElementById("createGroupModal")) return;

  const trigger = root ? root.querySelector("[data-team-action-toggle]") : null;
  const menu = root ? root.querySelector("[data-team-action-menu]") : null;

  const closeOtherPopups = () => {
    const profilePanel = document.querySelector("[data-profile-panel]");
    if (profilePanel && !profilePanel.hidden) {
      profilePanel.hidden = true;
      document.querySelector("[data-profile-toggle]")?.setAttribute("aria-expanded", "false");
    }
    const notifPanel = document.querySelector("[data-notification-panel]");
    if (notifPanel && !notifPanel.hidden) {
      notifPanel.hidden = true;
      document.querySelector("[data-notification-toggle]")?.setAttribute("aria-expanded", "false");
    }
  };

  const getEnabledItems = () => {
    if (!menu) return [];
    return Array.from(menu.querySelectorAll(".team-action-item:not([disabled]):not(.is-disabled)"));
  };

  const openMenu = (focusTarget = "first") => {
    if (!menu || !trigger) return;
    closeOtherPopups();
    menu.hidden = false;
    trigger.setAttribute("aria-expanded", "true");
    trigger.classList.add("is-open");
    const items = getEnabledItems();
    if (items.length > 0) {
      const target = focusTarget === "last" ? items[items.length - 1] : items[0];
      target.focus();
    }
  };

  const closeMenu = (focusTrigger = false) => {
    if (!menu || !trigger) return;
    menu.hidden = true;
    trigger.setAttribute("aria-expanded", "false");
    trigger.classList.remove("is-open");
    if (focusTrigger) trigger.focus();
  };

  if (trigger && menu) {
    trigger.addEventListener("click", (e) => {
      e.preventDefault();
      e.stopPropagation();
      if (menu.hidden) {
        openMenu("first");
      } else {
        closeMenu(false);
      }
    });

    trigger.addEventListener("keydown", (e) => {
      if (e.key === "ArrowDown") {
        e.preventDefault();
        openMenu("first");
      } else if (e.key === "ArrowUp") {
        e.preventDefault();
        openMenu("last");
      } else if (e.key === "Escape" && !menu.hidden) {
        e.preventDefault();
        closeMenu(true);
      }
    });

    menu.addEventListener("keydown", (e) => {
      const items = getEnabledItems();
      const idx = items.indexOf(document.activeElement);
      if (e.key === "ArrowDown") {
        e.preventDefault();
        if (items.length > 0) items[(idx + 1) % items.length]?.focus();
      } else if (e.key === "ArrowUp") {
        e.preventDefault();
        if (items.length > 0) items[(idx - 1 + items.length) % items.length]?.focus();
      } else if (e.key === "Home") {
        e.preventDefault();
        if (items.length > 0) items[0]?.focus();
      } else if (e.key === "End") {
        e.preventDefault();
        if (items.length > 0) items[items.length - 1]?.focus();
      } else if (e.key === "Escape") {
        e.preventDefault();
        closeMenu(true);
      }
    });

    document.addEventListener("click", (e) => {
      if (!root.contains(e.target) && !menu.hidden) {
        closeMenu(false);
      }
    });

    document.addEventListener("keydown", (e) => {
      if (e.key === "Escape" && !menu.hidden) {
        closeMenu(true);
      }
    });
  }

  const openModalById = (id) => {
    const modal = document.getElementById(id);
    if (!modal) return;
    closeMenu(false);
    modal.hidden = false;
    const firstInput = modal.querySelector("input:not([type='hidden']), select, textarea");
    if (firstInput) setTimeout(() => firstInput.focus(), 50);
  };

  document.querySelectorAll("[data-team-modal-open]").forEach((btn) => {
    btn.addEventListener("click", () => {
      const targetId = btn.getAttribute("data-team-modal-open");
      if (targetId) openModalById(targetId);
    });
  });

  document.querySelectorAll("[data-modal-close]").forEach((btn) => {
    btn.addEventListener("click", () => {
      const targetId = btn.getAttribute("data-modal-close");
      const modal = targetId ? document.getElementById(targetId) : null;
      if (modal) modal.hidden = true;
    });
  });

  document.querySelectorAll(".modal-overlay").forEach((overlay) => {
    overlay.addEventListener("click", (e) => {
      if (e.target === overlay) overlay.hidden = true;
    });
  });

  document.addEventListener("keydown", (e) => {
    if (e.key === "Escape") {
      document.querySelectorAll(".modal-overlay").forEach((overlay) => {
        if (!overlay.hidden) overlay.hidden = true;
      });
    }
  });

  // Auto-open modal on #create-group / #join-group or ?modal=create / ?modal=join
  const params = new URLSearchParams(window.location.search);
  const modalParam = params.get("modal");
  const hash = window.location.hash;
  if (hash === "#create-group" || modalParam === "create") {
    openModalById("createGroupModal");
  } else if (hash === "#join-group" || modalParam === "join") {
    openModalById("joinGroupModal");
  }

  // Team detail section anchor navigation active state
  const detailNavTabs = Array.from(document.querySelectorAll(".team-detail-nav .monitoring-tab"));
  if (detailNavTabs.length > 0) {
    detailNavTabs.forEach((tab) => {
      tab.addEventListener("click", () => {
        detailNavTabs.forEach((t) => t.classList.remove("active"));
        tab.classList.add("active");
      });
    });
  }
})();

// Task Detail: WEI V1 expandable validation detail toggle & client-side filter
window.fsToggleV1Detail = function (detailId, triggerEl) {
  const el = document.getElementById(detailId);
  if (!el) return;
  const isOpen = !el.classList.contains("open");
  el.classList.toggle("open", isOpen);
  if (isOpen) {
    el.removeAttribute("hidden");
  } else {
    el.setAttribute("hidden", "");
  }
  if (triggerEl && typeof triggerEl.setAttribute === "function") {
    triggerEl.setAttribute("aria-expanded", isOpen ? "true" : "false");
    triggerEl.classList.toggle("is-active", isOpen);
  }
};

document.addEventListener("DOMContentLoaded", () => {
  const bar = document.querySelector("[data-v1-filter-bar]");
  if (!bar) return;
  const memberSel = bar.querySelector('[data-v1-filter="member"]');
  const sourceSel = bar.querySelector('[data-v1-filter="source"]');
  const statusSel = bar.querySelector('[data-v1-filter="status"]');
  const resetBtn = bar.querySelector("[data-v1-filter-reset]");
  const countEl = bar.querySelector("[data-v1-filter-count]");

  const pag = document.querySelector("[data-v1-pagination]");
  const pageInfoEl = pag ? pag.querySelector("[data-v1-page-info]") : null;
  const pageSizeSel = pag ? pag.querySelector("[data-v1-page-size]") : null;
  const prevBtn = pag ? pag.querySelector("[data-v1-page-prev]") : null;
  const nextBtn = pag ? pag.querySelector("[data-v1-page-next]") : null;
  const pageIndicatorEl = pag ? pag.querySelector("[data-v1-page-indicator]") : null;

  const rows = Array.from(document.querySelectorAll("[data-v1-row]"));
  const cards = Array.from(document.querySelectorAll("[data-v1-card]"));
  let currentPage = 1;

  const closeAllDetails = () => {
    document.querySelectorAll(".v1-detail-row.open, .v1-mobile-detail.open").forEach((det) => {
      det.classList.remove("open");
      det.setAttribute("hidden", "");
    });
    document.querySelectorAll(".v1-detail-btn[aria-expanded='true'], .v1-mobile-toggle[aria-expanded='true']").forEach((btn) => {
      btn.setAttribute("aria-expanded", "false");
      btn.classList.remove("is-active");
    });
  };

  const renderV1View = () => {
    const m = memberSel ? memberSel.value : "all";
    const s = sourceSel ? sourceSel.value : "all";
    const st = statusSel ? statusSel.value : "all";

    closeAllDetails();

    const matchedIndices = [];
    rows.forEach((row, idx) => {
      const match =
        (m === "all" || row.dataset.member === m) &&
        (s === "all" || row.dataset.source === s) &&
        (st === "all" || row.dataset.status === st);
      if (match) matchedIndices.push(idx);
    });

    const totalMatched = matchedIndices.length;
    const rawSize = pageSizeSel ? pageSizeSel.value : "10";
    const perPage = rawSize === "all" ? Math.max(1, totalMatched) : Math.max(1, parseInt(rawSize, 10) || 10);
    const totalPages = Math.max(1, Math.ceil(totalMatched / perPage));
    if (currentPage > totalPages) currentPage = totalPages;
    if (currentPage < 1) currentPage = 1;

    const startIdx = (currentPage - 1) * perPage;
    const endIdx = Math.min(totalMatched, startIdx + perPage);
    const visibleSet = new Set(matchedIndices.slice(startIdx, endIdx));

    rows.forEach((row, idx) => {
      const isShown = visibleSet.has(idx);
      row.style.display = isShown ? "" : "none";
      const det = document.getElementById(row.dataset.detailId || "");
      if (det) {
        det.style.display = isShown ? "" : "none";
      }
    });

    cards.forEach((card, idx) => {
      card.style.display = visibleSet.has(idx) ? "" : "none";
    });

    if (countEl) {
      countEl.textContent = `${totalMatched} aktivitas ditampilkan`;
    }
    if (pageInfoEl) {
      pageInfoEl.textContent =
        totalMatched === 0
          ? "Tidak ada aktivitas yang sesuai filter"
          : `Menampilkan ${startIdx + 1}–${endIdx} dari ${totalMatched} aktivitas`;
    }
    if (pageIndicatorEl) {
      pageIndicatorEl.textContent = `Hal ${currentPage} / ${totalPages}`;
    }
    if (prevBtn) {
      prevBtn.disabled = currentPage <= 1;
    }
    if (nextBtn) {
      nextBtn.disabled = currentPage >= totalPages || totalMatched === 0;
    }
  };

  [memberSel, sourceSel, statusSel].forEach((el) => {
    if (el) {
      el.addEventListener("change", () => {
        currentPage = 1;
        renderV1View();
      });
    }
  });

  if (pageSizeSel) {
    pageSizeSel.addEventListener("change", () => {
      currentPage = 1;
      renderV1View();
    });
  }

  if (prevBtn) {
    prevBtn.addEventListener("click", () => {
      if (currentPage > 1) {
        currentPage -= 1;
        renderV1View();
      }
    });
  }

  if (nextBtn) {
    nextBtn.addEventListener("click", () => {
      currentPage += 1;
      renderV1View();
    });
  }

  if (resetBtn) {
    resetBtn.addEventListener("click", () => {
      if (memberSel) memberSel.value = "all";
      if (sourceSel) sourceSel.value = "all";
      if (statusSel) statusSel.value = "all";
      currentPage = 1;
      renderV1View();
    });
  }

  renderV1View();
});

// Class Detail: Sync Project Manager select with Initial Members checklist
document.addEventListener("DOMContentLoaded", () => {
  const pmSelects = Array.from(document.querySelectorAll("[data-pm-select]"));
  pmSelects.forEach((selectEl) => {
    const form = selectEl.closest("form");
    if (!form) return;
    const memberItems = Array.from(form.querySelectorAll("[data-initial-member-item]"));
    if (memberItems.length === 0) return;

    const syncPmWithMembers = () => {
      const selectedPmId = (selectEl.value || "").trim().toLowerCase();
      memberItems.forEach((item) => {
        const itemId = (item.getAttribute("data-initial-member-item") || "").trim().toLowerCase();
        const checkbox = item.querySelector('input[type="checkbox"]');
        const pmTag = item.querySelector(".modal-choice-pm-tag");
        const isPm = selectedPmId !== "" && itemId === selectedPmId;

        item.classList.toggle("is-disabled", isPm);
        if (checkbox) {
          if (isPm) {
            checkbox.checked = false;
            checkbox.disabled = true;
          } else {
            checkbox.disabled = false;
          }
        }
        if (pmTag) {
          if (isPm) {
            pmTag.removeAttribute("hidden");
          } else {
            pmTag.setAttribute("hidden", "");
          }
        }
      });
    };

    selectEl.addEventListener("change", syncPmWithMembers);
    syncPmWithMembers();
  });
});

// Teams & Class Detail: Global confirmation modals for Leave Team & Remove Member
document.addEventListener("DOMContentLoaded", () => {
  const leaveModal = document.getElementById("leaveTeamModal");
  const leaveIdEl = document.getElementById("leaveTeamId");
  const leaveNameEl = document.getElementById("leaveTeamName");

  document.querySelectorAll("[data-leave-team-open]").forEach((btn) => {
    btn.addEventListener("click", () => {
      if (!leaveModal) return;
      if (leaveIdEl) leaveIdEl.value = btn.getAttribute("data-team-id") || "";
      if (leaveNameEl) leaveNameEl.textContent = btn.getAttribute("data-team-name") || "-";
      leaveModal.hidden = false;
    });
  });

  const removeModal = document.getElementById("removeMemberModal");
  const rmTeamIdEl = document.getElementById("removeMemberTeamId");
  const rmUserIdEl = document.getElementById("removeMemberUserId");
  const rmTeamNameEl = document.getElementById("removeMemberTeamName");
  const rmUserNameEl = document.getElementById("removeMemberUserName");

  document.querySelectorAll("[data-remove-member-open]").forEach((btn) => {
    btn.addEventListener("click", () => {
      if (!removeModal) return;
      if (rmTeamIdEl) rmTeamIdEl.value = btn.getAttribute("data-team-id") || "";
      if (rmUserIdEl) rmUserIdEl.value = btn.getAttribute("data-member-id") || "";
      if (rmTeamNameEl) rmTeamNameEl.textContent = btn.getAttribute("data-team-name") || "-";
      if (rmUserNameEl) rmUserNameEl.textContent = btn.getAttribute("data-member-name") || "-";
      removeModal.hidden = false;
    });
  });

  // Ensure modal close, backdrop click, and Escape always work even on pages without [data-team-action-root]
  document.querySelectorAll("[data-modal-close]").forEach((btn) => {
    btn.addEventListener("click", () => {
      const modalId = btn.getAttribute("data-modal-close");
      const target = modalId ? document.getElementById(modalId) : btn.closest(".modal-overlay");
      if (target) target.hidden = true;
    });
  });

  document.querySelectorAll(".modal-overlay").forEach((overlay) => {
    overlay.addEventListener("click", (e) => {
      if (e.target === overlay) overlay.hidden = true;
    });
  });

  document.addEventListener("keydown", (e) => {
    if (e.key !== "Escape") return;
    [leaveModal, removeModal].forEach((m) => {
      if (m && !m.hidden) m.hidden = true;
    });
  });

  // Daily activity stacked bar chart tooltip (task_detail.php)
  document.querySelectorAll("[data-trend-chart]").forEach((chartCard) => {
    const wrap = chartCard.querySelector(".fs-trend-chart-wrap");
    const tooltip = chartCard.querySelector("[data-trend-tooltip]");
    const cols = chartCard.querySelectorAll("[data-trend-col]");
    if (!wrap || !tooltip || !cols.length) return;

    let pinnedCol = null;

    const renderTooltip = (col) => {
      const dateLabel = col.getAttribute("data-date-label") || "";
      const totalPts = col.getAttribute("data-total-points") || "0.00";
      const totalEvs = col.getAttribute("data-total-events") || "0";
      const metricLabel = col.getAttribute("data-metric-label") || "Filtered Delta";
      let breakdown = [];
      try {
        breakdown = JSON.parse(col.getAttribute("data-breakdown") || "[]");
      } catch (_err) {
        breakdown = [];
      }

      tooltip.textContent = "";

      const head = document.createElement("div");
      head.className = "fs-trend-tip-head";
      const titleEl = document.createElement("strong");
      titleEl.textContent = dateLabel;
      const sumEl = document.createElement("span");
      sumEl.textContent = `${totalPts} ${metricLabel} · ${totalEvs} aktivitas`;
      head.appendChild(titleEl);
      head.appendChild(sumEl);
      tooltip.appendChild(head);

      if (Array.isArray(breakdown) && breakdown.length > 0) {
        const list = document.createElement("div");
        list.className = "fs-trend-tip-list";
        breakdown.forEach((item) => {
          const row = document.createElement("div");
          row.className = "fs-trend-tip-row";

          const left = document.createElement("span");
          left.className = "fs-trend-tip-name";
          const dot = document.createElement("span");
          dot.className = "fs-color-dot";
          dot.style.backgroundColor = item.color || "#6355e8";
          const nameTxt = document.createElement("span");
          nameTxt.textContent = item.name || "Anggota";
          left.appendChild(dot);
          left.appendChild(nameTxt);

          const right = document.createElement("span");
          right.className = "fs-trend-tip-val";
          right.textContent = `${item.points} (${item.events} ev)`;

          row.appendChild(left);
          row.appendChild(right);
          list.appendChild(row);
        });
        tooltip.appendChild(list);
      }

      cols.forEach((c) => c.classList.toggle("is-active", c === col));
      tooltip.hidden = false;

      const wrapRect = wrap.getBoundingClientRect();
      const colRect = col.getBoundingClientRect();
      const tipW = tooltip.offsetWidth || 220;
      const centerX = colRect.left - wrapRect.left + colRect.width / 2;
      const clampedLeft = Math.max(8, Math.min(wrapRect.width - tipW - 8, centerX - tipW / 2));
      tooltip.style.left = `${clampedLeft}px`;
    };

    const hideTooltip = () => {
      tooltip.hidden = true;
      cols.forEach((c) => c.classList.remove("is-active"));
    };

    cols.forEach((col) => {
      col.addEventListener("mouseenter", () => {
        if (!pinnedCol) renderTooltip(col);
      });
      col.addEventListener("focus", () => {
        renderTooltip(col);
      });
      col.addEventListener("mouseleave", () => {
        if (!pinnedCol) hideTooltip();
      });
      col.addEventListener("blur", () => {
        if (!pinnedCol) hideTooltip();
      });
      col.addEventListener("click", (ev) => {
        ev.stopPropagation();
        if (pinnedCol === col) {
          pinnedCol = null;
          hideTooltip();
        } else {
          pinnedCol = col;
          renderTooltip(col);
        }
      });
      col.addEventListener("keydown", (ev) => {
        if (ev.key === "Enter" || ev.key === " ") {
          ev.preventDefault();
          col.dispatchEvent(new MouseEvent("click", { bubbles: true }));
        }
      });
    });

    document.addEventListener("click", (ev) => {
      if (pinnedCol && !chartCard.contains(ev.target)) {
        pinnedCol = null;
        hideTooltip();
      }
    });
  });
});
