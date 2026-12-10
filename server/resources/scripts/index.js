// A list with a "Show N rows" choice: rows beyond N are hidden, the rest scroll in their box.
function setupRowLimits(root = document) {
  if (typeof root.querySelectorAll !== "function") {
    return;
  }
  root.querySelectorAll(".row-limit").forEach(function(select) {
    const apply = function() {
      const limit = parseInt(select.value, 10);
      document.querySelectorAll(select.dataset.items).forEach(function(row, index) {
        row.hidden = index >= limit;
      });
    };
    select.addEventListener("change", apply);
    apply();
  });
}

// "Needs attention" lines about unsorted apps can be dismissed for the rest of the day. This is
// remembered in this browser only; the app stays in "Apps not sorted yet" below.
const DISMISS_KEY = "wyt.dismissedAttention";
function setupAttentionDismiss(root = document) {
  if (typeof root.querySelectorAll !== "function") {
    return;
  }
  const today = new Date().toISOString().slice(0, 10);
  let stored = {};
  try {
    stored = JSON.parse(localStorage.getItem(DISMISS_KEY) || "{}") || {};
  } catch (e) {
    stored = {};
  }
  const rows = root.querySelectorAll(".attention-row");
  const section = document.querySelector(".needs-attention");
  const refresh = function() {
    if (!section) {
      return;
    }
    const visible = section.querySelectorAll("li:not([hidden])").length;
    section.hidden = visible === 0;
  };
  rows.forEach(function(row) {
    const key = row.dataset.dismissKey + "@" + today;
    const button = row.querySelector(".attention-dismiss");
    if (stored[key]) {
      row.hidden = true;
      return;
    }
    if (!button) {
      return;
    }
    button.hidden = false;
    button.addEventListener("click", function() {
      row.hidden = true;
      stored[key] = 1; // keep the other lines hidden today
      Object.keys(stored).forEach(function(k) {
        if (k.slice(-11) !== "@" + today) {
          delete stored[k]; // an earlier day
        }
      });
      try {
        localStorage.setItem(DISMISS_KEY, JSON.stringify(stored));
      } catch (e) {
        // hidden until the next page load
      }
      refresh();
    });
  });
  refresh();
}

function setup() {
  setupTabs();
  setupAttentionDismiss();
  setupRowLimits();
  setupRuleTemplates();
  setupActivityBoxes();
  setupAccountLists();
  setupPatternBuilders();
  setupPatternChecks();
  setupAutoRefresh();
}
// Saving a pattern or a site reloads the page: the activity's box opens again where one was working.
const ACTIVITY_KEY = "wyt.activity";
function setupActivityBoxes() {
  if (typeof document.querySelectorAll !== "function") {
    return;
  }
  let open = null;
  try {
    open = sessionStorage.getItem(ACTIVITY_KEY);
    sessionStorage.removeItem(ACTIVITY_KEY);
  } catch (e) {
    // storage can be blocked; the box then stays closed after saving
  }
  document.querySelectorAll(".activity-popover").forEach(function(box) {
    box.addEventListener("submit", function() {
      try {
        sessionStorage.setItem(ACTIVITY_KEY, box.id);
      } catch (e) {
        // as above
      }
    });
    if (box.id === open) {
      box.showPopover();
    }
  });
}
// A device's account list starts closed; after deciding on an account it is open again, to show the result.
const ACCOUNTS_KEY = "wyt.accounts";
function setupAccountLists() {
  if (typeof document.querySelectorAll !== "function") {
    return;
  }
  let open = null;
  try {
    open = sessionStorage.getItem(ACCOUNTS_KEY);
    sessionStorage.removeItem(ACCOUNTS_KEY);
  } catch (e) {
    // storage can be blocked; the list then stays closed after saving
  }
  document.querySelectorAll("details.device-accounts").forEach(function(list) {
    list.addEventListener("submit", function() {
      try {
        sessionStorage.setItem(ACCOUNTS_KEY, list.id);
      } catch (e) {
        // as above
      }
    });
    if (list.id === open) {
      list.open = true;
    }
  });
}
// The builder asks the server for the pattern and what it would catch, and puts the pattern in the
// "new pattern" field; nothing is saved until "Add pattern".
function previewPattern(builder, query) {
  const field = builder.closest(".pattern-list").querySelector('.pattern-add input[name="regex"]');
  const result = builder.querySelector(".builder-result");
  const refuse = function(message) {
    result.textContent = message;
    result.className = "builder-result builder-error";
  };
  const asked = new URLSearchParams(query === null ? { regex: field.value } : query);
  return fetch("/patterns/preview?" + asked, { credentials: "same-origin", cache: "no-store" })
    .then(function(response) {
      // A redirect is the sign-in page of an expired session.
      if (response.redirected || (!response.ok && response.status !== 400)) {
        throw new Error("preview failed");
      }
      return response.text().then(function(body) {
        if (!response.ok) {
          refuse(body);
          return;
        }
        result.className = "builder-result";
        result.innerHTML = body;
        const found = result.querySelector("[data-pattern]");
        if (found) {
          field.value = found.dataset.pattern;
          showPatternError(field, ""); // the app just ran it
        }
      });
    })
    .catch(function() {
      refuse(result.dataset.failed);
    });
}
function setupPatternBuilders() {
  if (typeof document.querySelectorAll !== "function") {
    return;
  }
  document.querySelectorAll(".pattern-builder").forEach(function(builder) {
    const words = builder.querySelector(".builder-words");
    const build = function() {
      const query = { mode: builder.querySelector(".builder-mode").value, words: words.value };
      if (builder.querySelector(".builder-whole").checked) {
        query.whole = "1";
      }
      return previewPattern(builder, query);
    };
    builder.querySelector(".builder-build").addEventListener("click", build);
    builder.querySelector(".builder-preview").addEventListener("click", function() {
      return previewPattern(builder, null);
    });
    words.addEventListener("keydown", function(event) {
      if (event.key === "Enter") {
        event.preventDefault();
        build();
      }
    });
  });
}
// A pattern is checked while it is typed, by the app that will run it. An invalid one is explained
// under the field and the browser refuses to submit it; saving checks it again in any case.
const CHECK_DELAY_MS = 300;
function showPatternError(field, message) {
  const note = field.closest("form") && field.closest("form").querySelector(".pattern-error");
  if (field.setCustomValidity) {
    field.setCustomValidity(message);
  }
  if (note) {
    note.textContent = message;
    note.hidden = message === "";
  }
}
function checkPattern(field) {
  const value = field.value;
  if (value.trim() === "") {
    showPatternError(field, ""); // "required" covers an empty field
    return Promise.resolve();
  }
  return fetch("/patterns/check?" + new URLSearchParams({ regex: value }), { credentials: "same-origin", cache: "no-store" })
    .then(function(response) {
      if (response.redirected || (response.status !== 204 && response.status !== 400)) {
        return null; // cannot tell now; saving will
      }
      return response.status === 204 ? "" : response.text();
    })
    .then(function(reason) {
      if (field.value !== value) {
        return; // typed further meanwhile
      }
      const form = field.closest("form");
      showPatternError(field, reason ? form.dataset.invalid + ": " + reason : "");
    })
    .catch(function() {
      showPatternError(field, "");
    });
}
function setupPatternChecks() {
  if (typeof document.querySelectorAll !== "function") {
    return;
  }
  document.querySelectorAll('.pattern-row input[name="regex"]').forEach(function(field) {
    let timer = null;
    field.addEventListener("input", function() {
      clearTimeout(timer);
      if (field.setCustomValidity) {
        field.setCustomValidity(""); // an old verdict is not about this text
      }
      timer = setTimeout(function() { return checkPattern(field); }, CHECK_DELAY_MS);
    });
  });
}
const TAB_KEY = "wyt.tab";
// A child's page has tabs of its own, remembered apart from the console's.
function tabKey() {
  const path = typeof location !== "undefined" && location.pathname ? location.pathname : "/";
  return path.indexOf("/children/") === 0 ? TAB_KEY + path : TAB_KEY;
}
function rememberTab(id) {
  try {
    if (typeof sessionStorage !== "undefined") {
      sessionStorage.setItem(tabKey(), id);
    }
  } catch (e) {
    // storage can be blocked; the page then simply opens on its default tab
  }
}
function recalledTab() {
  try {
    return typeof sessionStorage !== "undefined" ? sessionStorage.getItem(tabKey()) : null;
  } catch (e) {
    return null;
  }
}
function setupTabs() {
  if (typeof document.querySelectorAll !== "function") {
    return;
  }
  const tabs = document.querySelectorAll(".section-tab");
  const panels = document.querySelectorAll(".workspace-panel");
  if (!tabs.length || !panels.length) {
    return;
  }
  const selectTab = function(tab) {
    const selectedId = tab.dataset.tab;
    tabs.forEach(function(item) {
      const selected = item === tab;
      item.setAttribute("aria-selected", selected ? "true" : "false");
      item.tabIndex = selected ? 0 : -1;
    });
    panels.forEach(function(panel) {
      const selected = panel.id === selectedId;
      panel.hidden = !selected;
    });
    rememberTab(selectedId);
  };
  tabs.forEach(function(tab, index) {
    tab.addEventListener("click", function() { selectTab(tab); });
    tab.addEventListener("keydown", function(event) {
      if (event.key !== "ArrowRight" && event.key !== "ArrowLeft") {
        return;
      }
      event.preventDefault();
      const nextIndex = (index + (event.key === "ArrowRight" ? 1 : -1) + tabs.length) % tabs.length;
      tabs[nextIndex].focus();
      selectTab(tabs[nextIndex]);
    });
  });
  // A form action reloads the page: come back to the tab the parent was on, not the default one.
  const remembered = recalledTab();
  const initiallySelected = Array.from(tabs).find(function(tab) { return tab.dataset.tab === remembered; })
    || document.querySelector('.section-tab[aria-selected="true"]') || tabs[0];
  selectTab(initiallySelected);

  setupTabLinks(document);
}
// Links in the text that switch to another tab of the same page.
function setupTabLinks(root) {
  root.querySelectorAll('.tab-link').forEach(function(link) {
    link.addEventListener('click', function(event) {
      event.preventDefault();
      const tab = document.querySelector('.section-tab[data-tab="' + link.dataset.tab + '"]');
      if (tab) {
        tab.click();
      }
    });
  });
}
function setToday(id) {
  const today = new Date();
  const dateTo =
      today.getFullYear() + '-'
      + String(today.getMonth() + 1).padStart(2, '0') + '-'
      + String(today.getDate()).padStart(2, '0');
  document.querySelector("#" + id).value = dateTo;
}
function setWeekStart() {
  var d = new Date(document.querySelector("#idDateTo").value);
  d.setDate(d.getDate() - ((d.getDay() + 6) % 7)); // 0 = Sun
  const date =
      d.getFullYear() + '-'
      + String(d.getMonth() + 1).padStart(2, '0') + '-'
      + String(d.getDate()).padStart(2, '0');
  document.querySelector("#idDateFrom").value = date;
}
function setSameDay() {
  document.querySelector("#idDateFrom").value = document.querySelector("#idDateTo").value;
}
function submitWithUiState(elem, confirmMessage = null) {
  if (confirmMessage !== null && !confirm(confirmMessage)) {
    return false;
  }
  // Do we need to check for value != ""?
  const selectedTab = document.querySelector('input.tabRadio:checked');
  if (selectedTab) {
    const inputSelectedTab = document.createElement('input');
    inputSelectedTab.type = 'hidden';
    inputSelectedTab.name = 'selectedTab';
    inputSelectedTab.value = selectedTab.id;
    elem.form.appendChild(inputSelectedTab);
  }
  const selectedUser = document.querySelector('#idUsers');
  if (selectedUser) {
    const inputSelectedUser = document.createElement('input');
    inputSelectedUser.type = 'hidden';
    inputSelectedUser.name = 'selectedUser';
    inputSelectedUser.value = selectedUser.value;
    elem.form.appendChild(inputSelectedUser);
  }
  for (const [id, name] of [['idDateFrom', 'dateFrom'], ['idDateTo', 'dateTo']]) {
    const dateInput = document.querySelector(`#${id}`);
    if (!dateInput) {
      continue;
    }
    const input = document.createElement('input');
    input.type = 'hidden';
    input.name = name;
    input.value = dateInput.value;
    elem.form.appendChild(input);
  }
  if (elem.type !== "submit") {
    elem.form.submit();
  }
  // Undefined return value will proceed with submit action.
}
function setupRuleTemplates(root = document) {
  if (typeof root.querySelectorAll !== 'function') {
    return;
  }
  const templates = root.querySelectorAll('.rule-template');
  templates.forEach(function(select) {
    select.addEventListener('change', function() {
      const form = select.closest('form');
      if (!form) return;
      const classInput = form.querySelector('input[name="className"]');
      const priorityInput = form.querySelector('input[name="priority"], select[name="priority"]');
      const option = select.options[select.selectedIndex];
      if (classInput && select.value) {
        classInput.value = select.value;
      }
      if (priorityInput && option && option.dataset.priority) {
        priorityInput.value = option.dataset.priority;
      }
    });
  });
}

// The tabs that show what the PCs report. Their content is fetched again every few seconds and put
// in place, without reloading the page.
const LIVE_PANELS = ['dashboard', 'now', 'history'];
const REFRESH_MS = 15000;

// The live panel the parent is looking at, unless replacing it now would take something away.
function panelToRefresh() {
  if (document.hidden) {
    return null;
  }
  const tab = document.querySelector('.section-tab[aria-selected="true"]');
  if (!tab || LIVE_PANELS.indexOf(tab.dataset.tab) < 0) {
    return null;
  }
  const panel = document.getElementById(tab.dataset.tab);
  // An open "sort or block" box would vanish.
  if (!panel || document.querySelector('.sort-popover:popover-open')) {
    return null;
  }
  const focused = document.activeElement;
  // A field in use. Buttons do not count: a clicked tab keeps the focus for as long as one reads it.
  if (focused && ['INPUT', 'SELECT', 'TEXTAREA'].indexOf(focused.tagName) >= 0 && panel.contains(focused)) {
    return null;
  }
  // Something typed and not sent yet. A "sort or block" box that was closed again was given up.
  const typed = Array.from(panel.querySelectorAll('input[type="text"], input[type="number"], textarea'))
    .some(function(field) { return field.value !== field.defaultValue && !field.closest('.sort-popover'); });
  return typed ? null : panel;
}

// Puts the new content in place; "show N rows" choices and scroll positions stay as they were.
function replacePanel(panel, html) {
  const choices = Array.from(panel.querySelectorAll('select.row-limit'))
    .map(function(select) { return [select.id, select.value]; });
  const scrolled = Array.from(panel.querySelectorAll('.scroll-box'))
    .map(function(box) { return [box.id, box.scrollTop]; });
  panel.innerHTML = html;
  choices.forEach(function(choice) {
    const select = document.getElementById(choice[0]);
    if (select) {
      select.value = choice[1];
    }
  });
  setupRowLimits(panel);
  setupAttentionDismiss(panel);
  setupRuleTemplates(panel);
  setupTabLinks(panel);
  scrolled.forEach(function(position) {
    const box = document.getElementById(position[0]);
    if (box) {
      box.scrollTop = position[1];
    }
  });
}

function refreshLivePanel() {
  const panel = panelToRefresh();
  if (!panel) {
    return Promise.resolve();
  }
  return fetch(location.href, { credentials: 'same-origin', cache: 'no-store' })
    .then(function(response) {
      // A redirect is the sign-in page of an expired session: leave what is shown.
      return response.ok && !response.redirected ? response.text() : null;
    })
    .then(function(page) {
      if (page === null) {
        return;
      }
      const next = new DOMParser().parseFromString(page, 'text/html').getElementById(panel.id);
      // Asked again: the parent may have started something while the page was on its way.
      if (next && panelToRefresh() === panel && next.innerHTML !== panel.innerHTML) {
        replacePanel(panel, next.innerHTML);
      }
    })
    .catch(function() {
      // no connection: try again at the next turn
    });
}

function setupAutoRefresh() {
  if (typeof setInterval !== 'function' || typeof document.getElementById !== 'function') {
    return;
  }
  setInterval(refreshLivePanel, REFRESH_MS);
}

globalThis.setup = setup;
globalThis.refreshLivePanel = refreshLivePanel;
globalThis.setToday = setToday;
globalThis.setWeekStart = setWeekStart;
globalThis.setSameDay = setSameDay;
globalThis.submitWithUiState = submitWithUiState;
