class ZmMultiSelect {
  constructor(selectEl) {
    this.select = selectEl;
    this.placeholder = selectEl.dataset.placeholder || "All";
    this.searchPlaceholder = selectEl.dataset.searchPlaceholder || "Search...";
    this.clearTitle = selectEl.dataset.clearTitle || "Clear";
    this.emptyText = selectEl.dataset.emptyText || "Nothing found";
    this.build();
    this.sync();
  }

  build() {
    this.select.classList.add("d-none");
    this.wrapper = document.createElement("div");
    this.wrapper.className = "dropdown zm-ms-wrap";

    this.trigger = document.createElement("div");
    this.trigger.className = "form-control form-control-sm zm-ms-trigger";
    this.trigger.setAttribute("data-bs-toggle", "dropdown");
    this.trigger.setAttribute("data-bs-auto-close", "outside");
    this.trigger.tabIndex = 0;

    this.chipsBox = document.createElement("div");
    this.chipsBox.className = "zm-ms-chips";

    this.clearBtn = document.createElement("button");
    this.clearBtn.type = "button";
    this.clearBtn.className = "zm-ms-clear d-none";
    this.clearBtn.title = this.clearTitle;
    this.clearBtn.innerHTML = "&times;";

    this.trigger.append(this.chipsBox, this.clearBtn);

    this.menu = document.createElement("div");
    this.menu.className = "dropdown-menu zm-ms-menu p-2";

    this.searchInput = document.createElement("input");
    this.searchInput.type = "text";
    this.searchInput.className = "form-control form-control-sm mb-2";
    this.searchInput.placeholder = this.searchPlaceholder;

    this.listBox = document.createElement("div");
    this.listBox.className = "zm-ms-list";

    this.menu.append(this.searchInput, this.listBox);
    this.wrapper.append(this.trigger, this.menu);
    this.select.after(this.wrapper);
    const boundLabel = this.findBoundLabel();
    if (boundLabel && this.select.id && !boundLabel.htmlFor) {
      boundLabel.htmlFor = this.select.id;
    }
    this.bindEvents();
  }

  findBoundLabel() {
    if (this.select.labels && this.select.labels.length) {
      return this.select.labels[0];
    }
    const prevEl = this.select.previousElementSibling;
    if (prevEl && prevEl.tagName === "LABEL") {
      return prevEl;
    }
    const termWrap = this.select.closest(".term");
    return termWrap ? termWrap.querySelector(":scope > label") : null;
  }

  bindEvents() {
    this.clearBtn.addEventListener("click", (event) => {
      event.stopPropagation();
      this.clear();
    });

    this.searchInput.addEventListener("input", () => {
      this.renderOptions();
    });

    this.trigger.addEventListener("shown.bs.dropdown", () => {
      this.searchInput.focus();
    });

    this.select.addEventListener("change", () => {
      this.sync();
    });
    const boundLabel = this.findBoundLabel();
    if (boundLabel && boundLabel.tagName === "LABEL") {
      boundLabel.style.cursor = "pointer";
      boundLabel.addEventListener("click", (event) => {
        event.preventDefault();
        event.stopPropagation();
        this.trigger.focus();
        if (typeof bootstrap !== "undefined" && bootstrap.Dropdown) {
          bootstrap.Dropdown.getOrCreateInstance(this.trigger).toggle();
        } else {
          this.trigger.click();
        }
      });
    }
  }

  clear() {
    Array.from(this.select.options).forEach((opt) => {
      opt.selected = false;
    });
    this.select.dispatchEvent(new Event("change", {bubbles: true}));
  }

  renderOptions() {
    const query = this.searchInput.value.trim().toLowerCase();
    const options = Array.from(this.select.options);
    const filtered = query
      ? options.filter((opt) => opt.textContent.toLowerCase().includes(query))
      : options;

    this.listBox.innerHTML = "";
    if (!filtered.length) {
      const emptyEl = document.createElement("div");
      emptyEl.className = "text-secondary small px-2 py-1";
      emptyEl.textContent = this.emptyText;
      this.listBox.appendChild(emptyEl);
      return;
    }

    filtered.forEach((opt) => {
      const label = document.createElement("label");
      label.className = "dropdown-item zm-ms-item d-flex align-items-center gap-2 rounded";

      const checkbox = document.createElement("input");
      checkbox.type = "checkbox";
      checkbox.className = "form-check-input m-0";
      checkbox.checked = opt.selected;

      const text = document.createElement("span");
      text.className = "text-truncate";
      text.textContent = opt.textContent;

      checkbox.addEventListener("change", () => {
        opt.selected = checkbox.checked;
        this.select.dispatchEvent(new Event("change", {bubbles: true}));
      });

      label.append(checkbox, text);
      this.listBox.appendChild(label);
    });
  }

  sync() {
    const selected = Array.from(this.select.selectedOptions);
    this.chipsBox.innerHTML = "";
    this.clearBtn.classList.toggle("d-none", selected.length === 0);

    if (!selected.length) {
      const ph = document.createElement("span");
      ph.className = "text-secondary";
      ph.textContent = this.placeholder;
      this.chipsBox.appendChild(ph);
    } else {
      selected.forEach((opt) => {
        const chip = document.createElement("span");
        chip.className = "zm-ms-chip";
        chip.textContent = opt.textContent.trim();

        const removeBtn = document.createElement("button");
        removeBtn.type = "button";
        removeBtn.className = "zm-ms-chip-rm";
        removeBtn.innerHTML = "&times;";
        removeBtn.addEventListener("click", (event) => {
          event.stopPropagation();
          opt.selected = false;
          this.select.dispatchEvent(new Event("change", {bubbles: true}));
        });

        chip.appendChild(removeBtn);
        this.chipsBox.appendChild(chip);
      });
    }

    this.renderOptions();
  }
}

function initZmMultiSelects(root = document) {
  root.querySelectorAll("select[multiple][data-zm-multiselect], select.chosen[multiple]").forEach((el) => {
    if (!el._zmMultiSelect) {
      el.classList.remove("chosen");
      if (el.nextElementSibling?.classList.contains("chosen-container")) {
        el.nextElementSibling.remove();
      }
      el._zmMultiSelect = new ZmMultiSelect(el);
      const wrap = el.closest(".term-value-wrapper");
      if (wrap) {
        const legacyReset = wrap.querySelector(".btn-term-remove-all");
        if (legacyReset) legacyReset.remove();
      }
    } else {
      el._zmMultiSelect.sync();
    }
  });

  root.querySelectorAll(".zm-filter-form input[type='text'], .zm-filter-form input[type='number'], .zm-filter-offcanvas input[type='text']").forEach((inp) => {
    inp.classList.add("form-control", "form-control-sm");
  });
};

// Intercept $j.fn.chosen assignment regardless of script load order so legacy
// Chosen from classic skin never attaches to multi-selects
function installChosenGuard() {
  if (!$j?.fn) return;

  const wrapChosen = (origChosen) => {
    if (typeof origChosen !== "function" || origChosen._zmPatched) return origChosen;
    const wrappedChosen = function(...args) {
      const rest = this.filter(function() {
        return !this.multiple;
      });
      if (rest.length) {
        origChosen.apply(rest, args);
      }
      return this;
    };
    wrappedChosen._zmPatched = true;
    return wrappedChosen;
  };

  let currentChosen = wrapChosen($j.fn.chosen);
  Object.defineProperty($j.fn, "chosen", {
    configurable: true,
    enumerable: true,
    get() {
      return currentChosen;
    },
    set(nextChosen) {
      currentChosen = wrapChosen(nextChosen);
    }
  });
}

installChosenGuard();

document.addEventListener("DOMContentLoaded", () => {
  initZmMultiSelects();
});
