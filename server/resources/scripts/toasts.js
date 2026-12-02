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

if (typeof document !== "undefined") {
  setupToasts();
}
