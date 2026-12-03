function toggleCollapsed(tr) {
  if (tr.classList.contains("expanded")) {
    tr.classList.remove("expanded");
  } else {
    tr.classList.add("expanded");
  }
};
// A list with a "Show N rows" choice: rows beyond N are hidden, the rest scroll in their box.
function setupRowLimits() {
  if (typeof document.querySelectorAll !== "function") {
    return;
  }
  document.querySelectorAll(".row-limit").forEach(function(select) {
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
function setupAttentionDismiss() {
  if (typeof document.querySelectorAll !== "function") {
    return;
  }
  const today = new Date().toISOString().slice(0, 10);
  let stored = {};
  try {
    stored = JSON.parse(localStorage.getItem(DISMISS_KEY) || "{}") || {};
  } catch (e) {
    stored = {};
  }
  const rows = document.querySelectorAll(".attention-row");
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
  const tableActivity = document.querySelector("#idTableActivity");
  if (!tableActivity) {
    return; // activity table is not present on every page
  }
  const header = tableActivity.rows[0];
  for (var i = 0; i < header.cells.length; i++) {
    const f = function(ii) { return function() { sortActivityTable(ii); }; };
    header.cells[i].addEventListener("click", f(i));
  }
  const trs = document.querySelectorAll("table.collapsible tr");
  trs.forEach(function(tr, index) {
    tr.addEventListener("click", function() { toggleCollapsed(tr); });
  });
  sortActivityTable(0);
  setupRuleTemplates();
  setupAutoRefresh();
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

  document.querySelectorAll('.tab-link').forEach(function(link) {
    link.addEventListener('click', function(event) {
      event.preventDefault();
      const tabId = link.dataset.tab;
      const tab = document.querySelector('.section-tab[data-tab="' + tabId + '"]');
      if (tab) {
        selectTab(tab);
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
function sortActivityTable(column) {
  const table = document.getElementById("idTableActivity");
  const header = table.rows[0];
  var updated = true;
  const sortByTimeOrDate = column <= 1;
  // Default (first click) sort order is descending for date and time columns, and ascending for
  // class and title.
  var descending = sortByTimeOrDate;
  if ("descending" in header.cells[column]) {
    descending = !header.cells[column].descending;
  }
  // Clear sort markers for other columns.
  for (var i = 0; i < header.cells.length; i++) {
    if (i !== column) {
      delete header.cells[i].descending;
    }
  }
  while (updated) {
    updated = false;
    const rows = table.rows;
    // Skip header row 0.
    for (var i = 1; i < rows.length - 1; i++) {
      // Lexicographic comparison works for all columns.
      var a = rows[i].getElementsByTagName("TD")[column].innerHTML.toLowerCase();
      var b = rows[i + 1].getElementsByTagName("TD")[column].innerHTML.toLowerCase();
      // When sorting by date, always sort 2nd descending by time.
      var swap;
      if (sortByTimeOrDate && a === b) {
        a = rows[i].getElementsByTagName("TD")[1 - column].innerHTML;
        b = rows[i + 1].getElementsByTagName("TD")[1 - column].innerHTML;
        swap = a < b;
      } else {
        swap = descending ? a < b : a > b;
      }
      if (swap) {
        rows[i].parentNode.insertBefore(rows[i + 1], rows[i]);
        updated = true;
      }
    }
  }
  header.cells[column].descending = descending;
}

function setupRuleTemplates() {
  const templates = document.querySelectorAll('.rule-template');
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

function setupAutoRefresh() {
  const intervalMs = 15000;
  setInterval(function() {
    if (document.hidden) {
      return;
    }
    const activeTab = document.querySelector('.section-tab[aria-selected="true"]');
    const focused = document.activeElement;
    // An open "sort or block" box would vanish with the reload.
    if (document.querySelector('.sort-popover:popover-open')) {
      return;
    }
    const typing = focused &&(focused.tagName === 'INPUT' || focused.tagName === 'SELECT' || focused.tagName === 'TEXTAREA' || focused.tagName === 'BUTTON');
    if (activeTab && activeTab.dataset.tab === 'dashboard' && !typing) {
      location.reload();
    }
  }, intervalMs);
}

globalThis.setup = setup;
globalThis.setToday = setToday;
globalThis.setWeekStart = setWeekStart;
globalThis.setSameDay = setSameDay;
globalThis.submitWithUiState = submitWithUiState;
