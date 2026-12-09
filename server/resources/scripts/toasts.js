// Alert toasts: hiding one is remembered for this browser tab (sessionStorage), so the page that
// reloads after a form action does not bring a notification back that was just dismissed. The
// alert itself stays open until it is acknowledged on /alerts.
const TOAST_KEY = "wyt.dismissedAlerts";

function dismissedAlerts(storage) {
  try {
    const raw = storage ? storage.getItem(TOAST_KEY) : null;
    const list = raw ? JSON.parse(raw) : [];
    return Array.isArray(list) ? list.map(String) : [];
  } catch (e) {
    return [];
  }
}

function setupToasts(doc, storage) {
  doc = doc || document;
  if (storage === undefined) {
    try {
      storage = typeof sessionStorage === "undefined" ? null : sessionStorage;
    } catch (e) {
      storage = null;
    }
  }
  const hidden = dismissedAlerts(storage);
  doc.querySelectorAll(".toast[data-alert-id]").forEach(function (toast) {
    const id = String(toast.getAttribute("data-alert-id"));
    if (hidden.indexOf(id) !== -1) {
      toast.hidden = true;
      return;
    }
    const close = toast.querySelector(".toast-close");
    if (!close) {
      return;
    }
    close.hidden = false;
    close.addEventListener("click", function () {
      toast.hidden = true;
      if (hidden.indexOf(id) === -1) {
        hidden.push(id);
      }
      try {
        storage && storage.setItem(TOAST_KEY, JSON.stringify(hidden));
      } catch (e) {
        // the toast stays hidden until the next page load
      }
    });
  });
}

// New alerts appear without reloading: every few seconds the server is asked for the banner, the
// list of open alerts (on /alerts) and their number (in the header).
const ALERT_REFRESH_MS = 15000;

function applyAlertUpdate(doc, update, storage) {
  const banner = doc.getElementById("alerts-live");
  if (banner && banner.innerHTML !== update.banner) {
    banner.innerHTML = update.banner;
    setupToasts(doc, storage);
  }
  const list = doc.getElementById("open-alerts");
  // A button the parent is on would lose the focus.
  const inUse = doc.activeElement && list && list.contains(doc.activeElement);
  if (list && !inUse && list.innerHTML !== update.list) {
    list.innerHTML = update.list;
  }
  const count = update.count ? " (" + update.count + ")" : "";
  doc.querySelectorAll(".alert-count").forEach(function (label) {
    label.textContent = count;
  });
}

function refreshAlerts(doc, fetchFn) {
  if (doc.hidden) {
    return Promise.resolve();
  }
  return fetchFn("/alerts/live", { credentials: "same-origin", cache: "no-store" })
    .then(function (response) {
      // A redirect is the sign-in page of an expired session: leave what is shown.
      return response.ok && !response.redirected ? response.json() : null;
    })
    .then(function (update) {
      if (update) {
        applyAlertUpdate(doc, update);
      }
    })
    .catch(function () {
      // no connection: try again at the next turn
    });
}

if (typeof document !== "undefined") {
  setupToasts();
  if (typeof setInterval === "function" && typeof fetch === "function") {
    setInterval(function () {
      refreshAlerts(document, fetch);
    }, ALERT_REFRESH_MS);
  }
}
